<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Categories and tags: renamed, merged into another or deleted (Terms). New ones are typed in the post editor.
 */
final class TermsController extends Controller
{
    public function index(): Response
    {
        return $this->form(null, [], []);
    }

    /** @param array<string, string> $params */
    public function edit(Request $request, array $params): Response
    {
        return $this->form($this->term($params), [], []);
    }

    /**
     * Renames the term, or with into set, merges it into that one.
     *
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $term = $this->term($params);
        $into = (int) $request->input('into');
        try {
            if ($into > 0) {
                $target = $this->app->terms()->get($into);
                $this->app->terms()->merge($term['id'], $into);
                $this->audit('term.merged', 'term:' . $into, ['from' => $term['name'], 'into' => $target['name'] ?? '']);

                return $this->redirectWith('/admin/terms', 'success', $this->t('Merged into %s.', $target['name'] ?? ''));
            }
            $this->app->terms()->rename($term['id'], $request->input('name'), trim($request->input('slug')));
        } catch (ValidationException $exception) {
            return $this->form($term, $request->body, $this->translateErrors($exception->errors), 422);
        }
        $this->audit('term.renamed', 'term:' . $term['id'], ['from' => $term['name'], 'name' => $request->input('name')]);

        return $this->redirectWith('/admin/terms/' . $term['id'], 'success', $this->t('Saved.'));
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $term = $this->term($params);
        $this->app->terms()->delete($term['id']);
        $this->audit('term.deleted', 'term:' . $term['id'], ['name' => $term['name']]);

        return $this->redirectWith('/admin/terms', 'success', $this->t('%s is deleted.', $term['name']));
    }

    /**
     * @param array<string, string> $params
     * @return array{id: int, taxonomy: string, locale: string, name: string, slug: string}
     */
    private function term(array $params): array
    {
        return $this->app->terms()->get((int) ($params['id'] ?? 0)) ?? throw HttpException::notFound();
    }

    /**
     * @param array{id: int, taxonomy: string, locale: string, name: string, slug: string}|null $term the one edited
     * @param array<string, mixed>  $old
     * @param array<string, string> $errors already translated
     */
    private function form(?array $term, array $old, array $errors, int $status = 200): Response
    {
        $terms = $this->app->terms()->listing();
        $locales = $this->app->contentLocales();

        return $this->page('admin/terms', [
            'term' => $term,
            'terms' => $terms,
            // What it may merge into: the others of its kind and language.
            'others' => $term === null ? [] : array_values(array_filter(
                $terms,
                static fn (array $one): bool => $one['id'] !== $term['id'] && $one['taxonomy'] === $term['taxonomy']
                    && $one['locale'] === $term['locale'],
            )),
            'values' => [
                'name' => is_string($old['name'] ?? null) ? $old['name'] : ($term['name'] ?? ''),
                'slug' => is_string($old['slug'] ?? null) ? $old['slug'] : ($term['slug'] ?? ''),
            ],
            'errors' => $errors,
            'languages' => count($locales) > 1,
            'home' => static fn (string $locale): string => $locale === $locales[0] ? '' : '/' . $locale,
        ], $status);
    }
}
