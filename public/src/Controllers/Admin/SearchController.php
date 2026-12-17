<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Search;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * What visitors search for, the searches that found nothing first, and how the site's search finds things (Search):
 * words that mean the same, and entries pinned first for a query (content.publish: both change what visitors reach).
 */
final class SearchController extends Controller
{
    public function index(Request $request): Response
    {
        // From the report: the query is filled in.
        $query = $request->queryString('query');

        return $this->show([], $query === '' ? [] : ['query' => $query]);
    }

    /** @param array<string, string> $params */
    public function forget(Request $request, array $params): Response
    {
        $this->app->search()->forgetTerm((int) $params['id']);

        return $this->redirectWith('/admin/search', 'success', $this->t('The search is off the list.'));
    }

    public function synonyms(Request $request): Response
    {
        try {
            $groups = Search::synonyms($request->input('synonyms'));
        } catch (ValidationException $exception) {
            return $this->show($this->translateErrors($exception->errors), $request->body, 422);
        }
        $this->app->settings()->set('search.synonyms', $groups);
        $this->audit('search.synonyms', 'search', ['groups' => count($groups)]);

        return $this->redirectWith('/admin/search', 'success', $this->t('The synonyms are saved.'));
    }

    public function pin(Request $request): Response
    {
        try {
            $entry = $this->entryAt($request->input('address'));
            $this->app->search()->pin($request->input('query'), $entry);
        } catch (ValidationException $exception) {
            return $this->show($this->translateErrors($exception->errors), $request->body, 422);
        }
        $this->audit('search.pinned', 'content:' . $entry, ['query' => $request->input('query')]);

        return $this->redirectWith('/admin/search', 'success', $this->t('The result is pinned.'));
    }

    /** @param array<string, string> $params */
    public function unpin(Request $request, array $params): Response
    {
        $this->app->search()->unpin((int) $params['index']);
        $this->audit('search.unpinned', 'search');

        return $this->redirectWith('/admin/search', 'success', $this->t('The result is no longer pinned.'));
    }

    /** The entry at an address of the site, in any of its languages: /about, or /en/about. */
    private function entryAt(string $address): int
    {
        $locales = $this->app->contentLocales();
        $path = '/' . trim((string) parse_url(trim($address), PHP_URL_PATH), '/');
        $locale = $locales[0];
        $segments = explode('/', $path, 3);
        if (in_array($segments[1], array_slice($locales, 1), true)) {
            $locale = $segments[1];
            $path = '/' . ($segments[2] ?? '');
        }
        $entry = $path === '/' ? null : $this->app->entries()->findByPath($locale, $path);
        if ($entry === null) {
            throw new ValidationException(['address' => 'No page or post has this address.']);
        }

        return $entry->id;
    }

    /**
     * @param array<string, string> $errors translated
     * @param array<string, mixed>  $old
     */
    private function show(array $errors, array $old, int $status = 200): Response
    {
        $locales = $this->app->contentLocales();
        $pins = [];
        foreach ($this->app->search()->pinned() as $index => $pin) {
            $entry = $this->app->entries()->find($pin['id']);
            $pins[] = [
                'index' => $index,
                'query' => $pin['query'],
                'title' => $entry?->title,
                'address' => $entry === null ? null : ($entry->locale === $locales[0] ? '' : '/' . $entry->locale) . $entry->path,
            ];
        }
        $groups = (array) $this->app->settings()->get('search.synonyms', []);

        return $this->page('admin/search', [
            'terms' => $this->app->search()->terms(),
            'main' => $locales[0],
            'synonyms' => implode("\n", array_map(static fn (mixed $group): string => implode(', ', (array) $group), $groups)),
            'pins' => $pins,
            'errors' => $errors,
            'old' => $old,
        ], $status);
    }
}
