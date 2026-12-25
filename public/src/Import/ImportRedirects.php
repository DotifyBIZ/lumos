<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Redirects;
use Dotify\Lumos\Controllers\SiteController;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * The redirects step of an import (Importer).
 *
 * @phpstan-import-type State from Importer
 */
final class ImportRedirects
{
    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
    ) {
    }

    /**
     * The redirects of Redirection, Rank Math and Yoast Premium as the site's own, all permanent. Patterns, and those
     * that answer with an error rather than lead on, stay behind; the report names them. One there already is kept.
     * First, each published entry's old address leads to where it is now, as /news/post/ does to /post.
     *
     * @param State $state
     */
    public function redirects(array &$state): bool
    {
        $list = $this->client->get('redirects', ['page' => $state['page']]);
        $redirects = $this->app->redirects();
        $locales = $this->app->contentLocales();
        $base = rtrim((string) parse_url($state['address'], PHP_URL_PATH), '/');
        // An address on the old site as a path here; one written below its home as well.
        $here = function (string $address) use ($state, $base): string {
            if (str_starts_with($address, $state['address']) || preg_match('~^[a-z][a-z0-9+.-]*:~i', $address) === 1) {
                return $this->run->localUrl($state, $address);
            }
            $path = '/' . ltrim($address, '/');

            return $base !== '' && str_starts_with($path, $base . '/') ? substr($path, strlen($base)) : $path;
        };
        // On every page, so a redirect on a later one leads straight to where an entry is now too.
        $moved = [];
        foreach ($this->run->maps($state['site'], null, ['page', 'post', 'entry']) as $row) {
            $entry = $this->app->entries()->find($row['target']);
            $old = $here((string) ($row['item']['address'] ?? ''));
            if ($entry !== null && $entry->status === 'published' && str_starts_with($old, '/') && !str_contains($old, '?')) {
                $home = $entry->locale === $locales[0] ? '' : '/' . $entry->locale;
                $moved[rtrim($old, '/')] = ['from' => $old, 'to' => $home . $entry->path];
            }
        }
        // The entries' and the archives' own old addresses come in once, with the first page.
        $own = $state['page'] === 1 ? [...array_values($moved), ...$this->archiveRedirects($state)] : [];
        foreach ([...$own, ...Importer::items($list)] as $item) {
            $from = rawurldecode($here((string) ($item['from'] ?? '')));
            $to = trim((string) ($item['to'] ?? ''));
            $to = $to === '' ? '' : $here($to);
            // Straight to the page: Lumos's own addresses end without a slash.
            $to = str_starts_with($to, '/') && !str_contains($to, '?') ? (rtrim($to, '/') ?: '/') : $to;
            // An entry's old address, as one of its redirects leads to it: where it is now, in one step.
            $to = $moved[$to]['to'] ?? $to;
            $named = ['title' => $from . ' → ' . $to];
            if (rtrim($from, '/') === rtrim($to, '/') || rtrim($from, '/') === '') {
                continue;
            }
            if (($item['match'] ?? 'exact') !== 'exact' || $to === '') {
                $this->run->problem($state, 'redirect', $named, 'Only a redirect from one address to another comes in.');
                continue;
            }
            [$locale, $path] = Redirects::split($locales, $from);
            if ($redirects->find($locale, $path) !== null) {
                $this->run->count($state, 'redirect', 'skipped', $named);
                continue;
            }
            try {
                if (!$this->run->dry()) {
                    $redirects->add($locales, $from, $to);
                }
                $this->run->count($state, 'redirect', 'created', $named);
            } catch (ValidationException $exception) {
                $this->run->problem($state, 'redirect', $named, $exception->first());
            }
        }

        return $this->run->next($state, $list);
    }

    /**
     * Each category's and tag's old archive address, and its /page/N/ forms, to the archive here. The address is the
     * term's link when the exporter sends it, else WordPress's own base with the parents above (/category/a/b).
     * ponytail: WordPress's ten posts a page is assumed; a site that shows more has the pages beyond it unredirected.
     *
     * @param State $state
     * @return list<array{from: string, to: string}>
     */
    private function archiveRedirects(array $state): array
    {
        $db = $this->app->db();
        $home = $this->app->contentLocales()[0];
        $made = [];
        foreach (['category', 'tag'] as $kind) {
            $rows = $this->run->maps($state['site'], $kind);
            $byId = [];
            foreach ($rows as $row) {
                $byId[(int) ($row['item']['id'] ?? 0)] = $row['item'];
            }
            foreach ($rows as $row) {
                $term = $db->one('SELECT locale, slug FROM terms WHERE id = ?', [$row['target']]);
                if ($term === null) {
                    continue;
                }
                $old = (string) ($row['item']['link'] ?? '');
                if ($old === '') {
                    $slugs = [];
                    for ($up = $row['item'], $n = 0; $up !== [] && $n < 10; $up = $byId[(int) ($up['parent'] ?? 0)] ?? [], $n++) {
                        array_unshift($slugs, rawurldecode((string) ($up['slug'] ?? '')));
                    }
                    $old = '/' . $kind . '/' . implode('/', $slugs);
                }
                $to = ($term['locale'] === $home ? '' : '/' . $term['locale']) . '/' . $kind . '/' . $term['slug'];
                $posts = (int) $db->value(
                    "SELECT COUNT(*) FROM content_terms ct JOIN content c ON c.id = ct.content_id
                     WHERE ct.term_id = ? AND c.type = 'post' AND c.status = 'published'",
                    [$row['target']],
                );
                $made[] = ['from' => $old, 'to' => $to];
                $pages = max(1, (int) ceil($posts / SiteController::PER_PAGE));
                for ($n = 2; $n <= (int) ceil($posts / 10); $n++) {
                    $at = min($n, $pages);
                    $made[] = ['from' => rtrim($old, '/') . '/page/' . $n, 'to' => $to . ($at > 1 ? '?page=' . $at : '')];
                }
            }
        }

        return $made;
    }
}
