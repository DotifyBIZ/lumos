<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Html;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlTest extends TestCase
{
    /** @return list<array{string, string}> */
    public static function cases(): array
    {
        return [
            ['', ''],
            ['<b>bold</b> and <i>it</i>, <code>x</code>', '<strong>bold</strong> and <em>it</em>, <code>x</code>'],
            ['line<br>break', 'line<br>break'],
            ['Zażółć <em>gęślą</em>', 'Zażółć <em>gęślą</em>'],
            ['5 < 6 & "q"', '5 &lt; 6 &amp; &quot;q&quot;'],
            ['<p>One</p><p>Two</p>', 'One Two'],
            ['<script>alert(1)</script>Hi<style>p{}</style>', 'Hi'],
            ['<img src=x onerror=alert(1)>text', 'text'],
            ['<b onclick="x()" class="c">b</b>', '<strong>b</strong>'],
            ['<a href="https://example.com" target="_blank" onclick="x()">x</a>', '<a href="https://example.com">x</a>'],
            ['<a href="/about">x</a>', '<a href="/about">x</a>'],
            ['<a href="mailto:hi@example.com">x</a>', '<a href="mailto:hi@example.com">x</a>'],
            ['<a href="/a?b=&quot;c">x</a>', '<a href="/a?b=&quot;c">x</a>'],
            ['<a href="javascript:alert(1)">x</a>', 'x'],
            ['<a href=" JavaScript:alert(1)">x</a>', 'x'],
            ['<a href="java&#9;script:alert(1)">x</a>', 'x'],
            ['<a href="data:text/html,x">x</a>', 'x'],
            ['<svg><a href="/x">s</a></svg>ok', 'ok'],
            ['a</div><b>x</b> rest', 'a<strong>x</strong> rest'],
            ['a</body></html><b>x</b>', 'a<strong>x</strong>'],
            ['<b></b>', ''],
        ];
    }

    #[DataProvider('cases')]
    public function testKeepsOnlyInlineFormattingAndSafeLinks(string $html, string $clean): void
    {
        self::assertSame($clean, Html::clean($html));
    }

    public function testRichTextKeepsImagesOfTheLibraryWithTheirSizeAndAlt(): void
    {
        $kawa = ['src' => '/uploads/2026/12/kawa.jpg', 'width' => 800, 'height' => 600];
        $library = static fn (int $id): ?array => $id === 5 ? $kawa : null;
        $html = '<p>Przed <img data-media="5" src="https://evil.example/x.png" alt="Kawa &quot;na&quot;  stole" onerror="alert(1)"> po</p>'
            . '<img data-media="9" alt="Gone"><img src="/uploads/x.jpg" alt="Not from the library">';

        self::assertSame(
            '<p>Przed <img src="/uploads/2026/12/kawa.jpg" alt="Kawa &quot;na&quot; stole" width="800" height="600" loading="lazy"'
            . ' decoding="async" data-media="5"> po</p>',
            Html::rich($html, $library),
        );
        self::assertSame('<p>Przed  po</p>', Html::rich($html), 'No library to look in: no images.');
        self::assertSame('Przed  po', Html::clean($html), 'Inline formatting only.');
    }

    public function testRichTextKeepsParagraphsListsQuotesAndHeadings(): void
    {
        self::assertSame(
            '<h2>Title</h2><p>One <strong>two</strong><br>three</p><ul><li>a</li><li><a href="/x">b</a></li></ul>'
            . '<blockquote><p>q</p></blockquote>d <ol><li>1</li></ol>',
            Html::rich('<h2 class="x">Title</h2><p style="color:red" onclick="x()">One <b>two</b><br>three</p><ul><li>a</li>'
                . '<li><a href="/x" target="_blank">b</a></li></ul><blockquote cite="x"><p>q</p></blockquote><div>d</div><p> </p>'
                . '<script>alert(1)</script><ol><li>1</li></ol>'),
        );
        self::assertSame('One Two', Html::clean('<p>One</p><p>Two</p>'), 'Inline text still flattens them.');
    }

    public function testRichTextKeepsTablesWithSpansAndEmptyCells(): void
    {
        self::assertSame(
            '<table><thead><tr><th colspan="2">A</th><th rowspan="3">B</th></tr></thead>'
            . '<tbody><tr><td>1</td><td></td><td><strong>x</strong></td></tr></tbody></table>',
            Html::rich("<table class=\"x\" style=\"color:red\" onclick=\"x()\">\n<thead>\n<tr><th colspan=\"2\" class=\"c\">A</th>"
                . "<th rowspan=\"3\" style=\"x\">B</th></tr>\n</thead>"
                . "<tbody><tr><td>1</td><td></td><td><b>x</b></td></tr></tbody></table>"),
        );
    }

    public function testRichTextTableDropsBadAttributesAndScripts(): void
    {
        self::assertSame(
            '<table><tr><td>a</td><td colspan="100">b</td><td>c</td><td>d</td></tr></table>',
            Html::rich('<table><tr><td onclick="x()" colspan="abc">a<script>alert(1)</script></td><td colspan="100">b</td>'
                . '<td colspan="101">c</td><td rowspan="0">d</td></tr></table>'),
        );
    }

    public function testInlineTextFlattensATable(): void
    {
        self::assertSame('AB', trim(Html::clean('<table><tr><td>A</td><td>B</td></tr></table>')));
    }
}
