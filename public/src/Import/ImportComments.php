<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Comments;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * The comments step of an import (Importer).
 *
 * @phpstan-import-type State from Importer
 */
final class ImportComments
{
    /** Said when the exporter has no comments route: it is older than the one that reads them. */
    private const NO_COMMENTS = 'The comments of the site were not read. Update Lumos Exporter on the site.';

    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
    ) {
    }

    /**
     * The approved comments of posts that came in, in the order they were written. Lumos shows its comments in one
     * list, so a reply comes in after the comment it answers, not under it. Their status here is approved, whatever
     * the site sent. An exporter without the route is noted, and the import goes on without comments.
     *
     * @param State $state
     */
    public function comments(array &$state): bool
    {
        try {
            $list = $this->client->get('comments', ['page' => $state['page']]);
        } catch (ValidationException $exception) {
            if (!isset($exception->errors['route'])) {
                throw $exception;
            }
            $this->run->note($state, 'comment', [], self::NO_COMMENTS);

            return false;
        }
        $comments = $this->app->comments();
        foreach (Importer::items($list) as $item) {
            $post = $this->run->mapped($state['site'], 'post', (int) ($item['post'] ?? 0));
            if ($post === null) {
                $this->run->count($state, 'comment', 'skipped');
                continue;
            }
            $name = (string) ($item['author'] ?? '');
            $named = $item + ['title' => $name];
            $current = $this->run->mapped($state['site'], 'comment', (int) ($item['id'] ?? 0));
            $current = $current !== null && $this->app->db()->value('SELECT id FROM comments WHERE id = ?', [$current]) !== null
                ? $current
                : null;
            try {
                $text = (string) ($item['content'] ?? '');
                if ($this->run->dry()) {
                    Comments::clean($name, $text);
                    $id = 0;
                } else {
                    $id = $comments->import($current, $post, $name, $text, (string) ($item['date'] ?? ''));
                }
                $this->run->map($state['site'], 'comment', $item, $id);
                $this->run->count($state, 'comment', $current === null ? 'created' : 'updated', $named);
            } catch (ValidationException $exception) {
                $this->run->problem($state, 'comment', $named, $exception->first());
            }
        }

        return $this->run->next($state, $list);
    }
}
