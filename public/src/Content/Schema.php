<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

/**
 * What search engines read of a page as schema.org data (JSON-LD): the website, who runs it (an organisation, a
 * local business or a person, with the contact details and profiles of the site's settings), and on an entry's page
 * the article a post is and the trail of pages it sits under.
 *
 * @phpstan-type Site array{url: string, name: string, locale: string, kind: string, logo: string|null,
 *                          contact: array<string, string>}
 * @phpstan-type Page array{url: string, title: string, description: string, image: string|null, post: bool,
 *                          published: string|null, modified: string, author: string, trail: list<array{name: string, url: string}>}
 */
final class Schema
{
    /** Setting value => schema.org type. */
    public const KINDS = ['organization' => 'Organization', 'local-business' => 'LocalBusiness', 'person' => 'Person'];

    /**
     * The script for the page's head; empty when the site asks for none.
     *
     * @param Site      $site
     * @param Page|null $page
     */
    public static function script(array $site, ?array $page): string
    {
        $type = self::KINDS[$site['kind']] ?? null;
        if ($type === null) {
            return '';
        }
        $home = $site['url'] . '/';
        $contact = $site['contact'];
        $owner = array_filter([
            '@type' => $type,
            '@id' => $home . '#owner',
            'name' => $type !== 'Person' && $contact['company'] !== '' ? $contact['company'] : $site['name'],
            'url' => $home,
            ($type === 'Person' ? 'image' : 'logo') => $site['logo'],
            'email' => $contact['email'],
            'telephone' => $contact['phone'],
            'taxID' => $type === 'Person' ? '' : $contact['tax_id'],
            'address' => $contact['address'] === '' ? null : [
                '@type' => 'PostalAddress',
                'streetAddress' => trim((string) preg_replace('/\s*\n\s*/', ', ', $contact['address'])),
            ],
            'sameAs' => array_values(array_filter(array_map(
                static fn (string $profile): string => $contact[$profile] ?? '',
                Contact::PROFILES,
            ))),
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
        $graph = [
            ['@type' => 'WebSite', '@id' => $home . '#website', 'url' => $home, 'name' => $site['name'],
                'inLanguage' => $site['locale'], 'publisher' => ['@id' => $home . '#owner']],
            $owner,
        ];
        if ($page !== null && $page['post']) {
            $graph[] = array_filter([
                '@type' => 'BlogPosting',
                '@id' => $page['url'] . '#article',
                'headline' => mb_substr($page['title'], 0, 110),
                'description' => $page['description'],
                'image' => $page['image'],
                'datePublished' => self::date($page['published']),
                'dateModified' => self::date($page['modified']),
                'author' => $page['author'] === '' ? ['@id' => $home . '#owner'] : ['@type' => 'Person', 'name' => $page['author']],
                'publisher' => ['@id' => $home . '#owner'],
                'mainEntityOfPage' => $page['url'],
                'inLanguage' => $site['locale'],
            ], static fn (mixed $value): bool => $value !== null && $value !== '');
        }
        if ($page !== null && count($page['trail']) > 1) {
            $graph[] = ['@type' => 'BreadcrumbList', 'itemListElement' => array_map(
                static fn (int $i, array $step): array => [
                    '@type' => 'ListItem', 'position' => $i + 1, 'name' => $step['name'], 'item' => $step['url'],
                ],
                array_keys($page['trail']),
                $page['trail'],
            )];
        }
        $json = json_encode(
            ['@context' => 'https://schema.org', '@graph' => $graph],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR,
        );

        return '<script type="application/ld+json">' . $json . '</script>';
    }

    /** A stored UTC time as ISO 8601. */
    private static function date(?string $utc): ?string
    {
        return $utc === null ? null : str_replace(' ', 'T', $utc) . '+00:00';
    }
}
