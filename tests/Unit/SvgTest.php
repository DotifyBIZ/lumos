<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Media\Svg;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SvgTest extends TestCase
{
    private const OPEN = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 20 10">';

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'doctype with an entity' => [
                '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . self::OPEN . '&x;</svg>',
            ],
            'billion laughs' => ['<!doctype svg [<!entity a "aaaa"><!entity b "&a;&a;&a;">]>' . self::OPEN . '&b;</svg>'],
            'bare doctype' => ['<!DOCTYPE svg>' . self::OPEN . '</svg>'],
            'stylesheet instruction' => ['<?xml version="1.0"?><?xml-stylesheet href="x.css"?>' . self::OPEN . '</svg>'],
            'instruction inside' => [self::OPEN . '<?foo bar?></svg>'],
            'invalid utf-8' => [self::OPEN . "<title>\xFF</title></svg>"],
            'not xml' => ['<svg><g></svg>'],
            'empty' => [''],
            'wrong root' => ['<html xmlns="http://www.w3.org/1999/xhtml"></html>'],
            'no namespace' => ['<svg><g/></svg>'],
            'style import' => [self::OPEN . '<style>@import "https://evil/x.css";</style></svg>'],
            'style spaced import' => [self::OPEN . '<style>@ import url(#a);</style></svg>'],
            'style external url' => [self::OPEN . '<style>.a{fill:url(https://evil/x)}</style></svg>'],
            'style url split by a comment' => [self::OPEN . '<style>.a{fill:ur/**/l(https://evil/x)}</style></svg>'],
            'style escape' => [self::OPEN . '<style>.a{fill:\75rl(https://evil/x)}</style></svg>'],
            'style expression' => [self::OPEN . '<style>.a{width:expression(alert(1))}</style></svg>'],
            'style behavior' => [self::OPEN . '<style>.a{behavior:url(#x)}</style></svg>'],
            'style binding' => [self::OPEN . '<style>.a{-moz-binding:url(#x)}</style></svg>'],
            'style closing tag' => [self::OPEN . '<style><![CDATA[</style><script>alert(1)</script>]]></style></svg>'],
            'style import between comment marks in strings' => [
                self::OPEN . '<style>@x "/*";@import url(https://evil/i.css);@x "*/";</style></svg>',
            ],
            'style comment too long for the pattern' => [
                self::OPEN . '<style>svg{background:url(https://evil/e)}/*' . str_repeat('a', 1_000_000) . '</style></svg>',
            ],
            'style image set' => [self::OPEN . '<style>.a{background:image-set("https://evil/c" 1x)}</style></svg>'],
            'utf-16 doctype' => [
                (string) mb_convert_encoding(
                    '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE svg [<!ENTITY a "b">]>' . self::OPEN . '&a;</svg>',
                    'UTF-16LE',
                    'UTF-8',
                ),
            ],
            'use of a use' => [
                self::OPEN . '<defs><path id="a" d="M0 0"/><g id="b"><use href="#a"/><use href="#a"/></g></defs><use href="#b"/></svg>',
            ],
            'use of itself' => [self::OPEN . '<g id="a"><use xlink:href="#a"/></g></svg>'],
            'too many copies' => [
                self::OPEN . '<defs><g id="a">' . str_repeat('<rect/>', 200) . '</g></defs>'
                . str_repeat('<use href="#a"/>', 600) . '</svg>',
            ],
        ];
    }

    #[DataProvider('refused')]
    public function testRefused(string $xml): void
    {
        $this->expectException(ValidationException::class);

        Svg::clean($xml);
    }

    /** @return array<string, array{string, list<string>}> payload => strings that must not survive */
    public static function stripped(): array
    {
        return [
            'script' => ['<script>alert(1)</script><rect/>', ['script', 'alert']],
            'prefixed script' => ['<s:script xmlns:s="http://www.w3.org/2000/svg">alert(1)</s:script><rect/>', ['script', 'alert']],
            'script in cdata' => ['<script><![CDATA[alert(1)]]></script>', ['script', 'alert', 'CDATA']],
            'cdata outside style' => ['<text><![CDATA[hello]]></text>', ['CDATA', 'hello']],
            'onload on svg' => ['<rect/>', ['onload']],
            'onload on a child' => ['<rect ONLOAD="alert(1)" onclick="x()"/>', ['onload', 'onclick', 'alert']],
            'anchor' => ['<a xlink:href="javascript:alert(1)"><rect/></a>', ['javascript', '<a']],
            'external use' => ['<use href="https://evil/x.svg#a"/>', ['evil', 'href']],
            'xlink external use' => ['<use xlink:href="//evil/x.svg#a"/>', ['evil', 'href']],
            'javascript use' => ['<use href="javascript:alert(1)"/>', ['javascript']],
            'image' => ['<image href="data:image/png;base64,AAAA" width="1" height="1"/>', ['image', 'data:']],
            'foreign object' => [
                '<foreignObject><iframe xmlns="http://www.w3.org/1999/xhtml" src="x"/></foreignObject>',
                ['foreign', 'iframe'],
            ],
            'animate' => ['<rect><animate attributeName="href" to="javascript:alert(1)"/></rect>', ['animate', 'javascript']],
            'set' => ['<a><set attributeName="onmouseover" to="alert(1)"/></a>', ['set', 'alert']],
            'foreign namespace' => ['<foo:bar xmlns:foo="urn:x" foo:a="1"><rect/></foo:bar>', ['foo', 'urn:x']],
            'editor metadata' => [
                '<sodipodi:namedview xmlns:sodipodi="http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd"/>',
                ['sodipodi'],
            ],
            'comment' => ['<!-- secret --><rect/>', ['secret']],
            'xml base' => ['<rect xml:base="https://evil/"/>', ['evil', 'base']],
            'style attribute with url' => ['<rect style="fill:url(javascript:alert(1))"/>', ['javascript', 'style']],
            'style attribute external url' => ['<rect style="fill:url(https://evil/x)"/>', ['evil']],
            'fill with url' => ['<rect fill="url(https://evil/x)"/>', ['evil']],
            'spaced javascript' => ['<rect fill="java&#10;script:alert(1)"/>', ['script:']],
            'expression' => ['<rect style="width:expression(alert(1))"/>', ['expression']],
            'url between comment marks' => ['<rect style="a:url(/*);background-image:url(https://evil/x);b:url(*/#a)"/>', ['evil']],
            'image set in a style' => ['<rect style="-webkit-mask-image:-webkit-image-set(\'https://evil/c\' 1x)"/>', ['evil']],
            'image set in an attribute' => ['<rect mask="image-set(\'https://evil/c\' 1x)"/>', ['evil']],
            'markup in a title' => ['<desc><title>x</title>y</desc>', ['<title']],
        ];
    }

    /** @param list<string> $gone */
    #[DataProvider('stripped')]
    public function testPayloadsDoNotSurvive(string $body, array $gone): void
    {
        $clean = Svg::clean(self::OPEN . $body . '</svg>');

        foreach ($gone as $needle) {
            self::assertStringNotContainsString($needle, $clean);
        }
        self::assertStringStartsWith("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<svg", $clean);
    }

    public function testAnIllustratorFileKeepsItsClasses(): void
    {
        $clean = Svg::clean(
            '<?xml version="1.0" encoding="UTF-8"?>' . self::OPEN
            . '<defs><style>.cls-1{fill:#211f60}</style></defs><path class="cls-1" d="M0 0h10v10z"/></svg>',
        );

        self::assertStringContainsString('<style>.cls-1{fill:#211f60}</style>', $clean);
        self::assertStringContainsString('<path class="cls-1" d="M0 0h10v10z"/>', $clean);
    }

    public function testLocalReferencesSurvive(): void
    {
        $clean = Svg::clean(
            self::OPEN . '<defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient><path id="a" d="M0 0"/></defs>'
            . '<rect fill="url(#g)" width="5" height="5"/><use href="#a"/><use xlink:href="#a"/></svg>',
        );

        self::assertStringContainsString('fill="url(#g)"', $clean);
        self::assertStringContainsString('<use href="#a"/>', $clean);
        self::assertStringContainsString('<use xlink:href="#a"/>', $clean);
        self::assertStringContainsString('stop-color="#fff"', $clean);
    }

    public function testALargeFileIsRefusedBeforeItIsRead(): void
    {
        try {
            Svg::clean(self::OPEN . str_repeat(' ', 2_000_000) . '</svg>');
            self::fail('A file over 2 MB was read.');
        } catch (ValidationException $e) {
            self::assertSame(['file' => 'An SVG file can be at most 2 MB.'], $e->errors);
        }
    }

    public function testDescriptionsKeepTheirText(): void
    {
        self::assertStringContainsString('<desc>y</desc>', Svg::clean(self::OPEN . '<desc><title>x</title>y</desc></svg>'));
    }

    public function testTheSizeComesFromTheAttributesOrTheViewBox(): void
    {
        $svg = static fn (string $attributes): string => Svg::clean('<svg xmlns="http://www.w3.org/2000/svg" ' . $attributes . '/>');

        self::assertSame([100, 50], Svg::size($svg('width="100" height="50px"')));
        self::assertSame([20, 10], Svg::size($svg('viewBox="0 0 20 10"')));
        self::assertSame([20, 10], Svg::size($svg('width="100%" height="auto" viewBox="0,0,20,10"')));
        self::assertSame([7, 10], Svg::size($svg('width="7" viewBox="0 0 20 10"')));
        self::assertSame([null, null], Svg::size($svg('width="2em"')));
        self::assertSame([null, null], Svg::size($svg('width="5000000000" height="0.2"')));
        self::assertSame([null, null], Svg::size($svg('viewBox="0 0 1e19 1e999"')));
    }

    public function testAPlainIconIsDrawnInlineInTheColourAroundIt(): void
    {
        $lucide = Svg::clean('<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none"'
            . ' stroke="currentColor" stroke-width="2" class="lucide lucide-road">'
            . '<path d="M12 17v4"/><g><circle cx="5" cy="5" r="2"/></g></svg>');

        self::assertSame(
            '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2">'
            . '<path d="M12 17v4"></path><g><circle cx="5" cy="5" r="2"></circle></g></svg>',
            Svg::inline($lucide),
            'Its own size and classes go; the page sizes and styles it.',
        );
        $sized = Svg::clean('<svg xmlns="http://www.w3.org/2000/svg" width="20" height="10"><rect width="20" height="10"/></svg>');
        self::assertStringStartsWith('<svg viewBox="0 0 20 10" ', (string) Svg::inline($sized));
    }

    public function testAnythingMoreThanPlainShapesIsShownAsAnImage(): void
    {
        $cases = [
            '<style>path{fill:red}</style><path d="M0 0h1"/>',
            '<path d="M0 0h1" style="fill:red"/>',
            '<defs><linearGradient id="g"/></defs><path d="M0 0h1" fill="url(#g)"/>',
            '<use href="#a"/>',
            '<text>Hi</text>',
        ];
        foreach ($cases as $inner) {
            $clean = Svg::clean('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">' . $inner . '</svg>');
            self::assertNull(Svg::inline($clean), $inner);
        }
        self::assertNull(Svg::inline(Svg::clean('<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1"/></svg>')), 'No size at all.');
    }
}
