<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Consent;

/**
 * The scripts step of an import (Importer): the code the old site adds to every page, from Insert Headers and
 * Footers (head, body, foot) and from WPCode's snippets. None of it is copied. The report lists each with what it
 * looks like (Google Analytics, a Meta pixel...), and the admin adds it or leaves it out (decide). Lumos loads only
 * the tools its Cookies page has, each after the visitor allows its category, so only those are added, by their
 * ID; the rest can only be left out.
 *
 * @phpstan-import-type State from Importer
 * @phpstan-type Script array{where: string, title: string, tools: list<array{tool: string, id: string}>,
 *                            excerpt: string, done: string|null}
 */
final class ImportScripts
{
    /** What the old site's code is known by, in the order it is looked for; the value is the Cookies setting, if Lumos has one. */
    public const TOOLS = ['ga4' => 'ga4', 'gtm' => 'gtm', 'matomo' => 'matomo', 'pixel' => 'pixel', 'hotjar' => null, 'clarity' => null,
        'linkedin' => null];

    /** The consent category a tool is behind. */
    public const CATEGORY = ['ga4' => 'statistics', 'gtm' => 'statistics', 'matomo' => 'statistics', 'pixel' => 'marketing',
        'hotjar' => 'statistics', 'clarity' => 'statistics', 'linkedin' => 'marketing'];

    private const PATTERNS = [
        'ga4' => '/gtag\/js\?id=(G-[A-Z0-9]{4,15})|gtag\(\s*[\'"]config[\'"]\s*,\s*[\'"](G-[A-Z0-9]{4,15})/',
        'gtm' => '/googletagmanager\.com\/(?:gtm\.js|ns\.html)\?id=(GTM-[A-Z0-9]{4,12})|[\'"](GTM-[A-Z0-9]{4,12})[\'"]/',
        'pixel' => '/fbq\(\s*[\'"]init[\'"]\s*,\s*[\'"]?(\d{5,20})/',
        'hotjar' => '/hjid\s*[:=]\s*(\d{4,12})|static\.hotjar\.com\/c\/hotjar-(\d{4,12})/',
        'clarity' => '/clarity\.ms\/tag\/([a-z0-9]{6,20})|[\'"]clarity[\'"]\s*,\s*[\'"]script[\'"]\s*,\s*[\'"]([a-z0-9]{6,20})/i',
        'linkedin' => '/_linkedin_partner_id\s*=\s*[\'"]?(\d{3,12})/',
    ];

    /** Scripts kept for the report; the rest are not listed. */
    private const MAX = 40;

    public function __construct(
        private readonly Importer $run,
        private readonly Client $client,
    ) {
    }

    /**
     * What known tools some code loads, by their IDs.
     *
     * @return list<array{tool: string, id: string}>
     */
    public static function recognise(string $code): array
    {
        $found = [];
        foreach (self::PATTERNS as $tool => $pattern) {
            if (preg_match($pattern, $code, $match) === 1) {
                $found[] = ['tool' => $tool, 'id' => mb_substr(implode('', array_slice($match, 1)), 0, 40)];
            }
        }
        // Matomo is its address and the site's number there, as "https://stats.example.com/ 3".
        if (
            preg_match('#var\s+u\s*=\s*[\'"](?:https:)?//([a-z0-9.-]+(?::\d+)?(?:/[A-Za-z0-9._~-]+)*)/?[\'"]#i', $code, $url) === 1
            && preg_match('#[\'"]setSiteId[\'"]\s*,\s*[\'"]?([1-9][0-9]{0,8})#', $code, $site) === 1
        ) {
            $found[] = ['tool' => 'matomo', 'id' => 'https://' . $url[1] . '/ ' . $site[1]];
        }

        return $found;
    }

    /**
     * A script for the report; null when there is no code.
     *
     * @return Script|null
     */
    public static function script(string $where, string $title, string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        return [
            'where' => $where,
            'title' => mb_substr($title, 0, 120),
            'tools' => self::recognise($code),
            'excerpt' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $code)), 0, 240),
            'done' => null,
        ];
    }

    /**
     * The head, body and foot code of the manifest's options.
     *
     * @param array<string, mixed> $manifest
     * @return list<Script>
     */
    public static function fromManifest(array $manifest): array
    {
        $options = is_array($manifest['options'] ?? null) ? $manifest['options'] : [];
        $scripts = is_array($options['scripts'] ?? null) ? $options['scripts'] : [];
        $found = [];
        foreach (['head', 'body', 'foot'] as $where) {
            $script = is_string($scripts[$where] ?? null) ? self::script($where, '', $scripts[$where]) : null;
            if ($script !== null) {
                $found[] = $script;
            }
        }

        return $found;
    }

    /** @param State $state */
    public function scripts(array &$state): bool
    {
        if (!in_array('wpcode', $state['types'] ?? [], true)) {
            return false;
        }
        $list = $this->client->get('entries', ['type' => 'wpcode', 'page' => $state['page']]);
        foreach (Importer::items($list) as $item) {
            $script = ($item['status'] ?? '') === 'publish' && count($state['scripts'] ?? []) < self::MAX
                ? self::script('snippet', (string) ($item['title'] ?? ''), (string) ($item['content'] ?? ''))
                : null;
            if ($script !== null) {
                $state['scripts'][] = $script;
            }
        }

        return $this->run->next($state, $list);
    }

    /**
     * Adds a script's tools to the site's Cookies, or leaves the script out. A tool already set to another ID is not
     * replaced: the script stays undecided and the reason is returned.
     *
     * @return string|null why it could not be added
     */
    public static function decide(App $app, int $index, bool $add): ?string
    {
        $state = Importer::state($app);
        $script = $state['scripts'][$index] ?? null;
        if ($state === null || $script === null) {
            return null;
        }
        if ($add) {
            $tools = $app->consent()->tools();
            foreach ($script['tools'] as $found) {
                $key = self::TOOLS[$found['tool']];
                if ($key === null) {
                    continue;
                }
                if ($key === 'matomo') {
                    [$url, $site] = explode(' ', $found['id'], 2) + ['', ''];
                    if ($tools['matomo_url'] !== '' && [$tools['matomo_url'], $tools['matomo_site']] !== [$url, $site]) {
                        return 'A different ID is already set on the Cookies page.';
                    }
                    [$tools['matomo_url'], $tools['matomo_site']] = [$url, $site];
                    continue;
                }
                if ($tools[$key] !== '' && $tools[$key] !== $found['id']) {
                    return 'A different ID is already set on the Cookies page.';
                }
                $tools[$key] = $found['id'];
            }
            [$tools, $errors] = Consent::check($tools, $app->translator());
            if ($errors !== []) {
                return 'A different ID is already set on the Cookies page.';
            }
            $app->consent()->save($tools);
        }
        $state['scripts'][$index]['done'] = $add ? 'added' : 'left';
        $app->settings()->set(Importer::STATE, $state);

        return null;
    }

    /**
     * Whether Lumos has a place for any of a script's tools.
     *
     * @param Script $script
     */
    public static function addable(array $script): bool
    {
        foreach ($script['tools'] as $found) {
            if (self::TOOLS[$found['tool']] !== null) {
                return true;
            }
        }

        return false;
    }
}
