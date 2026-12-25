<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Forms;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * The form submissions step of an import (Importer): what visitors sent through Elementor Pro's forms, but the
 * trashed ones, into the form inbox with their own dates. One whose page and element came in is kept under that
 * form; any other under the form's name. Nothing is emailed, and a second import updates what the first brought.
 *
 * @phpstan-import-type State from Importer
 */
final class ImportSubmissions
{
    /** Said when the exporter has no submissions route: it is older than the one that reads them. */
    public const NO_SUBMISSIONS = 'The form submissions of the site were not read. Update Lumos Exporter on the site.';

    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
    ) {
    }

    /** @param State $state */
    public function submissions(array &$state): bool
    {
        try {
            $list = $this->client->get('submissions', ['page' => $state['page']]);
        } catch (ValidationException $exception) {
            if (!isset($exception->errors['route'])) {
                throw $exception;
            }
            $this->run->note($state, 'submission', [], self::NO_SUBMISSIONS);

            return false;
        }
        foreach (Importer::items($list) as $item) {
            $id = (int) ($item['id'] ?? 0);
            if ($id <= 0 || ($item['status'] ?? '') === 'trash') {
                continue;
            }
            $this->one($state, $item + ['title' => (string) ($item['form'] ?? '')], $id);
        }

        return $this->run->next($state, $list);
    }

    /**
     * @param State                $state
     * @param array<string, mixed> $item
     */
    private function one(array &$state, array $item, int $id): void
    {
        $entry = $this->entry($state, (int) ($item['post'] ?? 0));
        $block = strtolower((string) ($item['element'] ?? ''));
        $form = $entry === null ? null : Forms::in($entry->body, $block);
        $fields = [];
        foreach ($form['fields'] ?? [] as $field) {
            $fields[$field['id']] = $field['label'] !== '' ? $field['label'] : $field['id'];
        }
        $answers = [];
        foreach (is_array($item['values'] ?? null) ? $item['values'] : [] as $key => $value) {
            $answers[] = ['label' => $fields[strtolower((string) $key)] ?? (string) $key, 'value' => is_string($value) ? $value : ''];
        }
        $name = $form['name'] ?? (string) ($item['form'] ?? '');
        $page = $form === null ? $this->run->localUrl($state, (string) ($item['page'] ?? '')) : $entry->title;
        $site = $state['site'];
        $current = $this->run->mapped($site, 'submission', $id);
        $current = $current !== null && $this->app->db()->value('SELECT id FROM form_submissions WHERE id = ?', [$current]) !== null
            ? $current
            : null;
        $stored = 0;
        if (!$this->run->dry()) {
            $stored = $this->app->forms()->import(
                $current,
                $form === null ? null : $entry->id,
                $form === null ? '' : $block,
                $name,
                $page,
                $answers,
                (string) ($item['date'] ?? ''),
            );
        }
        $this->run->map($site, 'submission', ['id' => $id], $stored);
        $this->run->count($state, 'submission', $current === null ? 'created' : 'updated', $item);
    }

    /**
     * The entry that came in for a post of the old site, a theme part too.
     *
     * @param State $state
     */
    private function entry(array $state, int $post): ?Entry
    {
        foreach ([...($state['types'] ?? []), 'part'] as $kind) {
            $target = $this->run->mapped($state['site'], $kind, $post);
            $entry = $target === null ? null : $this->app->entries()->find($target);
            if ($entry !== null) {
                return $entry;
            }
        }

        return null;
    }
}
