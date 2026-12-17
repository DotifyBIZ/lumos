<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Schema;
use PHPUnit\Framework\TestCase;

/** The schema.org data search engines read of a page. */
final class SchemaTest extends TestCase
{
    private const CONTACT = [
        'company' => 'Kawiarnia Sp. z o.o.', 'address' => "ul. Długa 1\n00-001 Warszawa", 'phone' => '+48 600 100 200',
        'email' => 'biuro@example.com', 'tax_id' => '525-000-00-00', 'facebook' => 'https://facebook.com/kawiarnia',
        'instagram' => '', 'x' => '', 'linkedin' => '', 'youtube' => '', 'tiktok' => '',
    ];

    public function testAPostIsAnArticleOfTheSiteAndItsOwner(): void
    {
        $graph = self::graph(['kind' => 'local-business'], [
            'url' => 'https://example.com/kawa', 'title' => 'Kawa', 'description' => 'O kawie.', 'image' => null, 'post' => true,
            'published' => '2026-12-01 10:00:00', 'modified' => '2026-12-02 11:30:00', 'author' => 'Anna',
            'trail' => [['name' => 'Kawiarnia', 'url' => 'https://example.com/'], ['name' => 'Kawa', 'url' => 'https://example.com/kawa']],
        ]);
        self::assertSame(['WebSite', 'LocalBusiness', 'BlogPosting', 'BreadcrumbList'], array_column($graph, '@type'));
        self::assertSame([
            '@type' => 'LocalBusiness',
            '@id' => 'https://example.com/#owner',
            'name' => 'Kawiarnia Sp. z o.o.',
            'url' => 'https://example.com/',
            'logo' => 'https://example.com/uploads/logo.png',
            'email' => 'biuro@example.com',
            'telephone' => '+48 600 100 200',
            'taxID' => '525-000-00-00',
            'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'ul. Długa 1, 00-001 Warszawa'],
            'sameAs' => ['https://facebook.com/kawiarnia'],
        ], $graph[1]);
        self::assertSame('2026-12-01T10:00:00+00:00', $graph[2]['datePublished']);
        self::assertSame(['@type' => 'Person', 'name' => 'Anna'], $graph[2]['author']);
        self::assertSame(['@id' => 'https://example.com/#owner'], $graph[2]['publisher']);
        self::assertArrayNotHasKey('image', $graph[2], 'None, so not written.');
        self::assertSame(2, $graph[3]['itemListElement'][1]['position']);
        self::assertSame('https://example.com/kawa', $graph[3]['itemListElement'][1]['item']);
    }

    public function testAPersonHasNoCompanyAndASiteCanSayNothing(): void
    {
        $graph = self::graph(['kind' => 'person'], null);
        self::assertSame(['WebSite', 'Person'], array_column($graph, '@type'));
        self::assertSame('Kawiarnia', $graph[1]['name'], 'The site\'s name, not the company\'s.');
        self::assertArrayNotHasKey('taxID', $graph[1]);
        self::assertSame('https://example.com/uploads/logo.png', $graph[1]['image']);
        self::assertSame('', Schema::script(self::site(['kind' => 'none']), null));
    }

    public function testItCannotCloseItsScript(): void
    {
        $script = Schema::script(self::site(['name' => '</script><script>alert(1)</script>']), null);
        self::assertSame(1, substr_count($script, '</script>'));
        self::assertStringContainsString('</script>', $script);
    }

    /**
     * @param array<string, mixed>      $site
     * @param array<string, mixed>|null $page
     * @return list<array<string, mixed>>
     */
    private static function graph(array $site, ?array $page): array
    {
        $script = Schema::script(self::site($site), $page); // @phpstan-ignore argument.type
        self::assertSame(1, preg_match('#^<script type="application/ld\+json">(.+)</script>$#s', $script, $json));
        $data = json_decode($json[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('https://schema.org', $data['@context']);

        return $data['@graph'];
    }

    /**
     * @param array<string, mixed> $site
     * @return array{url: string, name: string, locale: string, kind: string, logo: string|null, contact: array<string, string>}
     */
    private static function site(array $site): array
    {
        return $site + [
            'url' => 'https://example.com', 'name' => 'Kawiarnia', 'locale' => 'pl', 'kind' => 'organization',
            'logo' => 'https://example.com/uploads/logo.png', 'contact' => self::CONTACT,
        ];
    }
}
