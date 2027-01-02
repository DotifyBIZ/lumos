<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Media\Media;

/**
 * The links step of an import (Importer): links rewritten, then the front page, the logo and the site's identity.
 *
 * @phpstan-import-type State from Importer
 */
final class ImportLinks
{
    /** The tagline WordPress gives a new site, in English and Polish: not the site's own. */
    private const STOCK_TAGLINES = [
        'Just another WordPress site', 'Just another WordPress weblog', 'Kolejna witryna oparta na WordPressie',
    ];

    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly ?int $userId,
    ) {
    }

    /**
     * Rewrites links in imported entries: addresses on the old site that became entries or media here point
     * here, a page at a time. The last of them also sets the front page and the logo.
     *
     * @param State $state
     */
    public function links(array &$state): bool
    {
        if ($this->run->dry()) {
            $this->identity($state);

            return false;
        }
        $began = $this->run->now();
        $rows = $this->run->maps($state['site'], null, ['page', 'post', 'entry', 'part', 'single', 'missing'], $state['offset'], 50);
        $replace = $this->linkMap($state);
        $entries = $this->app->entries();
        foreach ($rows as $taken => $row) {
            if ($taken > 0 && $this->run->now() - $began >= Importer::STEP_SECONDS) {
                return true; // the offset says where the next step goes on
            }
            $state['offset']++;
            $entry = $entries->find($row['target']);
            if ($entry === null) {
                continue;
            }
            $body = json_encode($entry->body, Importer::JSON);
            $rewritten = self::relink($body, $replace);
            if ($rewritten !== $body) {
                try {
                    $body = Layout::clean(json_decode($rewritten, true), $entry->body, true, true, $this->app->media()->image(...));
                    $entries->update($entry, ['body' => $body], null, $this->userId);
                } catch (ValidationException $exception) {
                    $this->run->problem($state, $entry->type, $row['item'], $exception->first());
                }
            }
        }
        if (count($rows) === 50) {
            return true;
        }
        if ($state['front']['shows'] === 'page' && $state['front']['page'] > 0) {
            $front = $this->run->mapped($state['site'], 'page', $state['front']['page']);
            if ($front !== null) {
                $this->app->settings()->set('site.front_page', $front);
            }
        }
        $logo = $this->run->mapped($state['site'], 'media', $state['logo'] ?? 0);
        if ($logo !== null && $this->app->media()->image($logo) !== null) {
            $this->app->settings()->set('site.logo', $logo);
        }
        $this->identity($state);

        return false;
    }

    /**
     * The site's name, tagline, icon and time zone, which WordPress keeps and Elementor's site identity writes; the
     * tagline WordPress gives every new site stays behind. Comments are turned on when the old site took them. A dry
     * run counts them and writes nothing.
     *
     * @param State $state
     */
    private function identity(array &$state): void
    {
        $identity = $state['identity'] ?? ['name' => '', 'favicon' => 0, 'timezone' => ''];
        $settings = $this->app->settings();
        $name = mb_substr($identity['name'], 0, 190);
        if ($name !== '') {
            if (!$this->run->dry()) {
                $settings->set('site.name', $name);
            }
            $this->run->count($state, 'setting', 'updated');
        }
        // A theme that showed the name beside the logo shows it here too; one that hid its tagline keeps it hidden.
        if (isset($state['theme'])) {
            if (!$this->run->dry()) {
                $settings->set('site.header_name', $state['theme']['name']);
                $settings->set('site.header_search', $state['theme']['search']);
            }
            $this->run->count($state, 'setting', 'updated');
        }
        $tagline = ($state['theme']['tagline'] ?? true) ? mb_substr($identity['tagline'] ?? '', 0, 190) : '';
        if ($tagline !== '' && !in_array($tagline, self::STOCK_TAGLINES, true)) {
            if (!$this->run->dry()) {
                $settings->set('site.tagline', $tagline);
            }
            $this->run->count($state, 'setting', 'updated');
        }
        $icon = $this->run->mapped($state['site'], 'media', $identity['favicon']);
        if ($icon !== null && ($this->run->dry() || $this->app->media()->image($icon) !== null)) {
            if (!$this->run->dry()) {
                $settings->set('site.favicon', $icon);
            }
            $this->run->count($state, 'setting', 'updated');
        }
        // Comments: turned on when the old site took them on new posts, for whoever it took them from. A site whose
        // comments are already on keeps its own choice.
        $discussion = $state['discussion'] ?? null;
        if ($discussion !== null && $discussion['open'] && !$settings->bool('comments.enabled')) {
            if (!$this->run->dry()) {
                $settings->set('comments.enabled', true);
                $settings->set('comments.who', $discussion['registered'] ? 'signed-in' : 'everyone');
            }
            $this->run->count($state, 'setting', 'updated');
        }
        if ($identity['timezone'] !== '') {
            if (in_array($identity['timezone'], \DateTimeZone::listIdentifiers(), true)) {
                if (!$this->run->dry()) {
                    $settings->set('site.timezone', $identity['timezone']);
                }
                $this->run->count($state, 'setting', 'updated');
            } else {
                $reason = 'Lumos keeps a time zone by its name, such as Europe/Warsaw, not as an offset from UTC. Set it under Settings.';
                $this->run->note($state, 'setting', ['title' => $identity['timezone']], $reason);
            }
        }
    }

    /**
     * Old addresses and what they became, as they appear inside JSON: with their slashes as they are.
     *
     * @param State $state
     * @return array<string, string>
     */
    private function linkMap(array $state): array
    {
        $map = [];
        $locales = $this->app->contentLocales();
        foreach ($this->run->maps($state['site'], null, ['page', 'post', 'entry']) as $row) {
            $entry = $this->app->entries()->find($row['target']);
            $old = (string) ($row['item']['address'] ?? '');
            if ($entry !== null && $old !== '') {
                $home = $entry->locale === $locales[0] ? '' : '/' . $entry->locale;
                $map[$old] = $home . $entry->path;
                $map[rtrim($old, '/')] = $home . $entry->path;
                // WordPress's own short links, and the converter's for Elementor's dynamic ones.
                $id = (int) ($row['item']['id'] ?? 0);
                $map[$state['address'] . '?p=' . $id] = $home . $entry->path;
                $map[$state['address'] . '?page_id=' . $id] = $home . $entry->path;
            }
        }
        // Stylemix's calculators placed by their shortcode, whole JSON strings for the same reason.
        foreach ($this->run->maps($state['site'], 'calculator') as $row) {
            $map['"stm-calc-' . (int) ($row['item']['id'] ?? 0) . '"'] = '"' . $row['target'] . '"';
        }
        // The converter's popup links, whole JSON strings so #elementor-popup-24 never cuts into one to 2408.
        foreach ($this->run->maps($state['site'], 'part') as $row) {
            $map['"#elementor-popup-' . (int) ($row['item']['id'] ?? 0) . '"'] = '"#popup-' . $row['target'] . '"';
        }
        foreach ($this->run->maps($state['site'], 'media') as $row) {
            $item = $this->app->media()->find($row['target']);
            $old = (string) ($row['item']['address'] ?? '');
            if ($item !== null && $old !== '') {
                $map[$old] = Media::urlPath($item);
            }
        }
        unset($map['']);

        return $map;
    }

    /**
     * $text with each whole old address in $map replaced by what it became, keeping a query or fragment after it. An
     * address that runs on into a longer one is another address: the front page's https://site/ is not the start of
     * https://site/menu.html, nor ?p=12 of ?p=123.
     *
     * @param array<string, string> $map
     */
    private static function relink(string $text, array $map): string
    {
        return (string) preg_replace_callback(
            '~"(?:#elementor-popup-|stm-calc-)\d+"|https?://[^\s"\'<>()\\\\]+~',
            static function (array $match) use ($map): string {
                $url = $match[0];
                foreach ([strlen($url), strcspn($url, '#'), strcspn($url, '?#')] as $end) {
                    $old = substr($url, 0, $end);
                    if (isset($map[$old])) {
                        return $map[$old] . substr($url, $end);
                    }
                }

                return $url;
            },
            $text,
        );
    }
}
