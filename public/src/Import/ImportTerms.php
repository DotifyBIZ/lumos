<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Utils\Slug;

/**
 * The category and tag steps of an import (Importer): the old site's terms as terms here.
 *
 * @phpstan-import-type State from Importer
 */
final class ImportTerms
{
    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
    ) {
    }

    /** @param State $state */
    public function terms(array &$state): bool
    {
        $taxonomy = $state['step'];
        $list = $this->client->get('terms', ['taxonomy' => $taxonomy === 'tag' ? 'post_tag' : 'category', 'page' => $state['page']]);
        foreach (Importer::items($list) as $item) {
            $locale = $this->run->locale($state, $item['language'] ?? null);
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($item['name'] ?? '')));
            $slug = Slug::make(rawurldecode((string) ($item['slug'] ?? '')), 100) ?: Slug::make($name, 100);
            if ($name === '' || $slug === '') {
                $this->run->problem($state, $taxonomy, $item, 'It has no name.');
                continue;
            }
            $name = mb_substr($name, 0, 100);
            $db = $this->app->db();
            $mapped = $this->run->mapped($state['site'], $taxonomy, (int) ($item['id'] ?? 0));
            if ($mapped !== null && $db->value('SELECT id FROM terms WHERE id = ?', [$mapped]) !== null) {
                if (!$this->run->dry()) {
                    $db->run('UPDATE IGNORE terms SET name = ?, slug = ? WHERE id = ?', [$name, $slug, $mapped]);
                }
                $this->run->count($state, $taxonomy, 'updated', $item);
            } else {
                if (!$this->run->dry()) {
                    $sql = 'INSERT IGNORE INTO terms (taxonomy, locale, slug, name) VALUES (?, ?, ?, ?)';
                    $db->run($sql, [$taxonomy, $locale, $slug, $name]);
                }
                $address = [$taxonomy, $locale, $slug];
                $mapped = (int) $db->value('SELECT id FROM terms WHERE taxonomy = ? AND locale = ? AND slug = ?', $address);
                $this->run->count($state, $taxonomy, 'created', $item);
            }
            $this->run->map($state['site'], $taxonomy, $item, $mapped);
        }

        $more = $this->run->next($state, $list);
        if (!$more && $taxonomy === 'category' && !$this->run->dry()) {
            // Every category is in now, so a parent that came later in the list is found.
            foreach ($this->run->maps($state['site'], 'category') as $row) {
                $parent = $this->run->mapped($state['site'], 'category', (int) ($row['item']['parent'] ?? 0));
                $this->app->db()->run('UPDATE terms SET parent_id = ? WHERE id = ?', [$parent, $row['target']]);
            }
        }

        return $more;
    }
}
