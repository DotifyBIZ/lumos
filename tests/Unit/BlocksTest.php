<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Blocks;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Translator;
use Dotify\Lumos\View;
use PHPUnit\Framework\TestCase;

final class BlocksTest extends TestCase
{
    public function testKeepsOnlyKnownShapesAndDropsEmptyBlocks(): void
    {
        $blocks = Blocks::clean([
            ['type' => 'heading', 'level' => 7, 'text' => "  Our\n team ", 'extra' => 'x'],
            ['type' => 'paragraph', 'html' => '<b onclick="x()">Hi</b><script>alert(1)</script>'],
            ['type' => 'paragraph', 'html' => '<p> </p>'],
            ['type' => 'list', 'ordered' => 'yes', 'items' => ['<i>one</i>', '', 'two', ['nested']]],
            ['type' => 'quote', 'html' => 'Light', 'cite' => 'Ania'],
            ['type' => 'button', 'label' => '', 'url' => ''],
        ], null);

        self::assertSame([
            ['type' => 'heading', 'level' => 2, 'text' => 'Our team'],
            ['type' => 'paragraph', 'html' => '<strong>Hi</strong>'],
            ['type' => 'list', 'ordered' => false, 'items' => ['<em>one</em>', 'two']],
            ['type' => 'quote', 'html' => 'Light', 'cite' => 'Ania'],
        ], $blocks);
    }

    public function testRefusesWhatItCannotRead(): void
    {
        $badText = [['type' => 'html', 'html' => "<p>\xff</p>"]];
        foreach (['not a list', ['a' => ['type' => 'paragraph']], [['type' => 'script']], [['html' => 'x']], ['x'], $badText] as $input) {
            try {
                Blocks::clean($input, null);
                self::fail('Accepted ' . json_encode($input));
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('blocks', $exception->errors);
            }
        }
    }

    public function testAButtonNeedsALabelAndASafeLink(): void
    {
        self::assertSame(
            [['type' => 'button', 'label' => 'Contact', 'url' => '/contact']],
            Blocks::clean([['type' => 'button', 'label' => 'Contact', 'url' => ' /contact ']], null),
        );
        foreach ([['Contact', 'javascript:alert(1)'], ['', '/contact'], ['Contact', '']] as [$label, $url]) {
            try {
                Blocks::clean([['type' => 'button', 'label' => $label, 'url' => $url]], null);
                self::fail("Accepted $label $url");
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testOnlyTrustedAuthorsWriteRawHtml(): void
    {
        $html = [['type' => 'html', 'html' => '<iframe src="/map"></iframe>']];
        self::assertSame($html, Blocks::clean($html, null));
        // Without content.html, a block already on the page may stay or move, unchanged.
        self::assertSame($html, Blocks::clean($html, ['<iframe src="/map"></iframe>']));

        $this->expectException(ValidationException::class);
        Blocks::clean([['type' => 'html', 'html' => '<script>steal()</script>']], ['<iframe src="/map"></iframe>']);
    }

    public function testFindsTheRawHtmlOnAPage(): void
    {
        self::assertSame(['<hr>'], Blocks::htmlOf([['type' => 'paragraph', 'html' => 'x'], ['type' => 'html', 'html' => '<hr>']]));
    }

    public function testDrawsBlocksWithTheirTemplates(): void
    {
        $view = new View([LUMOS_ROOT . '/views'], new Translator('en', []));
        $html = Blocks::render([
            ['type' => 'heading', 'level' => 3, 'text' => 'Tom & Jerry <3'],
            ['type' => 'list', 'ordered' => true, 'items' => ['<em>one</em>']],
            ['type' => 'button', 'label' => 'Go', 'url' => '/a?b=1&c=2'],
            ['type' => 'unknown', 'html' => '<script>x</script>'],
        ], $view);

        self::assertStringContainsString('<h3>Tom &amp; Jerry &lt;3</h3>', $html);
        self::assertStringContainsString('<li><em>one</em></li>', $html);
        self::assertStringContainsString('<ol>', $html);
        self::assertStringContainsString('href="/a?b=1&amp;c=2"', $html);
        self::assertStringNotContainsString('<script>', $html);
    }
}
