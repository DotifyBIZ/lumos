<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\ThemeParts;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Headers and footers built in the editor (ThemeParts): the list, a new one,
 * and where each shows. A part is a template entry, so its layout is edited in
 * the page editor and published there; this screen sets its conditions.
 */
final class ThemePartsController extends Controller
{
    public function index(): Response
    {
        return $this->form(null, []);
    }

    public function store(Request $request): Response
    {
        $part = $request->input('part');
        $title = trim($request->input('title'));
        if (!in_array($part, ThemeParts::PARTS, true)) {
            throw HttpException::notFound();
        }
        try {
            $entry = $this->app->entries()->create('template', $this->app->contentLocales()[0], [
                'title' => $title,
                // Templates are never shown at their own address; this one only needs to be free.
                'slug' => 'lumos-' . $part . '-' . bin2hex(random_bytes(4)),
                'frame' => 'full',
                'show_title' => false,
                'body' => Layout::EMPTY,
            ], $this->user()->id);
        } catch (ValidationException $exception) {
            return $this->form(null, $this->translateErrors($exception->errors), 422, $request->body);
        }
        // A synced section shows where a layout places it, not by conditions.
        $rules = $part === 'section' ? [] : ['include/general'];
        $this->app->themeParts()->save($entry->id, $part, $rules, $part === 'popup' ? ThemeParts::POPUP : null);
        $this->audit('theme.part_created', 'content:' . $entry->id, ['part' => $part]);

        $message = $this->t('%s is created. It shows once it is published.', $title);

        return $this->redirectWith('/admin/theme-parts/' . $entry->id, 'success', $message);
    }

    /** @param array<string, string> $params */
    public function edit(Request $request, array $params): Response
    {
        return $this->form($this->part($params), []);
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        $entry = $this->part($params);
        $modes = $request->inputArray('mode');
        $targets = $request->inputArray('target');
        $rules = [];
        foreach ($targets as $index => $target) {
            if (is_string($target) && $target !== '') {
                $mode = $modes[$index] ?? 'include';
                $rules[] = (is_string($mode) ? $mode : '') . '/' . $target;
            }
        }
        try {
            $rules = ThemeParts::clean($rules);
        } catch (ValidationException $exception) {
            return $this->form($entry, $this->translateErrors($exception->errors), 422);
        }
        $part = $this->app->themeParts()->of($entry->id) ?? throw HttpException::notFound();
        // A popup's settings come with where it shows.
        $settings = $part['part'] === 'popup' ? ThemeParts::popup($request->body) : null;
        $this->app->themeParts()->save($entry->id, $part['part'], $rules, $settings);
        $this->audit('theme.part_updated', 'content:' . $entry->id, ['conditions' => implode(' ', $rules)]);

        return $this->redirectWith('/admin/theme-parts/' . $entry->id, 'success', $this->t('Where it shows is saved.'));
    }

    /** @param array<string, string> $params */
    public function confirmDelete(Request $request, array $params): Response
    {
        $entry = $this->part($params);
        $uses = $this->entryLinks($this->app->themeParts()->uses($entry->id));

        return $this->page('admin/theme-parts-delete', ['entry' => $entry, 'uses' => $uses]);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $entry = $this->part($params);
        $this->app->entries()->delete($entry);
        $this->audit('theme.part_deleted', 'content:' . $entry->id);

        return $this->redirectWith('/admin/theme-parts', 'success', $this->t('%s is deleted.', $entry->title));
    }

    /** @param array<string, string> $params */
    private function part(array $params): Entry
    {
        $entry = $this->app->entries()->find((int) ($params['id'] ?? 0));
        if ($entry === null || $entry->type !== 'template' || $this->app->themeParts()->of($entry->id) === null) {
            throw HttpException::notFound();
        }

        return $entry;
    }

    /**
     * @param array<string, string> $errors already translated
     * @param array<string, mixed>  $old    what was sent, shown again
     */
    private function form(?Entry $entry, array $errors, int $status = 200, array $old = []): Response
    {
        $part = $entry === null ? null : $this->app->themeParts()->of($entry->id);
        // Where a part can show: the kinds of place, each page, and any post a condition names, as an import may.
        $targets = [
            'general' => $this->t('Entire site'),
            'singular/front_page' => $this->t('Front page'),
            'singular/page' => $this->t('All pages'),
            'singular/post' => $this->t('All posts'),
            'archive' => $this->t('Category and tag pages'),
            'singular/not_found404' => $this->t('Page not found'),
        ];
        foreach ($this->app->entries()->listing('page') as $page) {
            $targets['singular/page/' . $page['id']] = $this->t('Page: %s', $page['title']);
        }
        foreach ($part['conditions'] ?? [] as $rule) {
            if (preg_match('#/singular/post/(\d+)$#', $rule, $match) === 1) {
                $post = $this->app->entries()->find((int) $match[1]);
                $targets['singular/post/' . $match[1]] = $this->t('Post: %s', $post->title ?? '#' . $match[1]);
            }
        }

        return $this->page('admin/theme-parts', [
            'parts' => $this->app->themeParts()->all(),
            'entry' => $entry,
            'part' => $part,
            'targets' => $targets,
            'errors' => $errors,
            'old' => $old,
            'canEdit' => $this->user()->can('content.edit_any'),
            'live' => $entry !== null && $entry->status === Entries::PUBLISHED,
        ], $status);
    }
}
