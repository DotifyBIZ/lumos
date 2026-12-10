<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Pages: the list, a new page and the editor. The editor shows the page in a
 * frame beside its settings and sends each change to render() for the
 * preview; saving checks the layout again with the editor's own permissions
 * (Layout::clean). Someone changes a page they wrote with content.edit_own,
 * any page with content.edit_any, and a published page only if they may
 * also publish, as it changes in public at once.
 */
final class PagesController extends Controller
{
    private const TYPE = 'page';

    public function index(): Response
    {
        $user = $this->user();
        $pages = $this->app->entries()->listing(self::TYPE);

        return $this->page('admin/pages/index', [
            'pages' => $pages,
            'editors' => $this->app->entries()->editors($user->id),
            'editable' => array_map(fn (array $page): bool => $this->mayEdit($page['author_id'], $page['status']), $pages),
            'locales' => $this->app->contentLocales(),
            'canCreate' => $user->can('content.create'),
            'canDelete' => $user->can('content.delete'),
        ]);
    }

    public function create(): Response
    {
        return $this->form([], []);
    }

    public function store(Request $request): Response
    {
        $parentId = (int) $request->input('parent_id');
        try {
            $entry = $this->app->entries()->create(self::TYPE, $request->input('locale', $this->app->contentLocales()[0]), [
                'title' => $request->input('title'),
                'parent_id' => $parentId > 0 ? $parentId : null,
            ], $this->user()->id);
        } catch (ValidationException $exception) {
            return $this->form($this->translateErrors($exception->errors), $request->body, 422);
        }
        $this->audit('page.created', 'content:' . $entry->id, ['path' => $entry->path]);

        return $this->app->redirect('/admin/pages/' . $entry->id);
    }

    /** @param array<string, string> $params */
    public function edit(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        $template = $entry->type === 'template';
        if ($template && $this->sample($entry) === null) {
            return $this->redirectWith('/admin/posts', 'warning', $this->t('Publish a post first: the template is shown on it.'));
        }
        $user = $this->user();
        $locales = $this->app->contentLocales();
        $parents = [];
        foreach ($template ? [] : $this->app->entries()->listing(self::TYPE) as $page) {
            // Not the page itself nor anything below it: it cannot move under itself.
            if ($page['locale'] === $entry->locale && !str_starts_with($page['path'] . '/', $entry->path . '/')) {
                $parents[] = ['id' => $page['id'], 'title' => $page['title'], 'depth' => substr_count($page['path'], '/') - 1];
            }
        }

        return $this->page('admin/pages/editor', [
            'entry' => $entry,
            'config' => [
                'id' => $entry->id,
                'title' => $entry->title,
                'slug' => $entry->slug,
                'parentId' => $entry->parentId,
                'status' => $entry->status,
                'updatedAt' => $entry->updatedAt,
                'body' => $entry->body,
                'parents' => $parents,
                'template' => $template,
                'can' => [
                    'design' => $user->can('content.design'),
                    'html' => $user->can('content.html'),
                    'publish' => $user->can('content.publish'),
                ],
                'urls' => [
                    'save' => $this->app->url('/admin/pages/' . $entry->id),
                    'render' => $this->app->url('/admin/pages/' . $entry->id . '/render'),
                    'preview' => $this->previewUrl($entry),
                    'library' => $this->app->url('/admin/media/library'),
                    'revisions' => $this->app->url('/admin/pages/' . $entry->id . '/revisions'),
                    'editing' => $this->app->url('/admin/pages/' . $entry->id . '/editing'),
                ],
            ],
            'language' => count($locales) > 1 ? strtoupper($entry->locale) : '',
        ]);
    }

    /**
     * Saves the editor's JSON: title, slug, parent_id, status, body and the
     * updated_at the editor started from, which must still be the stored one.
     *
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        $input = $request->body;
        $title = $input['title'] ?? null;
        $slug = $input['slug'] ?? null;
        $parentId = $input['parent_id'] ?? null;
        $status = $input['status'] ?? null;
        if (
            !is_string($title) || !is_string($slug) || !is_string($status)
            || !array_key_exists('parent_id', $input) || !(is_int($parentId) || $parentId === null)
        ) {
            return $this->invalid(Layout::unreadable());
        }
        $user = $this->user();
        if ($status === Entries::PUBLISHED && !$user->can('content.publish')) {
            throw HttpException::forbidden('You do not have permission to publish.');
        }
        // Checked on the stored page while it is locked, so a save that came in between is never overwritten.
        $guard = function (Entry $current) use ($input, $slug, $parentId, $user): void {
            // ponytail: the time has whole seconds, so two saves in the same second miss each other;
            // add a version column if that ever matters.
            if (($input['updated_at'] ?? null) !== $current->updatedAt) {
                throw new HttpException(
                    409,
                    'Someone else saved this page after you opened it. Reload the page to see their version; your changes are not saved.',
                );
            }
            if (!$this->mayEdit($current->authorId, $current->status)) {
                throw HttpException::forbidden('You do not have permission to change this page.');
            }
            $moves = $slug !== $current->slug || $parentId !== $current->parentId;
            if ($moves && !$user->can('content.publish') && $this->app->entries()->hasPublishedBelow($current)) {
                throw new ValidationException([
                    'slug' => 'Published pages below this one would move with it. Someone who may publish can move it.',
                ]);
            }
        };
        try {
            $saved = $this->app->entries()->update($entry, [
                'title' => $title,
                'slug' => $slug,
                'parent_id' => $parentId,
                'status' => $status,
                'body' => $this->clean($input['body'] ?? null, $entry),
            ], $guard, $user->id);
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        }
        $action = match (true) {
            $saved->status === $entry->status => 'page.updated',
            $saved->status === Entries::PUBLISHED => 'page.published',
            default => 'page.unpublished',
        };
        $this->audit($action, 'content:' . $saved->id, ['path' => $saved->path]);

        return Response::json([
            'updatedAt' => $saved->updatedAt,
            'slug' => $saved->slug,
            'status' => $saved->status,
            'preview' => $this->previewUrl($saved),
        ]);
    }

    /**
     * The layout as the page will show it, from the editor's unsaved JSON: checked as saving
     * would check it, then drawn with every node marked for the editor.
     *
     * @param array<string, string> $params
     */
    public function render(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        try {
            $document = $this->clean($request->body['body'] ?? null, $entry);
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        }
        // As the site draws it: in the page's language, which a block that lists posts lists them in.
        $this->app->setLocale($entry->locale);
        $view = $this->app->view([$this->app->root . '/themes/' . $this->app->theme()]);
        $view->share('locale', $entry->locale);
        $view->share('home', $entry->locale === $this->app->contentLocales()[0] ? '/' : '/' . $entry->locale);
        if ($entry->type === 'template') {
            $view->share('post', $this->sample($entry));
        }
        $page = Layout::render($document, $view, true);

        return Response::json(['html' => $page['html'], 'css' => $page['css']]);
    }

    /**
     * The page's saved versions, newest first, for the editor's history.
     *
     * @param array<string, string> $params
     */
    public function revisions(Request $request, array $params): Response
    {
        return Response::json(['revisions' => $this->app->entries()->revisions($this->entry($params))]);
    }

    /**
     * One saved version: its title and layout, which the editor loads as an unsaved change.
     *
     * @param array<string, string> $params
     */
    public function revision(Request $request, array $params): Response
    {
        $revision = $this->app->entries()->revision($this->entry($params), (int) ($params['revision'] ?? 0));

        return $revision === null ? throw HttpException::notFound() : Response::json($revision);
    }

    /**
     * The editor checks in here while someone works in it, and says when they leave. The answer
     * names everyone else who has the page open and when it was last saved, as the first save wins.
     *
     * @param array<string, string> $params
     */
    public function editing(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        if (($request->body['leave'] ?? false) === true) {
            $this->app->entries()->leave($entry, $this->user()->id);

            return Response::json(['editors' => []]);
        }

        return Response::json(['editors' => $this->app->entries()->editing($entry, $this->user()->id), 'updatedAt' => $entry->updatedAt]);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        if ($entry->id === $this->app->settings()->int('site.front_page')) {
            $message = $this->t('This is the front page. Choose another front page before you delete it.');

            return $this->redirectWith('/admin/pages', 'danger', $message);
        }
        try {
            if (!$this->app->entries()->delete($entry)) {
                throw HttpException::notFound();
            }
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/pages', 'danger', $this->t($exception->first()));
        }
        $this->audit('page.deleted', 'content:' . $entry->id, ['path' => $entry->path]);

        return $this->redirectWith('/admin/pages', 'success', $this->t('%s is deleted.', $entry->title));
    }

    /**
     * @param array<string, string> $errors already translated
     * @param array<string, mixed>  $old
     */
    private function form(array $errors, array $old, int $status = 200): Response
    {
        return $this->page('admin/pages/new', [
            'errors' => $errors,
            'old' => $old,
            'pages' => $this->app->entries()->listing(self::TYPE),
            'locales' => $this->app->contentLocales(),
        ], $status);
    }

    /** @param array<string, string> $params */
    private function entry(array $params): Entry
    {
        $entry = $this->app->entries()->find((int) ($params['id'] ?? 0));
        // The post template is edited here too.
        if ($entry === null || !in_array($entry->type, [self::TYPE, 'template'], true)) {
            throw HttpException::notFound();
        }
        if (!$this->mayEdit($entry->authorId, $entry->status)) {
            throw HttpException::forbidden('You do not have permission to change this page.');
        }

        return $entry;
    }

    /**
     * @return array{v: int, sections: list<array<string, mixed>>}
     * @throws ValidationException
     */
    private function clean(mixed $body, Entry $entry): array
    {
        $user = $this->user();

        return Layout::clean(
            $body,
            $entry->body,
            $user->can('content.design'),
            $user->can('content.html'),
            fn (int $id): ?array => $this->app->media()->image($id),
        );
    }

    private function invalid(ValidationException $exception): Response
    {
        $errors = $this->translateErrors($exception->errors);

        return Response::jsonError(422, 'invalid', $this->t($exception->first()), ['errors' => $errors]);
    }

    /** Where the frame shows the page: the front page at its language's home, with every part marked. */
    /** The newest live post in the template's language, which the template editor shows. */
    private function sample(Entry $template): ?Entry
    {
        $post = $this->app->entries()->latest('post', $template->locale, 1)[0] ?? null;

        return $post === null ? null : $this->app->entries()->findByPath($template->locale, $post['path']);
    }

    private function previewUrl(Entry $entry): string
    {
        $locales = $this->app->contentLocales();
        $home = $entry->locale === $locales[0] ? '' : '/' . $entry->locale;
        if ($entry->type === 'template') {
            return $this->app->url($home . ($this->sample($entry)->path ?? '/'), ['editor' => '1', 'template' => (string) $entry->id]);
        }
        $frontId = $this->app->settings()->int('site.front_page');
        $front = $frontId > 0 ? $this->app->entries()->find($frontId) : null;
        $isFront = $front !== null && $this->app->entries()->translation($front, $entry->locale)?->id === $entry->id;

        return $this->app->url($isFront ? ($home === '' ? '/' : $home) : $home . $entry->path, ['editor' => '1']);
    }
}
