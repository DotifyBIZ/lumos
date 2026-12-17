<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Auth\User;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * One search box across the admin: entries of every type, files and people, each only for someone who may see
 * its list (content.view; media.upload or media.manage; users.manage). A result links only where its list would.
 */
final class FindController extends Controller
{
    private const SHOWN = 20;

    public function index(Request $request): Response
    {
        $query = mb_substr(trim($request->queryString('q')), 0, 100);
        $user = $this->user();
        $entries = $files = $people = [];
        if ($query !== '' && $user->can('content.view')) {
            $types = Types::all($this->app->settings());
            $review = $this->reviewing();
            foreach ($this->app->entries()->matching($query, self::SHOWN) as $entry) {
                if ($entry['type'] === 'template') {
                    // The theme's own parts, the not-found page and the post template: only for whom may design them.
                    $href = match ($entry['path']) {
                        Entries::NOT_FOUND => $user->can('content.design') ? '/admin/pages/not-found' : null,
                        Entries::POST_TEMPLATE => $user->can('content.design') ? '/admin/posts/template' : null,
                        default => $user->can('themes.manage') ? '/admin/theme-parts/' . $entry['id'] : null,
                    };
                    if ($href !== null) {
                        $entries[] = $entry + ['kind' => $this->t('Theme parts'), 'href' => $href];
                    }
                    continue;
                }
                $base = match ($entry['type']) {
                    'page' => '/admin/pages',
                    'post' => '/admin/posts',
                    default => isset($types[$entry['type']]) ? '/admin/content/' . $entry['type'] : null,
                };
                $entries[] = $entry + [
                    'kind' => match ($entry['type']) {
                        'page' => $this->t('Page'),
                        'post' => $this->t('Post'),
                        default => $types[$entry['type']]['name'] ?? $entry['type'],
                    },
                    'href' => $base !== null && $this->mayEdit($entry['author_id'], $entry['status'], $review)
                        ? $base . '/' . $entry['id'] : null,
                ];
            }
        }
        if ($query !== '' && ($user->can('media.upload') || $user->can('media.manage'))) {
            $files = $this->app->media()->list($query, 1, self::SHOWN)['items'];
        }
        if ($query !== '' && $user->can('users.manage')) {
            $matches = static fn (User $one): bool => mb_stripos($one->name, $query) !== false || mb_stripos($one->email, $query) !== false;
            $people = array_slice(array_values(array_filter($this->app->users()->all(), $matches)), 0, self::SHOWN);
        }

        return $this->page('admin/find', [
            'query' => $query,
            'entries' => $entries,
            'files' => $files,
            'people' => $people,
            'manageable' => array_map($user->mayManage(...), $people),
        ]);
    }
}
