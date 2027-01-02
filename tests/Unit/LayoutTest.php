<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\Toc;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Translator;
use Dotify\Lumos\View;
use PHPUnit\Framework\TestCase;

final class LayoutTest extends TestCase
{
    public function testKeepsADocumentInItsShape(): void
    {
        $document = Layout::clean(['v' => 1, 'extra' => 'x', 'sections' => [
            self::section('s1', [
                self::column('c1', [
                    ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Hi', 'tag' => 'h3'], 'style' => ['mobile' => []]],
                    self::section('s2', [self::column('c2', [
                        ['id' => 'b1', 'type' => 'button', 'children' => [], 'content' => ['label' => 'Go']],
                    ])]),
                ]),
                self::column('c3', []),
            ], ['desktop' => ['padding' => '40px 0']]),
        ]], null, true, true, self::images());

        self::assertSame(['v' => 1, 'sections' => [
            ['id' => 's1', 'type' => 'section', 'style' => ['desktop' => ['padding' => '40px 0']], 'children' => [
                ['id' => 'c1', 'type' => 'column', 'children' => [
                    ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Hi', 'tag' => 'h3']],
                    ['id' => 's2', 'type' => 'section', 'children' => [
                        ['id' => 'c2', 'type' => 'column', 'children' => [
                            ['id' => 'b1', 'type' => 'button', 'content' => [
                                'label' => 'Go', 'url' => '', 'icon' => '', 'position' => 'left',
                            ]],
                        ]],
                    ]],
                ]],
                ['id' => 'c3', 'type' => 'column', 'children' => []],
            ]],
        ]], $document);
    }

    public function testOnlyPlainTextAloneSkipsTheLayout(): void
    {
        $text = ['id' => 't', 'type' => 'text', 'content' => ['html' => '<p>Hi</p>']];
        $document = static fn (array $section): array => ['v' => 1, 'sections' => [$section]];
        self::assertSame('<p>Hi</p>', Layout::onlyText($document(self::section('s', [self::column('c', [$text])]))));

        $styled = ['desktop' => ['padding' => '4px']];
        self::assertNull(Layout::onlyText($document(self::section('s', [self::column('c', [$text])], $styled))));
        self::assertNull(Layout::onlyText($document(self::section('s', [self::column('c', [$text], $styled)]))));
        self::assertNull(Layout::onlyText($document(self::section('s', [self::column('c', [$text + ['style' => $styled]])]))));
        self::assertNull(Layout::onlyText($document(self::section('s', [self::column('c', [$text, $text])]))));
        self::assertNull(Layout::onlyText($document(self::section('s', [self::column('c', [$text]), self::column('d', [])]))));
        self::assertNull(Layout::onlyText($document(self::section('s', [self::column('c', [['type' => 'heading'] + $text])]))));
        self::assertNull(Layout::onlyText(['v' => 1, 'sections' => []]));
    }

    public function testRefusesABrokenTree(): void
    {
        $heading = ['id' => 'h1', 'type' => 'heading'];
        $script = ['id' => 'x1', 'type' => 'script'];
        $title = ['desktop' => ['title.color' => '#fff']];
        $eleven = array_map(static fn (int $n): array => self::column('c' . $n, []), range(10, 20));
        $cases = [
            'no version' => ['sections' => []],
            'sections not a list' => ['v' => 1, 'sections' => ['a' => self::section('s1', [self::column('c1', [])])]],
            'a column at the top' => ['v' => 1, 'sections' => [self::column('c1', [])]],
            'a block in a section' => ['v' => 1, 'sections' => [self::section('s1', [$heading])]],
            'a section with no columns' => ['v' => 1, 'sections' => [self::section('s1', [])]],
            'eleven columns' => ['v' => 1, 'sections' => [self::section('s1', $eleven)]],
            'two levels of inner sections' => ['v' => 1, 'sections' => [self::section('s1', [self::column('c1', [
                self::section('s2', [self::column('c2', [self::section('s3', [self::column('c3', [])])])]),
            ])])]],
            'the same id twice' => ['v' => 1, 'sections' => [self::section('s1', [self::column('s1', [])])]],
            'an id with capitals' => ['v' => 1, 'sections' => [self::section('S1', [self::column('c1', [])])]],
            'an unknown block' => ['v' => 1, 'sections' => [self::section('s1', [self::column('c1', [$script])])]],
            'children not a list' => ['v' => 1, 'sections' => [['children' => 'x'] + self::section('s1', [self::column('c1', [])])]],
            'a part the type lacks' => ['v' => 1, 'sections' => [self::section('s1', [self::column('c1', [])], $title)]],
            'a synced section in a column' => ['v' => 1, 'sections' => [self::section('s1', [self::column('c1', [
                ['id' => 'p1', 'type' => 'synced', 'content' => ['entry' => 9]],
            ])])]],
            'a synced section of no entry' => ['v' => 1, 'sections' => [['id' => 'p1', 'type' => 'synced', 'content' => ['entry' => '9']]]],
        ];
        foreach ($cases as $case => $input) {
            try {
                Layout::clean($input, null, true, true, self::images());
                self::fail('Accepted ' . $case);
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('body', $exception->errors, $case);
            }
        }
    }

    public function testOnlyDesignersChangeStyles(): void
    {
        $red = ['desktop' => ['title.color' => '#f00']];
        $green = ['desktop' => ['title.color' => '#0f0']];
        $stored = self::page([['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Old'], 'style' => $red]]);

        // New text, new blocks, a copy of a style already on the page, nothing at all: content, not design.
        self::edit([['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'New text', 'tag' => 'h3'], 'style' => $red]], $stored);
        self::edit([['id' => 'n1', 'type' => 'heading'], ['id' => 'h1', 'type' => 'heading', 'style' => $red]], $stored);
        self::edit([['id' => 'h1', 'type' => 'heading', 'style' => $red], ['id' => 'n1', 'type' => 'heading', 'style' => $red]], $stored);
        self::edit([], $stored);
        foreach (
            [
                'a changed style' => [['id' => 'h1', 'type' => 'heading', 'style' => $green]],
                'a removed style' => [['id' => 'h1', 'type' => 'heading']],
                'a new style' => [
                    ['id' => 'h1', 'type' => 'heading', 'style' => $red],
                    ['id' => 'n1', 'type' => 'heading', 'style' => $green],
                ],
            ] as $case => $blocks
        ) {
            try {
                self::edit($blocks, $stored);
                self::fail('Accepted ' . $case);
            } catch (ValidationException $exception) {
                self::assertSame(['body' => 'Only people allowed to change the design can change styles.'], $exception->errors, $case);
            }
        }

        $recoloured = self::page([['id' => 'h1', 'type' => 'heading', 'style' => $green]]);
        $designed = Layout::clean($recoloured, $stored, true, false, self::images());
        self::assertStringContainsString('{"title.color":"#0f0"}', (string) json_encode($designed), 'A designer may.');
    }

    public function testRawHtmlStaysAsStoredWithoutThePermission(): void
    {
        $map = ['id' => 'm1', 'type' => 'html', 'content' => ['html' => '<iframe src="/map"></iframe>']];
        $stored = self::page([$map]);
        $moved = Layout::clean(self::page([['id' => 'h1', 'type' => 'heading'], $map]), $stored, true, false, self::images());
        self::assertSame(['v' => 1, 'sections' => [['id' => 's1', 'type' => 'section', 'children' => [
            ['id' => 'c1', 'type' => 'column', 'children' => [
                ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => '', 'tag' => 'h2']],
                $map,
            ]],
        ]]]], $moved);

        $this->expectException(ValidationException::class);
        $script = ['id' => 'm2', 'type' => 'html', 'content' => ['html' => '<script>x()</script>']];
        Layout::clean(self::page([$map, $script]), $stored, true, false, self::images());
    }

    public function testDrawsTheDocumentWithItsCss(): void
    {
        $page = Layout::render(Layout::clean(['v' => 1, 'sections' => [
            self::section('s1', [
                self::column('c1', [
                    ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Tom &amp; Jerry', 'tag' => 'h3'], 'style' => [
                        'desktop' => ['title.color' => '#fff'],
                        'mobile' => ['title.font-size' => '28px'],
                    ]],
                    ['id' => 'b1', 'type' => 'button', 'content' => ['label' => 'Go <now>', 'url' => '/a?b=1&c=2'], 'style' => [
                        'desktop' => ['link:hover.background-color' => '#000'],
                    ]],
                ], ['desktop' => ['width' => '50%', 'padding' => '20px'], 'tablet' => ['width' => '100%']]),
                self::column('c2', [['id' => 't1', 'type' => 'text', 'content' => ['html' => '<p>Text</p>']]]),
            ], ['desktop' => ['gap' => '20px', 'max-width' => 'none', 'background-color' => '#1d1d1b', ':hover.opacity' => '0.9']]),
        ]], null, true, true, self::images()), self::view());

        self::assertSame(
            '<section class="l-section l-n-s1"><div class="l-container">'
            . '<div class="l-column l-n-c1"><div class="l-wrap">'
            . '<div class="l-w l-heading l-n-h1"><h3 class="l-heading__title">Tom &amp; Jerry</h3></div>'
            . '<div class="l-w l-button l-n-b1"><a class="l-button__link" href="/a?b=1&amp;c=2">Go &lt;now&gt;</a></div>'
            . '</div></div>'
            . '<div class="l-column"><div class="l-wrap"><div class="l-w l-text"><p>Text</p></div></div></div>'
            . '</div></section>',
            (string) preg_replace('/>\s+</', '><', trim($page['html'])),
        );
        self::assertStringStartsWith('.l-section{position:relative}', $page['css'], 'The base CSS comes first.');
        self::assertStringContainsString('.l-heading__title{margin:0;padding:0;line-height:1}', $page['css']);
        self::assertStringNotContainsString('.l-counter', $page['css'], 'Only types on the page bring CSS.');
        self::assertStringEndsWith(
            '.l-n-s1:hover{opacity:0.9}.l-n-s1{background-color:#1d1d1b}.l-n-s1>.l-container{--l-gap:20px;max-width:none}'
            . '.l-n-c1>.l-wrap{padding:20px}'
            . '.l-n-h1 .l-heading__title{color:#fff}'
            . '.l-n-b1 .l-button__link:hover{background-color:#000}'
            . '@media(min-width:768px){.l-n-c1{width:50%;flex:none}}'
            . '@media(min-width:768px) and (max-width:1024px){.l-n-c1{width:100%;flex:none}}'
            . '@media(max-width:767px){.l-n-h1 .l-heading__title{font-size:28px}}',
            $page['css'],
        );
        self::assertSame([], $page['scripts'], 'No block on the page needs a script.');
    }

    public function testACounterBringsItsScriptAndShowsItsNumber(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'n1', 'type' => 'counter', 'content' => ['end' => 1500, 'suffix' => '+', 'separator' => ' ', 'title' => 'klientów']],
        ]), null, true, true, self::images()), self::view());

        self::assertSame(['assets/blocks/counter.js'], $page['scripts']);
        self::assertStringContainsString('data-l-count="1500" data-l-from="0"', $page['html']);
        self::assertStringContainsString('>1 500</span>', $page['html'], 'Without the script the final number shows.');
        self::assertStringContainsString('<div class="l-counter__title">klientów</div>', $page['html']);
        self::assertStringContainsString('.l-counter__number{', $page['css']);
    }

    public function testSocialIconsLinkOutAndAnAnchorIsATarget(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'a1', 'type' => 'anchor', 'content' => ['anchor' => 'etyka']],
            ['id' => 'so1', 'type' => 'social', 'content' => ['items' => [
                ['network' => 'facebook', 'url' => 'https://www.facebook.com/lumos'],
                ['network' => 'email', 'url' => 'mailto:hi@example.com'],
                ['network' => 'link', 'url' => ''],
            ]], 'style' => ['desktop' => ['list.gap' => '9px']]],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString('<div class="l-w l-anchor"><div class="l-anchor__target" id="etyka"></div></div>', $html);
        self::assertStringContainsString(
            '<a class="l-social__icon l-social__icon--facebook" href="https://www.facebook.com/lumos" target="_blank" rel="noopener"'
            . ' aria-label="Facebook">',
            $html,
            'An address on the web opens in a new tab.',
        );
        $email = '<a class="l-social__icon l-social__icon--email" href="mailto:hi@example.com" aria-label="Email">';
        self::assertStringContainsString($email, $html);
        $waiting = '<a class="l-social__icon l-social__icon--link" aria-label="Link">';
        self::assertStringContainsString($waiting, $html, 'An icon may wait for its link.');
        self::assertStringContainsString('.l-social__icon--facebook{', $page['css']);
        self::assertStringContainsString('.l-n-so1 .l-social__list{gap:9px}', $page['css'], 'A part\'s gap is its own, not a section\'s.');
        self::assertStringContainsString('.l-w.l-anchor:not(:last-child){margin-bottom:0}', $page['css']);
        self::assertSame([], $page['scripts']);
    }

    public function testATableOfContentsInTheContentScopeListsOnlyTheHeadingsInsideIt(): void
    {
        $nav = static fn (string $scope): string => '<nav class="l-toc__nav"><!--l-toc:2|ul' . $scope . '--></nav>';
        $page = '<h2>Before</h2><!--l-content--><h2>Inside</h2><!--/l-content--><h2>Related</h2>';

        $html = Toc::apply($nav('|content') . $page);
        self::assertStringContainsString('>Inside</a>', $html);
        self::assertStringNotContainsString('>Before</a>', $html);
        self::assertStringNotContainsString('>Related</a>', $html);
        self::assertStringContainsString('>Related</a>', Toc::apply($nav('') . $page), 'Without a scope it lists the page.');
    }

    public function testATableOfContentsLinksTheHeadingsOfThePageAndGivesThemIds(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 't1', 'type' => 'toc', 'content' => ['title' => 'Spis', 'levels' => [2, 3]]],
            ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Wstęp', 'tag' => 'h1']],
            ['id' => 'h2', 'type' => 'heading', 'content' => ['html' => 'Zażółć <em>gęślą</em>', 'tag' => 'h2']],
            ['id' => 'h3', 'type' => 'heading', 'content' => ['html' => 'Zażółć gęślą', 'tag' => 'h3']],
            ['id' => 'x1', 'type' => 'html', 'content' => ['html' => '<h2 id="mine">Własny</h2><h4>Pominięty</h4>']],
            ['id' => 't2', 'type' => 'toc', 'content' => ['levels' => [5], 'numbers' => false]],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString('<h2 class="l-heading__title" id="zazolc-gesla">', $html);
        self::assertStringContainsString('<h3 class="l-heading__title" id="zazolc-gesla-2">', $html, 'A second one is told apart.');
        self::assertStringContainsString(
            '<ol class="l-toc__list">'
            . '<li class="l-toc__item l-toc__item--d1"><a class="l-toc__link" href="#zazolc-gesla">Zażółć gęślą</a></li>'
            . '<li class="l-toc__item l-toc__item--d2"><a class="l-toc__link" href="#zazolc-gesla-2">Zażółć gęślą</a></li>'
            . '<li class="l-toc__item l-toc__item--d1"><a class="l-toc__link" href="#mine">Własny</a></li></ol>',
            $html,
            'The levels chosen, headings with an id keep it, and it works without a script.',
        );
        self::assertStringContainsString('<p class="l-toc__title">Spis</p>', $html);
        self::assertStringNotContainsString('Pominięty</a>', $html);
        self::assertSame(1, substr_count($html, '<nav class="l-toc__nav"'), 'One with nothing to list is left out.');
        self::assertSame([], $page['scripts']);
    }

    public function testBoxesDrawTheirIconOrImageBesideTheText(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'ib1', 'type' => 'icon-box', 'content' => [
                'icon' => 'phone-solid', 'title' => 'Zadzwoń', 'text' => 'Od 8 do 16', 'url' => '/kontakt', 'position' => 'left',
            ]],
            ['id' => 'mb1', 'type' => 'image-box', 'content' => ['media' => 7, 'title' => 'Zespół']],
            ['id' => 'ic1', 'type' => 'icon', 'content' => ['icon' => 'star']],
            ['id' => 'bt1', 'type' => 'button', 'content' => ['label' => 'Go', 'icon' => 'star', 'position' => 'right']],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString('<div class="l-icon-box__box l-icon-box__box--left">'
            . '<a class="l-icon-box__icon" href="/kontakt" tabindex="-1" aria-hidden="true">'
            . '<svg viewBox="0 0 24 24" fill="currentColor"', $html);
        self::assertStringContainsString('<h3 class="l-icon-box__title"><a href="/kontakt">Zadzwoń</a></h3>'
            . '<p class="l-icon-box__text">Od 8 do 16</p>', $html);
        self::assertStringContainsString('<span class="l-image-box__media">'
            . '<img class="l-image-box__img" src="/uploads/2026/12/team.jpg" alt=""'
            . ' width="800" height="600" fetchpriority="high" decoding="async"></span>', $html);
        self::assertStringContainsString('<span class="l-icon__icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor"', $html);
        self::assertStringContainsString('<a class="l-button__link l-button__link--right"><span class="l-button__icon"><svg ', $html);
        self::assertStringContainsString('</span>Go</a>', $html);
        self::assertStringContainsString('.l-icon-box__box{', $page['css']);
        self::assertStringContainsString('.l-image-box__media{', $page['css']);
    }

    public function testAnIconListColoursAnItemsIconWhenThePointerIsOverTheItem(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'il1', 'type' => 'icon-list', 'content' => ['layout' => 'horizontal', 'items' => [
                ['icon' => 'chevron-right-solid', 'text' => 'Artykuły', 'url' => '/artykuly'],
                ['icon' => '', 'text' => 'Bez linku', 'url' => ''],
            ]], 'style' => ['desktop' => ['icon:hover.color' => '#211f60', 'list.gap' => '9px', 'item:hover.opacity' => '0.8']]],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString('<ul class="l-icon-list__list l-icon-list__list--horizontal">'
            . '<li><a class="l-icon-list__item" href="/artykuly"><span class="l-icon-list__icon"><svg viewBox="0 0 24 24"', $html);
        $plain = '<li><span class="l-icon-list__item"><span class="l-icon-list__text">Bez linku</span></span></li>';
        self::assertStringContainsString($plain, $html, 'An item without a link or an icon.');
        self::assertStringContainsString('.l-n-il1 .l-icon-list__item:hover .l-icon-list__icon{color:#211f60}', $page['css']);
        self::assertStringContainsString('.l-n-il1 .l-icon-list__item:hover{opacity:0.8}', $page['css'], 'The item\'s own hover.');
        self::assertStringContainsString('.l-n-il1 .l-icon-list__list{gap:9px}', $page['css']);
    }

    public function testACallToActionCanBeOneLinkAndChangesAsAWholeOnHover(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'ca1', 'type' => 'call-to-action', 'content' => [
                'media' => 7, 'url' => '/work', 'title' => 'Our work', 'button' => 'See it', 'link' => 'box', 'ribbon' => 'New',
            ], 'style' => ['desktop' => ['title:hover.color' => '#b41618', 'button:hover.color' => '#fff']]],
            ['id' => 'ca2', 'type' => 'call-to-action', 'content' => [
                'url' => '/join', 'title' => 'Join', 'button' => 'Go', 'zoom' => false,
            ]],
            ['id' => 'ib1', 'type' => 'image-box', 'content' => ['title' => 'Bez obrazu']],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString('<a class="l-call-to-action__box l-call-to-action__box--classic l-call-to-action__box--top'
            . ' l-call-to-action__box--zoom" href="/work"><div class="l-call-to-action__media"><img class="l-call-to-action__img"', $html);
        self::assertStringContainsString('<h2 class="l-call-to-action__title">Our work</h2><div class="l-call-to-action__action">'
            . '<span class="l-call-to-action__button">See it</span></div>', $html, 'No link inside the link.');
        self::assertStringContainsString('<div class="l-call-to-action__ribbon">New</div>', $html);
        self::assertStringContainsString('<div class="l-call-to-action__box l-call-to-action__box--classic l-call-to-action__box--top">'
            . '<div class="l-call-to-action__content">', $html, 'No image, no zoom, no link around it.');
        self::assertStringContainsString('<a class="l-call-to-action__button" href="/join">Go</a>', $html);
        self::assertStringContainsString('<div class="l-image-box__box l-image-box__box--top"><div class="l-image-box__content">', $html);
        self::assertStringContainsString('.l-n-ca1 .l-call-to-action__box:hover .l-call-to-action__title{color:#b41618}', $page['css']);
        self::assertStringContainsString('.l-n-ca1 .l-call-to-action__box:hover .l-call-to-action__button{color:#fff}', $page['css']);
    }

    public function testShareButtonsLinkToEachNetworkWithThePageAddress(): void
    {
        $view = self::view();
        $view->share('request', new Request('GET', '/o-nas', '', host: 'dotify.biz', secure: true));
        $view->share('siteName', 'Dotify & Co');
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'sh1', 'type' => 'share', 'content' => ['networks' => ['print', 'x', 'email', 'whatsapp', 'x'], 'labels' => false]],
        ]), null, true, true, self::images()), $view);
        $html = $page['html'];

        self::assertStringContainsString(
            'href="https://x.com/intent/post?url=https%3A%2F%2Fdotify.biz%2Fo-nas&amp;text=Dotify+%26+Co" target="_blank"'
            . ' rel="noopener" aria-label="X">',
            $html,
        );
        self::assertStringContainsString('href="mailto:?subject=Dotify%20%26%20Co&amp;body=https%3A%2F%2Fdotify.biz%2Fo-nas"', $html);
        $print = '<button class="l-share__item l-share__item--print" type="button" data-l-print aria-label="Print">';
        self::assertStringContainsString($print, $html);
        self::assertSame(3, substr_count($html, 'class="l-share__item'), 'Each network once, and none Lumos has no button for.');
        self::assertStringNotContainsString('<span>', $html, 'Icons only.');
        self::assertContains('assets/blocks/share.js', $page['scripts']);
    }

    public function testAnAnimatedHeadlineShowsItsFirstWordUntilItsScriptTurnsThem(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'h1', 'type' => 'headline', 'content' => [
                'before' => 'Jesteśmy', 'words' => ['kompetentni.', ' ', '<b>otwarci.</b>'], 'after' => '', 'tag' => 'h1',
                'effect' => 'spin', 'delay' => 10,
            ], 'style' => ['desktop' => ['words.color' => '#B41618']]],
            ['id' => 'h2', 'type' => 'headline', 'content' => ['before' => 'Tylko', 'words' => ['jedno'], 'effect' => 'fade']],
        ]), null, true, true, self::images()), self::view());
        $html = $page['html'];

        self::assertStringContainsString(
            '<h1 class="l-headline__title">Jesteśmy <span class="l-headline__words" data-l-words="[&quot;kompetentni.&quot;,'
            . '&quot;&lt;b&gt;otwarci.&lt;/b&gt;&quot;]" data-l-effect="typing" data-l-delay="500">kompetentni.</span> </h1>',
            $html,
        );
        self::assertStringContainsString('<h2 class="l-headline__title">Tylko <span class="l-headline__words">jedno</span> </h2>', $html);
        self::assertStringContainsString('.l-n-h1 .l-headline__words{color:#B41618}', $page['css']);
        self::assertContains('assets/blocks/headline.js', $page['scripts']);
    }

    public function testAPricingTableShowsItsPriceFeaturesButtonAndRibbon(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'p1', 'type' => 'pricing', 'content' => [
                'title' => 'Bronze', 'tag' => 'h3', 'price' => '35', 'currency' => ' zł', 'after' => true, 'period' => '/miesiąc',
                'features' => [['text' => 'cPanel'], ['text' => 'Wsparcie <24/7>', 'off' => true], ['text' => ' ']],
                'button' => 'Chcę go!', 'url' => 'mailto:hi@example.com?subject=Bronze', 'ribbon' => 'Hobby',
            ], 'style' => ['desktop' => ['button.background-color' => '#B41618']]],
            ['id' => 'p2', 'type' => 'pricing', 'content' => ['title' => 'Promo', 'price' => '99', 'sale' => '89', 'currency' => '$']],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString(
            '<div class="l-pricing__box"><span class="l-pricing__ribbon">Hobby</span><h3 class="l-pricing__title">Bronze</h3>'
            . '<p class="l-pricing__tag"><span class="l-pricing__price">35<span class="l-pricing__currency"> zł</span></span>'
            . '<span class="l-pricing__period">/miesiąc</span></p><ul class="l-pricing__list"><li class="l-pricing__item">cPanel</li>'
            . '<li class="l-pricing__item l-pricing__item--off"><del>Wsparcie &lt;24/7&gt;</del></li></ul>'
            . '<a class="l-pricing__button" href="mailto:hi@example.com?subject=Bronze">Chcę go!</a></div>',
            $html,
        );
        self::assertStringContainsString(
            '<del class="l-pricing__price l-pricing__price--was"><span class="l-pricing__currency">$</span>99</del>'
            . '<span class="l-pricing__price"><span class="l-pricing__currency">$</span>89</span>',
            $html,
        );
        self::assertSame(1, substr_count($html, 'l-pricing__button'), 'No button without a label.');
        self::assertStringContainsString('.l-n-p1 .l-pricing__button{background-color:#B41618}', $page['css']);
    }

    public function testACalendarDrawsTheMonthOfItsNextEventAndListsThemAll(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'k1', 'type' => 'calendar', 'content' => ['events' => [
                ['title' => 'Late <b>', 'start' => '2099-06-01', 'all' => true, 'url' => '/late'],
                ['title' => 'Zlot', 'start' => '2099-05-30T18:30', 'end' => '2099-06-01T20:00', 'text' => 'Na <rynku>'],
                ['title' => 'No start', 'start' => 'soon'],
                ['title' => 'Old', 'start' => '2001-01-01'],
            ]]],
            ['id' => 'k2', 'type' => 'calendar', 'content' => ['events' => [['title' => 'Old', 'start' => '2001-01-15']]]],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString('<caption class="l-calendar__month">May 2099</caption>', $html);
        self::assertStringContainsString(
            '<span class="l-calendar__number">30</span><span class="l-calendar__event">Zlot</span>',
            $html,
        );
        self::assertSame(
            2,
            substr_count($html, '<span class="l-calendar__event">Zlot</span>'),
            'On each day it lasts, in the month shown.',
        );
        self::assertStringContainsString('<a class="l-calendar__title" href="/late">Late &lt;b&gt;</a>', $html);
        self::assertStringContainsString(
            '<time datetime="2099-05-30T18:30">30 May 2099, 18:30</time> &ndash; <time datetime="2099-06-01T20:00">',
            $html,
        );
        self::assertStringContainsString('<span class="l-calendar__text">Na &lt;rynku&gt;</span>', $html);
        self::assertStringNotContainsString('No start', $html);
        self::assertStringContainsString(
            '<caption class="l-calendar__month">January 2001</caption>',
            $html,
            'Past events only: the last one.',
        );
    }

    public function testAMapAsksGoogleForNothingUntilItIsOpened(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'm1', 'type' => 'map', 'content' => ['address' => 'ul. Podmiejska 18/3, Chorzów', 'zoom' => 99],
                'style' => ['desktop' => ['frame.height' => '450px']]],
            ['id' => 'm2', 'type' => 'map', 'content' => []],
        ]), null, true, true, self::images()), self::view());
        $html = $page['html'];

        self::assertStringContainsString(
            '<a class="l-map__open" href="https://www.google.com/maps/search/?api=1&amp;query=ul.+Podmiejska+18%2F3%2C+Chorz%C3%B3w"'
            . ' data-l-map="https://maps.google.com/maps?q=ul.+Podmiejska+18%2F3%2C+Chorz%C3%B3w&amp;z=20&amp;output=embed">',
            $html,
        );
        self::assertSame(1, substr_count($html, 'l-map__frame'), 'Without an address, nothing.');
        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringContainsString('.l-n-m1 .l-map__frame{height:450px}', $page['css']);
        self::assertContains('assets/blocks/map.js', $page['scripts']);
    }

    public function testAnAnimationKeepsItsShapeAndLoadsItsScript(): void
    {
        // Animation 8 is a Lottie file of 400 by 300; image 7 is not one.
        $animations = static fn (int $id, bool $animation = false): ?array => $animation && $id === 8
            ? ['src' => '/uploads/2026/12/hero.json', 'width' => 400, 'height' => 300] : null;
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'a1', 'type' => 'lottie', 'content' => ['media' => 8, 'loop' => true, 'label' => 'A spinning globe']],
            ['id' => 'a2', 'type' => 'lottie', 'content' => ['media' => 8, 'loop' => false, 'label' => '']],
            ['id' => 'a3', 'type' => 'lottie', 'content' => ['media' => null, 'loop' => true, 'label' => '']],
        ]), null, true, true, $animations), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString(
            '<div class="l-lottie" data-l-src="/uploads/2026/12/hero.json" data-l-loop="1"><div class="l-lottie__stage"'
            . ' role="img" aria-label="A spinning globe"><svg class="l-lottie__size" width="400" height="300" viewBox="0 0 400 300"',
            $html,
        );
        self::assertStringContainsString('data-l-loop="0"><div class="l-lottie__stage" aria-hidden="true">', $html, 'A decoration.');
        self::assertSame(2, substr_count($html, 'class="l-lottie"'), 'Without a file, nothing.');
        self::assertSame(1, substr_count($html, 'l-lottie__pause'), 'Only a looping one can be paused.');
        self::assertContains('assets/blocks/lottie.js', $page['scripts']);
        self::assertStringContainsString('.l-lottie{', $page['css']);

        $this->expectException(ValidationException::class);
        Layout::clean(self::page([['id' => 'a4', 'type' => 'lottie', 'content' => ['media' => 7]]]), null, true, true, $animations);
    }

    public function testAVideoShowsItsCoverAndLoadsYouTubeOnlyWhenPlayed(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'v1', 'type' => 'video', 'content' => ['youtube' => 'O4n1idqdHyY', 'start' => 15, 'media' => 7, 'alt' => 'Zlot'],
                'style' => ['desktop' => ['frame.aspect-ratio' => '4 / 3']]],
            ['id' => 'v2', 'type' => 'video', 'content' => ['youtube' => 'javascript:x']],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString(
            '<div class="l-video__frame"><img class="l-video__poster" src="/uploads/2026/12/team.jpg" alt="Zlot" width="800"'
            . ' height="600" fetchpriority="high" decoding="async">'
            . '<a class="l-video__play" href="https://www.youtube.com/watch?v=O4n1idqdHyY&amp;t=15s"'
            . ' data-l-video="https://www.youtube-nocookie.com/embed/O4n1idqdHyY?autoplay=1&amp;start=15"'
            . ' aria-label="Play the video"><svg',
            $html,
        );
        self::assertSame(1, substr_count($html, 'l-video__frame'), 'Without a YouTube video, nothing.');
        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringContainsString('.l-n-v1 .l-video__frame{aspect-ratio:4 / 3}', $page['css']);
        self::assertContains('assets/blocks/video.js', $page['scripts']);
    }

    public function testACarouselSlideCanLinkAndHaveACaption(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'ca1', 'type' => 'carousel', 'content' => ['images' => [
                ['media' => 7, 'url' => '/oferta', 'caption' => 'Biuro <b>x</b>'], ['media' => 7],
            ]]],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/\s+/', ' ', $page['html']);

        self::assertStringContainsString('<a class="l-carousel__link" href="/oferta"><img', $html);
        self::assertStringContainsString('<p class="l-carousel__caption">Biuro &lt;b&gt;x&lt;/b&gt;</p>', $html);
        self::assertSame(1, substr_count($html, 'l-carousel__link"'), 'Only the slide with an address links.');
    }

    public function testACarouselSlidesItsImagesWithItsScript(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'ca1', 'type' => 'carousel', 'content' => [
                'images' => [['media' => 7, 'alt' => 'Zespół'], ['media' => 7]], 'delay' => 3000,
            ],
                'style' => ['desktop' => ['slide.width' => '25%'], 'mobile' => ['slide.width' => '50%']]],
            ['id' => 'ca2', 'type' => 'carousel', 'content' => ['images' => [], 'arrows' => false]],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/\s+/', ' ', $page['html']);

        self::assertStringContainsString('<div class="l-carousel__box" data-l-carousel="{&quot;autoplay&quot;:true,&quot;delay&quot;:3000,'
            . '&quot;loop&quot;:true}"> <div class="l-carousel__track" tabindex="0"> <div class="l-carousel__slide"><img'
            . ' class="l-carousel__img" src="/uploads/2026/12/team.jpg" alt="Zespół" width="800" height="600"', $html);
        self::assertStringContainsString('<button class="l-carousel__arrow l-carousel__arrow--next" type="button" data-l-step="1"'
            . ' aria-label="Next image" hidden>', $html, 'Its arrows wait for the script.');
        self::assertStringContainsString('<div class="l-carousel__dots" data-l-label="Image" hidden></div>', $html);
        self::assertStringContainsString('<button class="l-carousel__pause" type="button" aria-label="Pause the slideshow"'
            . ' data-l-play="Play the slideshow" hidden>', $html, 'Moving on its own, it can be stopped (WCAG 2.2.2).');
        self::assertSame(1, substr_count($html, 'l-carousel__box'), 'One without images draws nothing.');
        self::assertStringContainsString('.l-n-ca1 .l-carousel__slide{width:25%}', $page['css']);
        self::assertContains('assets/blocks/carousel.js', $page['scripts']);
    }

    public function testEntranceAnimationsWaitForTheirScriptOutsideTheEditor(): void
    {
        $document = Layout::clean(self::page([
            ['id' => 'mo1', 'type' => 'heading', 'content' => ['html' => 'Witaj'], 'style' => [
                'desktop' => ['animation-name' => 'l-fade-in-up', 'animation-delay' => '400ms', 'animation-duration' => '2s'],
                'mobile' => ['animation-name' => 'none'],
            ]],
        ]), null, true, true, self::images());
        $page = Layout::render($document, self::view());

        self::assertStringContainsString('.l-n-mo1{animation-delay:400ms;animation-duration:2s;animation-name:l-fade-in-up}', $page['css']);
        self::assertStringContainsString('@keyframes l-fade-in-up', $page['css']);
        self::assertContains('assets/blocks/motion.js', $page['scripts']);
        $editor = Layout::render($document, self::view(), true);
        self::assertStringNotContainsString('@keyframes', $editor['css'], 'The editor shows it still.');
        self::assertNotContains('assets/blocks/motion.js', $editor['scripts']);
        $this->expectException(ValidationException::class);
        Layout::clean(self::page([
            ['id' => 'mo2', 'type' => 'heading', 'content' => ['html' => 'x'], 'style' => ['desktop' => ['animation-name' => 'spin']]],
        ]), null, true, true, self::images());
    }

    public function testAGalleryLinksItsImagesForTheLightbox(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'ga1', 'type' => 'gallery', 'content' => ['images' => [['media' => 7, 'alt' => 'Zespół'], ['media' => 7]]],
                'style' => [
                    'tablet' => ['grid.grid-template-columns' => 'repeat(3,minmax(0,1fr))'], 'desktop' => ['img.aspect-ratio' => 'auto'],
                ]],
            ['id' => 'ga2', 'type' => 'gallery', 'content' => ['images' => [['media' => 7]], 'lightbox' => false]],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString('<a class="l-gallery__item" href="/uploads/2026/12/team.jpg"><img class="l-gallery__img"'
            . ' src="/uploads/2026/12/team.jpg" alt="Zespół" width="800" height="600"', $html);
        self::assertStringContainsString('data-l-lightbox data-l-close="Close"', $html);
        self::assertStringContainsString('<template><svg', $html, 'The lightbox\'s icons.');
        self::assertStringContainsString('<span class="l-gallery__item"><img class="l-gallery__img"', $html, 'No lightbox, no link.');
        self::assertStringContainsString('.l-n-ga1 .l-gallery__img{aspect-ratio:auto}', $page['css']);
        $columns = '@media(max-width:1024px){.l-n-ga1 .l-gallery__grid{grid-template-columns:repeat(3,minmax(0,1fr))}';
        self::assertStringContainsString($columns, $page['css']);
        self::assertContains('assets/blocks/gallery.js', $page['scripts']);
    }

    public function testAnAccordionOpensOneItemAtATime(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'ac1', 'type' => 'accordion', 'content' => ['items' => [
                ['title' => 'Co to jest?', 'text' => '<p>Religia.</p>'], ['title' => 'Dlaczego?', 'text' => '<p>Bo tak.</p>'],
            ]]],
            ['id' => 'ac2', 'type' => 'accordion', 'content' => [
                'items' => [['title' => 'Pytanie', 'text' => '']], 'single' => false, 'open' => false, 'icon' => '', 'active' => '',
                'tag' => 'h3',
            ]],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', $page['html']);

        self::assertStringContainsString('<details class="l-accordion__item" name="l-accordion-ac1" open><summary class="l-accordion__title'
            . ' l-accordion__title--start"><span class="l-accordion__icon"><span class="l-accordion__closed"><svg', $html);
        self::assertStringContainsString('<span class="l-accordion__label">Co to jest?</span></summary>'
            . '<div class="l-accordion__text"><p>Religia.</p></div></details>', $html);
        $closed = '<details class="l-accordion__item" name="l-accordion-ac1"><summary';
        self::assertStringContainsString($closed, $html, 'Only the first open.');
        self::assertStringContainsString('<details class="l-accordion__item"><summary class="l-accordion__title l-accordion__title--start">'
            . '<h3 class="l-accordion__label">Pytanie</h3>', $html, 'Any number open, all closed, no icons.');
        self::assertStringContainsString('.l-accordion__item{border:1px solid #d5d8dc}', $page['css']);
    }

    public function testTabsShowTheFirstTextAndLoadTheirScript(): void
    {
        $page = Layout::render(Layout::clean(self::page([
            ['id' => 'tb1', 'type' => 'tabs', 'content' => ['items' => [
                ['title' => 'Jeden', 'text' => '<p>Raz.</p>'], ['title' => 'Dwa', 'text' => '<p>Dwa razy.</p>'],
            ], 'layout' => 'vertical']],
        ]), null, true, true, self::images()), self::view());
        $html = (string) preg_replace('/>\s+</', '><', (string) preg_replace('/\s+(?=[a-z-]+=")/', ' ', $page['html']));

        self::assertStringContainsString('<div class="l-tabs__box l-tabs__box--vertical"><div class="l-tabs__bar" role="tablist"'
            . ' aria-orientation="vertical"><button class="l-tabs__tab l-tabs__current" id="l-tab-tb1-0" type="button" role="tab"'
            . ' aria-selected="true" aria-controls="l-panel-tb1-0">Jeden</button>', $html);
        self::assertStringContainsString('<button class="l-tabs__tab l-tabs__title" id="l-tab-tb1-1" type="button" role="tab"'
            . ' aria-selected="false" aria-controls="l-panel-tb1-1" tabindex="-1">Dwa</button>', $html);
        self::assertStringContainsString('<div class="l-tabs__panel" id="l-panel-tb1-0" role="tabpanel" aria-labelledby="l-tab-tb1-0"'
            . ' tabindex="0"><p>Raz.</p></div>', $html, 'The first text shows.');
        self::assertStringContainsString('aria-labelledby="l-tab-tb1-1" tabindex="0" hidden><p>Dwa razy.</p></div>', $html);
        self::assertContains('assets/blocks/tabs.js', $page['scripts']);
    }

    public function testOnlyImagesBelowTheFirstSectionWait(): void
    {
        $image = ['type' => 'image', 'content' => ['media' => 7, 'alt' => 'Team "A"']];
        $page = Layout::render(Layout::clean(['v' => 1, 'sections' => [
            self::section('s1', [self::column('c1', [['id' => 'i1'] + $image, ['id' => 'i1b'] + $image])]),
            self::section('s2', [self::column('c2', [
                ['id' => 'i2', 'content' => $image['content'] + ['url' => 'https://example.com']] + $image,
            ])]),
        ]], null, true, true, self::images()), self::view());

        self::assertStringContainsString(
            '<img class="l-image__img" src="/uploads/2026/12/team.jpg" alt="Team &quot;A&quot;" width="800" height="600"'
            . ' fetchpriority="high" decoding="async">',
            $page['html'],
        );
        self::assertStringContainsString(
            '<img class="l-image__img" src="/uploads/2026/12/team.jpg" alt="Team &quot;A&quot;" width="800" height="600" decoding="async">',
            $page['html'],
            'The first section shows the rest at once.',
        );
        self::assertSame(1, substr_count($page['html'], 'fetchpriority'));
        self::assertStringContainsString(
            '<a href="https://example.com"><img class="l-image__img" src="/uploads/2026/12/team.jpg" alt="Team &quot;A&quot;" width="800"'
            . ' height="600" loading="lazy" decoding="async"></a>',
            $page['html'],
        );
    }

    public function testDrawsOnlyIdsAndStylesCleanWouldKeep(): void
    {
        // As if a module stored a body without clean(): what is printed into attributes and CSS is checked again.
        $page = Layout::render(['v' => 1, 'sections' => [
            ['id' => 's1" onmouseover="alert(1)', 'type' => 'section', 'children' => []],
            ['id' => 's2', 'type' => 'section', 'style' => ['desktop' => ['color' => 'red}</style><script>alert(1)']], 'children' => []],
        ]], self::view());

        self::assertSame('<section class="l-section"><div class="l-container"></div></section>', $page['html']);
        self::assertStringNotContainsString('alert', $page['css']);
    }

    public function testASectionsOverlayLiesOverItsBackgroundAndUnderItsColumns(): void
    {
        $document = Layout::clean(['v' => 1, 'sections' => [
            self::section('s1', [self::column('c1', [])], ['desktop' => [
                'background-color' => '#000', 'overlay.background-image' => 'radial-gradient(at center center, #FFFFFF 0%, #00000000 100%)',
                'overlay.opacity' => '0.63',
            ]]),
        ]], null, true, true, self::images());
        $css = Layout::render($document, new View([LUMOS_ROOT . '/views'], new Translator('en', []), ''))['css'];

        self::assertStringContainsString(
            '.l-n-s1{background-color:#000}.l-n-s1::before{background-image:radial-gradient(at center center, #FFFFFF 0%, #00000000 100%);'
            . 'opacity:0.63}',
            $css,
        );
    }

    public function testTwoDocumentsOnOnePageWithTheSameNodeIdsKeepTheirOwnStyles(): void
    {
        // A pop-up copied in Elementor keeps the ids of the one it was copied from.
        $popup = static fn (string $align): array => Layout::clean(['v' => 1, 'sections' => [
            self::section('s1', [self::column('c1', [])], ['desktop' => ['text-align' => $align], 'mobile' => ['text-align' => 'center']]),
        ]], null, true, true, self::images());
        $view = self::view();

        $first = Layout::render($popup('left'), $view);
        $copy = Layout::render($popup('right'), $view);

        self::assertStringContainsString('class="l-section l-n-s1"', $first['html']);
        self::assertStringContainsString('.l-n-s1{text-align:left}', $first['css']);
        self::assertStringContainsString('class="l-section l-n-s1-2"', $copy['html']);
        self::assertStringContainsString('.l-n-s1-2{text-align:right}', $copy['css']);
        self::assertStringNotContainsString('.l-n-s1{', $copy['css'], 'The copy does not undo the first one\'s phone style.');
        self::assertStringContainsString('.l-n-s1{', Layout::render($popup('left'), self::view())['css'], 'Another page starts again.');
    }

    public function testAColumnsOverlayLiesOverItsBackgroundAndUnderItsBlocks(): void
    {
        $document = Layout::clean(['v' => 1, 'sections' => [
            self::section('s1', [self::column('c1', [], ['desktop' => [
                'background-color' => '#000', 'overlay.background-color' => '#54595F', 'overlay.opacity' => '0.63',
            ]])]),
        ]], null, true, true, self::images());
        $css = Layout::render($document, new View([LUMOS_ROOT . '/views'], new Translator('en', []), ''))['css'];

        self::assertStringContainsString(
            '.l-n-c1>.l-wrap{background-color:#000}.l-n-c1>.l-wrap::before{background-color:#54595F;opacity:0.63}',
            $css,
        );
    }

    public function testABackgroundVideoPlaysOnlyWhereTheSiteAllowsYouTube(): void
    {
        $video = static fn (string $id, mixed $video): array => ['video' => $video] + self::section($id, [self::column($id . 'c', [])]);
        $document = Layout::clean(['v' => 1, 'sections' => [
            $video('s1', ['youtube' => 'Pbzn79TSRO0', 'start' => 20]),
            $video('s2', ['youtube' => 'UBLicRS6uoY', 'start' => 'x']),
            $video('s3', ['youtube' => 'x"><script>', 'start' => 0]),
        ]], null, true, true, self::images());
        self::assertSame(
            [['youtube' => 'Pbzn79TSRO0', 'start' => 20], ['youtube' => 'UBLicRS6uoY', 'start' => 0], null],
            array_map(static fn (array $section): mixed => $section['video'] ?? null, $document['sections']),
        );

        $view = self::view();
        self::assertStringNotContainsString('youtube', Layout::render($document, $view)['html'], 'The background shows instead.');
        $view->share('youtube', true);
        $html = Layout::render($document, $view)['html'];
        self::assertStringContainsString(
            '<section class="l-section l-section--video"><div class="l-section__video" aria-hidden="true"><iframe src="'
            . 'https://www.youtube-nocookie.com/embed/Pbzn79TSRO0?autoplay=1&amp;mute=1&amp;loop=1&amp;playlist=Pbzn79TSRO0'
            . '&amp;controls=0&amp;playsinline=1&amp;disablekb=1&amp;start=20" title="" tabindex="-1" allow="autoplay; encrypted-media">'
            . '</iframe></div><div class="l-container">',
            $html,
        );
        self::assertSame(1, substr_count($html, 'loading="lazy"'), 'Below the first section, it waits.');
    }

    public function testOnlyDesignersChangeABackgroundVideo(): void
    {
        $section = static fn (?array $video): array => ($video === null ? [] : ['video' => $video])
            + self::section('s1', [self::column('c1', [])]);
        $playing = $section(['youtube' => 'Pbzn79TSRO0', 'start' => 0]);
        $stored = Layout::clean(['v' => 1, 'sections' => [$playing]], null, true, true, self::images());

        Layout::clean(['v' => 1, 'sections' => [$playing]], $stored, false, true, self::images());
        foreach ([['youtube' => 'UBLicRS6uoY', 'start' => 0], null] as $video) {
            try {
                Layout::clean(['v' => 1, 'sections' => [$section($video)]], $stored, false, true, self::images());
                self::fail('Accepted a changed video');
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testBackgroundImagesFollowTheSiteFolder(): void
    {
        $document = Layout::clean(['v' => 1, 'sections' => [
            self::section('s1', [self::column('c1', [])], ['desktop' => ['background-image' => 'url(/uploads/2026/12/hero.jpg)']]),
        ]], null, true, true, self::images());
        $in = static fn (string $folder): string => Layout::render(
            $document,
            new View([LUMOS_ROOT . '/views'], new Translator('en', []), $folder),
        )['css'];

        self::assertStringEndsWith('.l-n-s1{background-image:url(/lumos/uploads/2026/12/hero.jpg)}', $in('/lumos'));
        self::assertStringEndsWith('.l-n-s1{background-image:url(/my%20site/uploads/2026/12/hero.jpg)}', $in('/my site'));
        self::assertStringEndsWith('.l-n-s1{background-image:url(/a%29%7Db/uploads/2026/12/hero.jpg)}', $in('/a)}b'), 'Encoded in CSS.');
    }

    public function testDrawsNothingOfContentCleanWouldNotHaveKept(): void
    {
        // As stored by an older version, or without clean(): templates print what they get as it is.
        $blocks = [
            ['id' => 'k1', 'type' => 'counter', 'content' => ['end' => '100']],
            ['id' => 'k2', 'type' => 'counter', 'content' => ['start' => 0, 'end' => 1, 'prefix' => '', 'suffix' => '',
                'duration' => '1"><script>', 'separator' => '', 'title' => '']],
            ['id' => 'i1', 'type' => 'image', 'content' => ['media' => 1, 'src' => '/uploads/a.png',
                'width' => '1" onerror="x', 'height' => 1, 'alt' => '', 'url' => '']],
            ['id' => 'b1', 'type' => 'button', 'content' => ['label' => ['x'], 'url' => '']],
            ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Hi', 'tag' => 'script']],
            ['id' => 'p1', 'type' => 'paragraph', 'style' => ['desktop' => ['color' => '#fff']], 'children' => [
                ['id' => 'k3', 'type' => 'counter', 'content' => ['start' => 0, 'end' => 1, 'prefix' => '', 'suffix' => '', 'duration' => 1,
                    'separator' => '', 'title' => '']],
            ]],
        ];
        $page = Layout::render(self::page($blocks), self::view());

        self::assertSame(
            '<section class="l-section"><div class="l-container"><div class="l-column"><div class="l-wrap">'
            . '<div class="l-w l-heading"><h2 class="l-heading__title">Hi</h2>' . "
" . '</div></div></div></div></section>',
            $page['html'],
        );
        self::assertStringNotContainsString('l-n-p1', $page['css']);
        self::assertStringNotContainsString('l-counter', $page['css']);
        self::assertSame([], $page['scripts']);
    }

    public function testAPageHasAtMost5000Parts(): void
    {
        $spacers = static fn (int $count): array => self::page(array_map(
            static fn (int $n): array => ['id' => 'x' . $n, 'type' => 'spacer'],
            range(1, $count),
        ));

        self::assertCount(4998, Layout::clean($spacers(4998), null, true, true, self::images())['sections'][0]['children'][0]['children']);
        $this->expectException(ValidationException::class);
        Layout::clean($spacers(4999), null, true, true, self::images());
    }

    public function testASyncedSectionShowsTheSectionsOfItsTemplate(): void
    {
        $document = Layout::clean(['v' => 1, 'sections' => [
            ['id' => 'p1', 'type' => 'synced', 'content' => ['entry' => 9, 'extra' => 1], 'style' => ['desktop' => ['padding' => '1px']]],
            ['id' => 'p2', 'type' => 'synced', 'content' => ['entry' => 404]],
        ]], null, true, true, self::images());
        self::assertSame(['v' => 1, 'sections' => [
            ['id' => 'p1', 'type' => 'synced', 'content' => ['entry' => 9]],
            ['id' => 'p2', 'type' => 'synced', 'content' => ['entry' => 404]],
        ]], $document);

        $view = self::view();
        $template = self::page([['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Newsletter', 'tag' => 'h2']]]);
        $template['sections'][0]['style'] = ['desktop' => ['padding' => '8px']];
        // Its own synced sections are left out: one could hold it again.
        $template['sections'][] = ['id' => 'p3', 'type' => 'synced', 'content' => ['entry' => 9]];
        $sections = static fn (int $id): ?array => $id === 9 ? $template : null;
        $view->share('sections', $sections);

        $site = Layout::render($document, $view);
        self::assertSame(1, substr_count($site['html'], 'Newsletter'));
        self::assertStringNotContainsString('l-synced', $site['html']);
        self::assertStringContainsString('.l-n-s1{padding:8px}', $site['css']);

        // A page is drawn once, for the editor or for visitors.
        $view = self::view();
        $view->share('sections', $sections);
        $editor = Layout::render($document, $view, true)['html'];
        $start = '<div class="l-synced" data-l-id="p1"><section class="l-section l-n-s1">';
        self::assertStringStartsWith($start, $editor, 'One part, unmarked inside.');
        self::assertStringEndsWith('<div class="l-synced" data-l-id="p2"></div>', $editor, 'Unpublished: empty.');
    }

    public function testContainersNestAndLayOutWhatTheyHoldAsFlexboxesOrGrids(): void
    {
        $heading = ['id' => 'h1', 'type' => 'heading', 'content' => ['html' => 'Hi', 'tag' => 'h2']];
        $document = ['v' => 1, 'sections' => [
            ['id' => 'x1', 'type' => 'container', 'style' => [
                'desktop' => ['flex-direction' => 'row', 'gap' => '20px 30px', 'overlay.background-color' => '#0008', 'padding' => '0px'],
                'mobile' => ['flex-direction' => 'column'],
            ], 'children' => [
                ['id' => 'x2', 'type' => 'container', 'style' => ['desktop' => ['flex-grow' => '1', 'width' => '40%']], 'children' => [
                    $heading,
                ]],
                ['id' => 'x3', 'type' => 'container', 'style' => [
                    'desktop' => ['grid-template-columns' => 'repeat(3,minmax(0,1fr))'],
                ], 'children' => []],
            ]],
            ['id' => 's1', 'type' => 'section', 'children' => [
                ['id' => 'c1', 'type' => 'column', 'children' => [['id' => 'x4', 'type' => 'container', 'children' => []]]],
            ]],
        ]];
        $clean = Layout::clean($document, null, true, true, self::images());
        self::assertSame($document, $clean, 'Kept as it is.');

        $page = Layout::render($clean, self::view());
        self::assertSame(
            '<div class="l-box l-n-x1"><div class="l-box__in">'
            . '<div class="l-box l-n-x2"><div class="l-box__in">'
            . '<div class="l-w l-heading"><h2 class="l-heading__title">Hi</h2></div>'
            . '</div></div>'
            . '<div class="l-box l-n-x3"><div class="l-box__in"></div></div>'
            . '</div></div>',
            (string) preg_replace('/>\s+</', '><', explode('<section', trim($page['html']))[0]),
        );
        self::assertStringContainsString('.l-n-x1::before{background-color:#0008}', $page['css']);
        self::assertStringContainsString('.l-n-x1>.l-box__in{flex-direction:row;gap:20px 30px}', $page['css'], 'Its own gap.');
        self::assertStringContainsString('.l-n-x1{padding:0px}', $page['css']);
        self::assertStringContainsString('.l-n-x2{flex-grow:1;width:40%}', $page['css']);
        $grid = '.l-n-x3>.l-box__in{grid-template-columns:repeat(3,minmax(0,1fr));display:grid}';
        self::assertStringContainsString($grid, $page['css']);
        self::assertStringContainsString('@media(max-width:767px){.l-n-x1>.l-box__in{flex-direction:column}}', $page['css']);

        $wrong = [
            'A column in a container' => ['id' => 'x9', 'type' => 'container', 'children' => [self::column('c9', [])]],
            'A section in a container' => ['id' => 'x9', 'type' => 'container', 'children' => [
                self::section('s9', [self::column('c9', [])]),
            ]],
            'A container in a section' => self::section('s9', [['id' => 'x8', 'type' => 'container', 'children' => []]]),
        ];
        foreach ($wrong as $case => $node) {
            try {
                Layout::clean(['v' => 1, 'sections' => [$node]], null, true, true, self::images());
                self::fail('Kept: ' . $case);
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
        $deep = ['id' => 'd0', 'type' => 'container', 'children' => []];
        for ($i = 1; $i <= 21; $i++) {
            $deep = ['id' => 'd' . $i, 'type' => 'container', 'children' => [$deep]];
        }
        $this->expectException(ValidationException::class);
        Layout::clean(['v' => 1, 'sections' => [$deep]], null, true, true, self::images());
    }

    public function testAnEmptyPageNeedsNothing(): void
    {
        self::assertSame(['html' => '', 'css' => '', 'scripts' => []], Layout::render(Layout::EMPTY, self::view()));
    }

    /**
     * A save by someone who may not design or write raw HTML.
     *
     * @param list<array<string, mixed>> $blocks
     * @param array<string, mixed>       $stored
     * @return array<string, mixed>
     */
    private static function edit(array $blocks, array $stored): array
    {
        return Layout::clean(self::page($blocks), $stored, false, false, self::images());
    }

    /**
     * One section with one column holding these blocks.
     *
     * @param list<array<string, mixed>> $blocks
     * @return array<string, mixed>
     */
    private static function page(array $blocks): array
    {
        return ['v' => 1, 'sections' => [self::section('s1', [self::column('c1', $blocks)])]];
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @param array<string, mixed>       $style
     * @return array<string, mixed>
     */
    private static function section(string $id, array $columns, array $style = []): array
    {
        return ['id' => $id, 'type' => 'section', 'style' => $style, 'children' => $columns];
    }

    /**
     * @param list<array<string, mixed>> $children
     * @param array<string, mixed>       $style
     * @return array<string, mixed>
     */
    private static function column(string $id, array $children, array $style = []): array
    {
        return ['id' => $id, 'type' => 'column', 'style' => $style, 'children' => $children];
    }

    /** @return \Closure(int): (array{src: string, width: int|null, height: int|null}|null) */
    private static function images(): \Closure
    {
        return static fn (int $id): ?array => $id === 7 ? ['src' => '/uploads/2026/12/team.jpg', 'width' => 800, 'height' => 600] : null;
    }

    private static function view(): View
    {
        return new View([LUMOS_ROOT . '/views'], new Translator('en', []));
    }
}
