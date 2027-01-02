<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Blocks;
use Dotify\Lumos\Content\Icons;
use Dotify\Lumos\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;

final class BlocksTest extends TestCase
{
    public function testKeepsOnlyKnownShapes(): void
    {
        self::assertSame(
            ['html' => 'Our <strong>team</strong>', 'tag' => 'h2'],
            $this->content('heading', ['html' => 'Our <b onclick="x()">team</b><script>alert(1)</script>', 'tag' => 'h7', 'extra' => 'x']),
        );
        self::assertSame(
            ['html' => '<p>One</p><ul><li><em>two</em></li></ul>'],
            $this->content('text', ['html' => '<p style="color:red">One</p><ul><li><i>two</i></li></ul><img src=x onerror=alert(1)>']),
        );
        self::assertSame(
            ['label' => 'Contact', 'url' => '/contact', 'icon' => '', 'position' => 'left'],
            $this->content('button', ['label' => ' Contact ', 'url' => ' /contact ']),
        );
        self::assertSame(
            ['label' => 'Soon', 'url' => '', 'icon' => '', 'position' => 'left'],
            $this->content('button', ['label' => 'Soon']),
            'A link may come later.',
        );
        self::assertSame(
            ['label' => 'Go', 'url' => '', 'icon' => 'star', 'position' => 'right'],
            $this->content('button', ['label' => 'Go', 'icon' => 'star', 'position' => 'right']),
        );
        self::assertSame('left', $this->content('button', ['label' => 'Go', 'position' => 'up'])['position']);
        self::assertSame([], $this->content('spacer', ['height' => '9999px']), 'Its height is a style.');
        self::assertSame(
            ['start' => 0, 'end' => 4.5, 'prefix' => '', 'suffix' => '+', 'duration' => 2000, 'separator' => ' ', 'title' => 'lat'],
            $this->content('counter', ['end' => 4.5, 'suffix' => '+', 'separator' => ' ', 'title' => ' lat ']),
        );
        $posts = [
            'count' => 3, 'category' => null, 'look' => 'plain', 'image' => true, 'date' => true, 'excerpt' => true, 'badge' => false,
            'author' => false, 'format' => 'short', 'layout' => 'grid', 'order' => 'newest', 'leave' => [], 'more' => '', 'tag' => 'h3',
            'type' => 'post',
        ];
        self::assertSame($posts, $this->content('posts', []));
        self::assertSame([3, 5], $this->content('posts', ['leave' => [3, 3, 'x', -1, 5]])['leave'], 'Categories by id, each once.');
        $format = fn (mixed $format): string => $this->content('posts', ['format' => $format])['format'];
        self::assertSame(['iso', 'long', 'short', 'short'], [$format('iso'), $format('long'), $format('Y-m-d'), $format(null)]);
        self::assertSame(['count' => 12, 'category' => 4] + $posts, $this->content('posts', ['count' => 50, 'category' => 4]));
        self::assertSame(['count' => 1] + $posts, $this->content('posts', ['count' => 0, 'category' => -2]));
        $events = array_replace($posts, ['type' => 'wydarzenie']);
        self::assertSame($events, $this->content('posts', ['type' => 'wydarzenie']), 'A content type\'s entries.');
        self::assertSame($posts, $this->content('posts', ['type' => 'template']), 'Never templates.');
        self::assertSame(
            array_replace($posts, ['look' => 'card', 'date' => false, 'more' => 'Sprawdź »', 'tag' => 'h2']),
            $this->content('posts', ['look' => 'card', 'date' => false, 'more' => ' Sprawdź » ', 'tag' => 'h2']),
        );
        foreach (['oldest', 'title', 'random'] as $order) {
            self::assertSame(array_replace($posts, ['order' => $order]), $this->content('posts', ['order' => $order]));
        }
        self::assertSame($posts, $this->content('posts', ['order' => 'DROP TABLE']), 'An unknown order is newest first.');
        self::assertSame(array_replace($posts, ['layout' => 'featured']), $this->content('posts', ['layout' => 'featured']));
        self::assertSame($posts, $this->content('posts', ['layout' => 'wide']), 'An unknown layout is a grid.');
        self::assertSame([], $this->content('site-logo', ['src' => '/evil.png']), 'Its image is the one in the settings.');
        self::assertSame(['menu' => 'main', 'layout' => 'vertical', 'toggle' => 'none'], $this->content('menu', [
            'menu' => 'main', 'layout' => 'vertical', 'toggle' => 'none',
        ]));
        self::assertSame(
            ['menu' => '', 'layout' => 'horizontal', 'toggle' => 'tablet'],
            $this->content('menu', ['menu' => 'Main"><script>', 'layout' => 'diagonal', 'toggle' => 7]),
            'Only a key a menu can have, and the known ways to show it.',
        );
        $anchor = $this->content('anchor', ['anchor' => '#etyka-2 _b"><']);
        self::assertSame(['anchor' => 'etyka-2_b'], $anchor, 'As WordPress keeps a class name.');
        self::assertSame(
            ['items' => [
                ['network' => 'facebook', 'url' => 'https://facebook.com/lumos'], ['network' => 'email', 'url' => 'mailto:hi@example.com'],
            ], 'site' => false],
            $this->content('social', ['items' => [
                ['network' => 'facebook', 'url' => ' https://facebook.com/lumos ', 'color' => 'red'],
                ['network' => 'email', 'url' => 'mailto:hi@example.com'],
            ]]),
        );
        self::assertSame(['items' => [], 'site' => false], $this->content('social', []));
        $site = ['items' => [], 'site' => true];
        self::assertSame($site, $this->content('social', $site), "The site's profiles.");
        self::assertSame(['field' => 'email'], $this->content('contact', ['field' => 'email']));
        self::assertSame(['field' => 'phone'], $this->content('contact', ['field' => 'password']), 'Only a contact detail.');
        $phone = ['icon' => 'phone-solid', 'url' => '/kontakt'];
        self::assertSame($phone, $this->content('icon', $phone));
        self::assertSame(
            ['icon' => Icons::FALLBACK, 'url' => ''],
            $this->content('icon', ['icon' => '<svg onload=x>']),
            'A name the set lacks.',
        );
        self::assertSame(['icon' => 'media:9', 'url' => ''], $this->content('icon', ['icon' => 'media:9']), 'An SVG of the library.');
        self::assertSame(
            [
                'icon' => '', 'url' => '', 'title' => 'Fast <strong>delivery</strong>', 'text' => 'In a day<br>or two', 'tag' => 'h3',
                'position' => 'left',
            ],
            $this->content('icon-box', [
                'icon' => '', 'title' => 'Fast <b onclick="x()">delivery</b>', 'text' => 'In a day<br>or two<script>x()</script>',
                'tag' => 'h9', 'position' => 'left',
            ]),
        );
        self::assertSame(
            [
                'media' => 7, 'src' => '/uploads/2026/12/team.jpg', 'width' => 800, 'height' => 600, 'alt' => 'Team', 'url' => '',
                'title' => 'Our team', 'text' => '', 'tag' => 'h4', 'position' => 'top',
            ],
            $this->content('image-box', ['media' => 7, 'alt' => 'Team', 'title' => 'Our team', 'tag' => 'h4', 'position' => 'below']),
        );
        self::assertSame(
            ['items' => [
                ['icon' => 'chevron-right-solid', 'text' => 'Our <strong>work</strong>', 'url' => '/work'],
                ['icon' => '', 'text' => '', 'url' => ''],
                ['icon' => Icons::FALLBACK, 'text' => '', 'url' => ''],
            ], 'layout' => 'vertical'],
            $this->content('icon-list', ['items' => [
                ['icon' => 'chevron-right-solid', 'text' => 'Our <b onclick="x()">work</b>', 'url' => '/work'],
                [],
                ['icon' => 'fa-gone'],
            ], 'layout' => 'diagonal']),
            'Each item an icon, inline text and a link; one below another unless side by side.',
        );
        self::assertSame(
            [
                'media' => 7, 'src' => '/uploads/2026/12/team.jpg', 'width' => 800, 'height' => 600, 'alt' => '', 'url' => '/work',
                'title' => 'Our <strong>work</strong>', 'text' => '', 'tag' => 'h2', 'position' => 'top', 'button' => 'See it',
                'link' => 'box', 'skin' => 'cover', 'ribbon' => 'New', 'zoom' => false,
            ],
            $this->content('call-to-action', [
                'media' => 7, 'url' => '/work', 'title' => 'Our <b onclick="x()">work</b>', 'button' => " See\n it ", 'link' => 'box',
                'skin' => 'cover', 'ribbon' => 'New', 'zoom' => false,
            ]),
            'An h2 unless it says otherwise, as in Elementor.',
        );
        self::assertSame(
            ['link' => 'button', 'skin' => 'classic', 'zoom' => true],
            array_intersect_key(
                $this->content('call-to-action', ['link' => 'title', 'skin' => 'flat']),
                ['link' => 1, 'skin' => 1, 'zoom' => 1],
            ),
            'The button links, and the image grows, unless told otherwise.',
        );
        $team = ['media' => 7, 'src' => '/uploads/2026/12/team.jpg', 'width' => 800, 'height' => 600];
        self::assertSame(
            ['images' => [$team + ['alt' => 'Zespół'], $team + ['alt' => '']], 'lightbox' => true],
            $this->content('gallery', ['images' => [['media' => 7, 'alt' => " Zespół
", 'url' => 'javascript:x'], ['media' => 7]]]),
            'Each image copied from the library with its own alt text; the lightbox unless it says otherwise.',
        );
        self::assertSame(['images' => [], 'lightbox' => false], $this->content('gallery', ['lightbox' => false]));
        self::assertSame(
            ['images' => [], 'arrows' => true, 'dots' => true, 'autoplay' => true, 'delay' => 5000, 'loop' => true],
            $this->content('carousel', []),
            'Arrows, dots, autoplay every five seconds and a loop, as Elementor\'s.',
        );
        self::assertSame(
            [
                $team + ['alt' => '', 'url' => '/oferta', 'caption' => 'Biuro'],
                $team + ['alt' => '', 'url' => 'https://example.com/a', 'caption' => ''],
                $team + ['alt' => '', 'url' => '', 'caption' => ''],
            ],
            $this->content('carousel', ['images' => [
                ['media' => 7, 'url' => '/oferta', 'caption' => " Biuro\n"],
                ['media' => 7, 'url' => 'https://example.com/a'],
                ['media' => 7],
            ]])['images'],
            'A slide may link, and say something under its image.',
        );
        self::assertSame(
            ['arrows' => false, 'dots' => false, 'autoplay' => false, 'delay' => 20000, 'loop' => false],
            array_diff_key($this->content('carousel', [
                'arrows' => false, 'dots' => false, 'autoplay' => false, 'delay' => 99999, 'loop' => false,
            ]), ['images' => true]),
        );
        self::assertSame(
            [
                'items' => [['title' => 'Co to jest?', 'text' => '<p>Religia.</p>'], ['title' => '', 'text' => '']], 'single' => true,
                'open' => true, 'icon' => 'plus', 'active' => 'minus', 'position' => 'start', 'tag' => 'span',
            ],
            $this->content('accordion', [
                'items' => [['title' => " Co to\n jest? ", 'text' => '<p onclick="x()">Religia.</p>'], []], 'tag' => 'div',
            ]),
            'One open at a time, the first at first, with plus and minus, as Elementor\'s.',
        );
        self::assertSame(
            ['items' => [['title' => 'Jeden', 'text' => '<p>Tekst.</p>']], 'layout' => 'horizontal'],
            $this->content('tabs', ['items' => [['title' => 'Jeden', 'text' => '<p onclick="x()">Tekst.</p>']], 'layout' => 'diagonal']),
            'Titles in a row unless they say otherwise.',
        );
        self::assertSame('vertical', $this->content('tabs', ['layout' => 'vertical'])['layout']);
        self::assertSame(
            ['single' => false, 'open' => false, 'icon' => '', 'active' => 'chevron-up', 'position' => 'end', 'tag' => 'h3'],
            array_diff_key($this->content('accordion', [
                'single' => false, 'open' => false, 'icon' => '', 'active' => 'chevron-up', 'position' => 'end', 'tag' => 'h3',
            ]), ['items' => true]),
        );
        self::assertSame(
            ['items' => [
                ['type' => 'author', 'icon' => 'user-circle', 'before' => 'By', 'taxonomy' => 'category', 'text' => ''],
                ['type' => 'terms', 'icon' => '', 'before' => '', 'taxonomy' => 'tag', 'text' => ''],
                ['type' => 'date', 'icon' => '', 'before' => '', 'taxonomy' => 'category', 'text' => '<b>plain</b>'],
            ], 'layout' => 'horizontal'],
            $this->content('post-info', ['items' => [
                ['type' => 'author', 'icon' => 'user-circle', 'before' => " By
"],
                ['type' => 'terms', 'taxonomy' => 'tag'],
                ['text' => '<b>plain</b>'],
            ]]),
            'Each item a fact of the post, a date unless it says which; side by side unless one below another.',
        );
        self::assertSame(
            ['previous' => 'Older', 'next' => '', 'titles' => true, 'arrows' => false, 'category' => true],
            $this->content('post-navigation', ['previous' => ' Older ', 'arrows' => false, 'category' => true]),
        );
    }

    public function testTheAuthorAndCommentsBlocksHaveNothingToKeep(): void
    {
        self::assertSame([], $this->content('post-author', ['name' => 'Jan']));
        self::assertSame([], $this->content('post-comments', ['open' => true]));
    }

    public function testATableOfContentsKeepsItsLevelsOnceAndInOrder(): void
    {
        self::assertSame(
            ['title' => '', 'levels' => [2, 3, 4], 'numbers' => true, 'scope' => ''],
            $this->content('toc', []),
        );
        self::assertSame(
            ['title' => 'Spis', 'levels' => [2, 4, 6], 'numbers' => false, 'scope' => 'content'],
            $this->content('toc', ['title' => ' Spis ', 'levels' => [6, 2, 4, 2], 'numbers' => false, 'scope' => 'content']),
        );
    }

    public function testAnImageIsCopiedFromTheLibrary(): void
    {
        self::assertSame(
            ['media' => 7, 'src' => '/uploads/2026/12/team.jpg', 'width' => 800, 'height' => 600, 'alt' => 'Our team', 'url' => ''],
            $this->content('image', ['media' => 7, 'alt' => " Our\n team ", 'src' => 'https://evil.example/x.svg', 'width' => 1]),
        );
        self::assertSame(['media' => null, 'alt' => '', 'url' => ''], $this->content('image', []), 'An empty image waits for a file.');
    }

    public function testRefusesWhatItCannotRead(): void
    {
        $cases = [
            ['heading', 'not an object'],
            ['image', ['media' => 8]],
            ['image', ['media' => '7']],
            ['image', ['url' => 'javascript:alert(1)']],
            ['button', ['label' => 'Go', 'url' => 'java script:alert(1)']],
            ['counter', ['end' => '100']],
            ['counter', ['start' => INF]],
            ['counter', ['end' => 0.00001]],
            ['counter', ['end' => 1e10 + 0.5]],
            ['counter', ['end' => 1_000_000_000_000_000]],
            ['counter', ['duration' => -1]],
            ['counter', ['duration' => 2.5]],
            ['counter', ['separator' => ';']],
            ['html', ['html' => "<p>\xff</p>"]],
            ['posts', ['count' => '3']],
            ['toc', ['levels' => 'h2']],
            ['toc', ['levels' => [7]]],
            ['toc', ['levels' => ['2']]],
            ['toc', ['levels' => [1, 2, 3, 4, 5, 6, 1]]],
            ['social', ['items' => 'facebook']],
            ['icon', ['icon' => 'media:7']],
            ['icon', ['icon' => 'media:8']],
            ['icon-box', ['url' => 'javascript:alert(1)']],
            ['social', ['items' => [['network' => 'myspace', 'url' => '']]]],
            ['social', ['items' => [['network' => 'link', 'url' => 'javascript:alert(1)']]]],
            ['social', ['items' => array_fill(0, 21, ['network' => 'link', 'url' => ''])]],
            ['icon-list', ['items' => ['text']]],
            ['icon-list', ['items' => ['a' => ['text' => 'x']]]],
            ['icon-list', ['items' => [['url' => 'javascript:alert(1)']]]],
            ['icon-list', ['items' => [['icon' => 'media:8']]]],
            ['icon-list', ['items' => array_fill(0, 51, [])]],
            ['call-to-action', ['url' => 'javascript:alert(1)']],
            ['call-to-action', ['media' => 8]],
            ['post-info', ['items' => [['type' => 'comments']]]],
            ['gallery', ['images' => 'all']],
            ['accordion', ['items' => ['Co to jest?']]],
            ['accordion', ['items' => array_fill(0, 51, [])]],
            ['accordion', ['icon' => 'media:8']],
            ['tabs', ['items' => array_fill(0, 51, [])]],
            ['gallery', ['images' => [['media' => '7']]]],
            ['gallery', ['images' => [['media' => 8]]]],
            ['gallery', ['images' => array_fill(0, 301, ['media' => 7])]],
            ['carousel', ['images' => [['media' => '7']]]],
            ['carousel', ['images' => [['media' => 7, 'url' => 'javascript:alert(1)']]]],
            ['post-info', ['items' => ['author']]],
            ['post-info', ['items' => array_fill(0, 21, [])]],
        ];
        foreach ($cases as [$type, $content]) {
            try {
                $this->content($type, $content);
                self::fail("Accepted $type " . json_encode($content));
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('body', $exception->errors);
            }
        }
    }

    public function testOnlyTrustedAuthorsWriteRawHtml(): void
    {
        $map = ['html' => '<iframe src="/map"></iframe>'];
        self::assertSame($map, $this->content('html', $map));
        // Without content.html, a block already on the page may stay or move, unchanged.
        self::assertSame($map, $this->content('html', $map, ['<iframe src="/map"></iframe>']));

        $this->expectException(ValidationException::class);
        $this->content('html', ['html' => '<script>steal()</script>'], ['<iframe src="/map"></iframe>']);
    }

    /**
     * @param list<string>|null $keptHtml
     * @return array<string, mixed>
     */
    private function content(string $type, mixed $content, ?array $keptHtml = null): array
    {
        return Blocks::content(
            $type,
            $content,
            $keptHtml,
            static fn (int $id): ?array => match ($id) {
                7 => ['src' => '/uploads/2026/12/team.jpg', 'width' => 800, 'height' => 600],
                9 => ['src' => '/uploads/2026/12/road.svg', 'width' => 24, 'height' => 24],
                default => null,
            },
        );
    }
}
