<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Compare;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Fields;
use Dotify\Lumos\Content\Keyword;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\Merge;
use Dotify\Lumos\Content\ThemeParts;
use Dotify\Lumos\Content\Types;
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
        $review = $this->reviewing();

        return $this->page('admin/pages/index', [
            'pages' => $pages,
            'editors' => $this->app->entries()->editors($user->id),
            'editable' => array_map(fn (array $page): bool => $this->mayEdit($page['author_id'], $page['status'], $review), $pages),
            'locales' => $this->app->contentLocales(),
            'canCreate' => $user->can('content.create'),
            'canDelete' => $user->can('content.delete'),
            'canPublish' => $user->can('content.publish'),
            'canDesign' => $user->can('content.design'),
        ]);
    }

    public function create(): Response
    {
        return $this->form([], []);
    }

    /**
     * The page-not-found template of the site's first language, made the first time, as the theme's own page: a
     * missing address shows it once it is published. It opens in the editor.
     */
    public function notFound(): Response
    {
        $locale = $this->app->contentLocales()[0];
        $entry = $this->app->entries()->findByPath($locale, Entries::NOT_FOUND);
        if ($entry === null) {
            $blocks = [
                ['id' => 'title', 'type' => 'heading', 'content' => ['html' => $this->t('Page not found'), 'tag' => 'h1']],
                ['id' => 'text', 'type' => 'text', 'content' => [
                    'html' => '<p>' . $this->t('This page does not exist or has moved.') . '</p>',
                ]],
                ['id' => 'home', 'type' => 'button', 'content' => ['label' => $this->t('Go to the home page'), 'url' => '/']],
            ];
            $body = ['v' => 1, 'sections' => [['id' => 'missing', 'type' => 'section', 'children' => [
                ['id' => 'column', 'type' => 'column', 'children' => $blocks],
            ]]]];
            $entry = $this->app->entries()->create('template', $locale, [
                'title' => $this->t('Page not found'),
                'slug' => ltrim(Entries::NOT_FOUND, '/'),
                'show_title' => false,
                'body' => Layout::clean($body, null, false, false, static fn (int $id): ?array => null),
            ], $this->user()->id);
        }

        return $this->app->redirect('/admin/pages/' . $entry->id);
    }

    /**
     * A section from the editor saved as a synced section (ThemeParts), published if its author may publish. The
     * editor places it where the section was; the answer names it.
     */
    public function section(Request $request): Response
    {
        $title = $request->body['title'] ?? null;
        $section = $request->body['section'] ?? null;
        try {
            if (!is_array($section) || !in_array($section['type'] ?? null, ['section', 'container'], true)) {
                throw Layout::unreadable();
            }
            $entry = $this->app->entries()->create('template', $this->app->contentLocales()[0], [
                'title' => is_string($title) ? trim($title) : '',
                'slug' => 'lumos-section-' . bin2hex(random_bytes(4)),
                'frame' => 'full',
                'show_title' => false,
                'status' => $this->user()->can('content.publish') ? Entries::PUBLISHED : Entries::DRAFT,
                'body' => $this->clean(['v' => 1, 'sections' => [$section]], null),
            ], $this->user()->id);
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        }
        $this->app->themeParts()->save($entry->id, 'section', []);
        $this->audit('theme.part_created', 'content:' . $entry->id, ['part' => 'section']);

        return Response::json(['id' => $entry->id, 'title' => $entry->title, 'sections' => $entry->body['sections']]);
    }

    public function store(Request $request): Response
    {
        $parentId = (int) $request->input('parent_id');
        // A page may start as a copy of another page's layout.
        $from = $this->app->entries()->find((int) $request->input('from'));
        $start = $from?->type === self::TYPE ? ['body' => $from->body, 'frame' => $from->frame, 'show_title' => $from->showTitle] : [];
        try {
            $entry = $this->app->entries()->create(self::TYPE, $request->input('locale', $this->app->contentLocales()[0]), [
                'title' => $request->input('title'),
                'parent_id' => $parentId > 0 ? $parentId : null,
            ] + $start, $this->user()->id);
        } catch (ValidationException $exception) {
            return $this->form($this->translateErrors($exception->errors), $request->body, 422);
        }
        $this->audit('page.created', 'content:' . $entry->id, ['path' => $entry->path]);

        return $this->app->redirect('/admin/pages/' . $entry->id);
    }

    /** @param array<string, string> $params */
    public function edit(Request $request, array $params): Response
    {
        $entry = $this->entry($params)->proposed();
        $template = $entry->type === 'template';
        // A header or footer is a template too, but not of posts: it needs no post to be shown on, nor their parts.
        $postTemplate = $template && $this->app->themeParts()->of($entry->id) === null && $entry->path !== Entries::NOT_FOUND;
        if ($postTemplate && $this->sample($entry) === null) {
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
        $copy = $this->app->drafts()->find($entry->id, $user->id);

        return $this->page('admin/pages/editor', [
            'entry' => $entry,
            'config' => [
                'id' => $entry->id,
                'title' => $entry->title,
                'slug' => $entry->slug,
                'parentId' => $entry->parentId,
                'status' => $entry->status,
                'frame' => $entry->frame,
                'showTitle' => $entry->showTitle,
                'membersOnly' => $entry->membersOnly,
                'publishAt' => $this->zoned($entry->publishAt),
                'unpublishAt' => $this->zoned($entry->unpublishAt),
                'seo' => (object) $entry->seo,
                'fields' => (object) $entry->fields,
                'inputs' => $this->inputs($entry),
                'keyword' => (object) Keyword::of($entry),
                'excerpt' => $entry->excerpt,
                'seoImage' => isset($entry->seo['image']) ? $this->app->media()->image($entry->seo['image'])['src'] ?? null : null,
                'updatedAt' => $entry->updatedAt,
                'body' => $entry->body,
                'parents' => $parents,
                'translations' => $template ? [] : $this->translationChoices($entry),
                'template' => $postTemplate,
                'palette' => $this->app->palette()->all(),
                'ready' => ThemeParts::ready($this->app->root . '/themes/' . $this->app->theme(), $entry->locale),
                // The synced sections it may place: not itself. Each with its layout, which detaching copies.
                // ponytail: every layout in the page, a request per detach if sites keep many large ones.
                'sections' => array_values(array_map(
                    fn (array $part): array => [
                        'id' => $part['id'],
                        'title' => $part['title'],
                        'sections' => $this->app->entries()->find($part['id'])?->body['sections'] ?? [],
                    ],
                    array_filter(
                        $this->app->themeParts()->all(),
                        static fn (array $part): bool => $part['part'] === 'section' && $part['id'] !== $entry->id,
                    ),
                )),
                'can' => [
                    'design' => $user->can('content.design'),
                    'html' => $user->can('content.html'),
                    'publish' => $user->can('content.publish'),
                ],
                'review' => [
                    'on' => $this->reviewing(),
                    'at' => $entry->pendingAt,
                    'by' => $this->nameOf($entry->pendingBy),
                ],
                // This person's unsaved changes from before, as draft() kept them, offered back; changed: saved since.
                'copy' => $copy === null ? null : $copy['state'] + [
                    'at' => $copy['saved_at'],
                    'changed' => ($copy['state']['updated_at'] ?? null) !== $entry->updatedAt,
                ],
                'urls' => [
                    'review' => $this->app->url('/admin/pages/' . $entry->id . '/review'),
                    'save' => $this->app->url('/admin/pages/' . $entry->id),
                    'render' => $this->app->url('/admin/pages/' . $entry->id . '/render'),
                    'preview' => $this->previewUrl($entry),
                    'library' => $this->app->url('/admin/media/library'),
                    'revisions' => $this->app->url('/admin/pages/' . $entry->id . '/revisions'),
                    'editing' => $this->app->url('/admin/pages/' . $entry->id . '/editing'),
                    'live' => $this->app->url('/admin/pages/' . $entry->id . '/live'),
                    'draft' => $this->app->url('/admin/pages/' . $entry->id . '/draft'),
                    'translations' => $this->app->url('/admin/pages/' . $entry->id . '/translations'),
                    'sections' => $this->app->url('/admin/pages/sections'),
                    'pages' => $this->app->url('/admin/pages'),
                ],
            ],
            'language' => count($locales) > 1 ? strtoupper($entry->locale) : '',
        ]);
    }

    /**
     * Saves the editor's JSON: title, slug, parent_id, status, body, the
     * updated_at the editor started from and base, the page as it was then.
     * If someone else saved since, the two saves merge (Merge). Where both
     * changed the same thing, nothing is saved: the merge, with theirs in
     * those places, goes back to the editor to look over and save again.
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
        $base = $input['base'] ?? null;
        // An editor from before these settings sends neither: the page keeps its own.
        $frame = $input['frame'] ?? $entry->frame;
        $showTitle = $input['show_title'] ?? $entry->showTitle;
        $membersOnly = $input['members_only'] ?? $entry->membersOnly;
        $publishAt = $input['publish_at'] ?? $this->zoned($entry->publishAt);
        $unpublishAt = $input['unpublish_at'] ?? $this->zoned($entry->unpublishAt);
        $seo = $input['seo'] ?? $entry->seo;
        $defined = $entry->type === self::TYPE ? Types::fieldsOf($this->app->settings(), self::TYPE) : [];
        $sent = $input['fields'] ?? $entry->fields;
        if (
            !is_string($title) || !is_string($slug) || !is_string($status) || !is_string($frame) || !is_bool($showTitle) || !is_array($seo)
            || !is_bool($membersOnly) || !is_string($publishAt) || !is_string($unpublishAt) || !is_array($sent)
            || !array_key_exists('parent_id', $input) || !(is_int($parentId) || $parentId === null)
        ) {
            return $this->invalid(Layout::unreadable());
        }
        $user = $this->user();
        // With reviews on, what they may not publish waits for a reviewer instead ($held).
        $review = $this->reviewing() && !$user->can('content.publish');
        if ($status === Entries::PUBLISHED && !$user->can('content.publish') && !$review) {
            throw HttpException::forbidden('You do not have permission to publish.');
        }
        $held = !$review ? null : static fn (Entry $stored, array $input): bool => $stored->status === Entries::PUBLISHED
            || ($input['status'] ?? $stored->status) === Entries::PUBLISHED;
        $mine = [
            'title' => $title, 'slug' => $slug, 'parent_id' => $parentId, 'status' => $status,
            'frame' => $frame, 'show_title' => $showTitle, 'members_only' => $membersOnly, 'seo' => Entries::seo($seo),
            'publish_at' => $publishAt, 'unpublish_at' => $unpublishAt,
        ];
        if ($defined !== []) {
            // As the form of a post sends them: by input name, the filled ones, checked when saved (Fields::values).
            $mine['fields'] = array_map(
                static fn (mixed $value): string => trim((string) $value),
                array_filter($sent, static fn (mixed $value): bool => is_scalar($value) && trim((string) $value) !== ''),
            );
            ksort($mine['fields']);
        }
        $merged = false;
        $clash = null;
        // Checked and merged on the stored page while it is locked, so a save that came in between is never overwritten.
        $guard = function (Entry $current) use ($input, $mine, $base, $user, $review, &$merged, &$clash): array {
            if (!$this->mayEdit($current->authorId, $current->status, $review)) {
                throw HttpException::forbidden('You do not have permission to change this page.');
            }
            $fields = $mine;
            $body = $input['body'] ?? null;
            $conflicts = ['fields' => [], 'nodes' => []];
            // ponytail: the time has whole seconds, so two saves in the same second miss each other;
            // add a version column if that ever matters.
            $stale = ($input['updated_at'] ?? null) !== $current->updatedAt;
            if ($stale && !(is_array($base) && is_array($base['body'] ?? null))) {
                throw new HttpException(
                    409,
                    'Someone else saved this page after you opened it. Reload the page to see their version; your changes are not saved.',
                );
            }
            if ($stale) {
                $theirs = $this->fields($current);
                $own = ['fields' => 1];
                $byField = Merge::fields(array_intersect_key($base, $theirs), array_diff_key($mine, $own), array_diff_key($theirs, $own));
                // Checked against the page it was edited from; the merge is checked against the stored page below.
                $byNode = Merge::layout($base['body'], $this->clean($body, $base['body']), $current->body);
                $fields = $byField['values'] + ['parent_id' => null];
                // The fields of its type merge each by itself, as the page's other settings do.
                $custom = Merge::fields(
                    is_array($base['fields'] ?? null) ? $base['fields'] : [],
                    $mine['fields'] ?? $theirs['fields'],
                    $theirs['fields'],
                );
                $fields = isset($mine['fields']) ? $fields + ['fields' => $custom['values']] : $fields;
                $byField['conflicts'] = [...$byField['conflicts'], ...($custom['conflicts'] === [] ? [] : ['fields'])];
                $body = $byNode['document'];
                $conflicts = ['fields' => $byField['conflicts'], 'nodes' => $byNode['conflicts']];
                $merged = true;
            }
            if (isset($fields['fields'])) {
                $fields['fields'] = Fields::values(
                    Types::fieldsOf($this->app->settings(), self::TYPE),
                    $fields['fields'],
                    fn (int $id): ?array => $this->app->media()->find($id),
                    fn (int $id): ?string => $this->app->entries()->find($id)?->type,
                );
            }
            $moves = $fields['slug'] !== $current->slug || $fields['parent_id'] !== $current->parentId;
            if ($moves && !$user->can('content.publish') && $this->app->entries()->hasPublishedBelow($current)) {
                throw new ValidationException([
                    'slug' => 'Published pages below this one would move with it. Someone who may publish can move it.',
                ]);
            }
            $body = $this->clean($body, $current->body);
            if ($conflicts['fields'] !== [] || $conflicts['nodes'] !== []) {
                $clash = [
                    'updatedAt' => $current->updatedAt,
                    'saved' => $this->fields($current) + ['body' => $current->body],
                    'page' => $fields,
                    'body' => $body,
                    'conflicts' => $conflicts,
                ];
                throw new HttpException(
                    409,
                    'Not saved: someone else changed the same things. Theirs is kept and marked; undo brings yours back.',
                );
            }

            // Merged as the editor shows them, in the site's time zone; stored as UTC.
            $dates = [
                'publish_at' => $this->utc($fields['publish_at'], 'publish_at'),
                'unpublish_at' => $this->utc($fields['unpublish_at'], 'unpublish_at'),
            ];

            return $dates + $fields + ['body' => $body];
        };
        try {
            $saved = $this->app->entries()->update($entry, $mine, $guard, $user->id, $held);
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        } catch (HttpException $exception) {
            if ($clash === null) {
                throw $exception;
            }

            return Response::jsonError(409, 'conflict', $this->t($exception->getMessage()), ['merge' => $clash]);
        }
        $this->app->drafts()->forget($entry->id, $user->id);

        return $this->saved($saved, $entry, $merged);
    }

    /**
     * A reviewer approves the change waiting for review, which then is saved as its author made it, or rejects it.
     * The JSON names it by its time (at), so a change made after the reviewer looked is never approved unseen.
     *
     * @param array<string, string> $params
     */
    public function review(Request $request, array $params): Response
    {
        if (!$this->user()->can('content.publish')) {
            throw HttpException::forbidden('You do not have permission to publish.');
        }
        $entry = $this->entry($params);
        $at = $request->body['at'] ?? null;
        $approve = $request->body['approve'] ?? null;
        if (!is_string($at) || !is_bool($approve)) {
            return $this->invalid(Layout::unreadable());
        }
        $changed = new HttpException(409, 'The change waiting for review is not the one you saw. Reload the page to see it.');
        if (!$approve) {
            $this->app->entries()->dismiss($entry, $at) || throw $changed;
            $saved = $this->app->entries()->find($entry->id) ?? throw HttpException::notFound();

            return $this->saved($saved, $entry, false, 'page.rejected');
        }
        try {
            $saved = $this->app->entries()->update($entry, [], static function (Entry $current) use ($at, $changed): array {
                // The guard sees the entry as the change would leave it: its own input is what is saved.
                return $current->pendingAt === $at && $current->pending !== null ? $current->pending : throw $changed;
            }, $entry->pendingBy);
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        }
        return $this->saved($saved, $entry, false, 'page.approved');
    }

    /** What the editor learns of a save: the page as stored, or as its change waiting for review leaves it. */
    private function saved(Entry $saved, Entry $was, bool $merged, ?string $action = null): Response
    {
        $shown = $saved->proposed();
        $action ??= match (true) {
            $saved->pendingAt !== null && $saved->pendingAt !== $was->pendingAt => 'page.submitted',
            $saved->status === $was->status => 'page.updated',
            $saved->status === Entries::PUBLISHED => 'page.published',
            default => 'page.unpublished',
        };
        $this->audit($action, 'content:' . $saved->id, ['path' => $saved->path]);

        return Response::json([
            'updatedAt' => $shown->updatedAt,
            'preview' => $this->previewUrl($saved),
            'saved' => $this->fields($shown) + ['body' => $shown->body],
            'inputs' => $this->inputs($shown),
            'keyword' => (object) Keyword::of($shown),
            'merged' => $merged,
            'review' => ['at' => $saved->pendingAt, 'by' => $this->nameOf($saved->pendingBy)],
        ]);
    }

    /**
     * @return array{title: string, slug: string, parent_id: int|null, status: string, frame: string, show_title: bool, members_only: bool,
     *               publish_at: string, unpublish_at: string, fields: array<string, string>,
     *               seo: array{title?: string, description?: string, image?: int, noindex?: bool, keyword?: string}}
     *         what the editor's page settings change
     */
    private function fields(Entry $entry): array
    {
        return [
            'title' => $entry->title, 'slug' => $entry->slug, 'parent_id' => $entry->parentId, 'status' => $entry->status,
            'frame' => $entry->frame, 'show_title' => $entry->showTitle, 'members_only' => $entry->membersOnly, 'seo' => $entry->seo,
            'publish_at' => $this->zoned($entry->publishAt), 'unpublish_at' => $this->zoned($entry->unpublishAt),
            'fields' => $entry->fields,
        ];
    }

    /**
     * The inputs of the fields its type has (Fields), for the editor to draw: by name, with the choices a field has
     * as [value, text] and what a group or a repeater's row is called.
     *
     * @return list<array{name: string, label: string, kind: string, options: list<array{string, string}>, group: string, src: string|null}>
     */
    private function inputs(Entry $entry): array
    {
        $defined = $entry->type === self::TYPE ? Types::fieldsOf($this->app->settings(), self::TYPE) : [];
        $files = $this->fieldFiles($defined, $entry->fields);
        $choices = $this->fieldChoices($defined, $entry->locale);
        $labels = array_column($defined, 'label', 'key');
        $inputs = [];
        foreach (Fields::inputs($defined, $entry->fields) as $input) {
            $entries = $choices[$input['options'][0] ?? ''] ?? [];
            $options = [];
            foreach ($input['kind'] === 'entry' ? $entries : array_combine($input['options'], $input['options']) as $value => $text) {
                $options[] = [(string) $value, $text];
            }
            $group = $input['in'] === '' ? '' : ($labels[$input['in']] ?? '') . ($input['row'] === null ? '' : ' ' . ($input['row'] + 1));
            $inputs[] = [
                'name' => $input['name'], 'label' => $input['label'], 'kind' => $input['kind'], 'options' => $options,
                'group' => $group,
                'src' => $files[$input['name']]['src'] ?? null,
            ];
        }

        return $inputs;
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
            $document = $this->clean($request->body['body'] ?? null, $entry->body);
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        }
        // As the site draws it: in the page's language, which a block that lists posts lists them in.
        $this->app->setLocale($entry->locale);
        $view = $this->app->view([$this->app->root . '/themes/' . $this->app->theme()]);
        $view->share('locale', $entry->locale);
        $view->share('home', $entry->locale === $this->app->contentLocales()[0] ? '/' : '/' . $entry->locale);
        $view->share('youtube', $this->app->settings()->bool('privacy.youtube'));
        $view->share('sections', fn (int $id): ?array => $this->app->themeParts()->section($id));
        if ($entry->type === 'template') {
            $view->share('post', $this->sample($entry));
        }
        $menus = $this->app->menus();
        $places = $menus->all($this->app->root . '/themes/' . $this->app->theme(), $entry->locale);
        $prefix = $entry->locale === $this->app->contentLocales()[0] ? '' : '/' . $entry->locale;
        $view->share('menus', $menus->trees($places, $entry->locale, $prefix, null, '', $view->url(...)));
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
     * What restoring a saved version would change: its title and widgets beside the page's, word by word (Compare).
     *
     * @param array<string, string> $params
     */
    public function compare(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        $revision = $this->app->entries()->revision($entry, (int) ($params['revision'] ?? 0)) ?? throw HttpException::notFound();

        return Response::json([
            'title' => $revision['title'] === $entry->title ? null : Compare::words($revision['title'], $entry->title),
            'changes' => Compare::layouts($revision['body'], $entry->body),
        ]);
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

        return Response::json([
            'editors' => $this->app->entries()->editing($entry, $this->user()->id),
            'updatedAt' => $entry->proposed()->updatedAt,
        ]);
    }

    /**
     * Editing together (Live). JSON {epoch, seq} asks what is new; with base and mine, it also sends this editor's
     * changes, merged into the latest state in the order they arrive. The state comes back only when it is new to
     * this editor; where two people changed the same thing, the one who sent first keeps it.
     *
     * @param array<string, string> $params
     */
    public function live(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        $input = $request->body;
        $epoch = $input['epoch'] ?? null;
        $seq = $input['seq'] ?? null;
        if (!(is_int($epoch) || $epoch === null) || !is_int($seq)) {
            return $this->invalid(Layout::unreadable());
        }
        $stored = $entry->proposed();
        $push = null;
        try {
            if (array_key_exists('mine', $input)) {
                $push = [$this->liveState($input['base'] ?? null, $stored), $this->liveState($input['mine'], $stored)];
            }
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        }
        $merge = function (array $base, array $mine, array $theirs) use ($stored): array {
            $fields = Merge::fields($base['fields'], $mine['fields'], $theirs['fields'])['values'] + ['parent_id' => null];

            $body = Merge::layout($base['body'], $mine['body'], $theirs['body'])['document'];

            return ['fields' => $fields, 'body' => $this->clean($body, $stored->body)];
        };
        $saved = ['fields' => array_diff_key(
            $this->fields($stored),
            // The fields of its type are not edited together: they merge when saved (stateOf in editor.js).
            ['status' => true, 'publish_at' => true, 'unpublish_at' => true, 'fields' => true],
        ), 'body' => $stored->body];
        $live = $this->app->live()->sync($entry->id, $saved, $epoch, $push, $merge, time());

        return Response::json([
            'epoch' => $live['epoch'],
            'seq' => $live['seq'],
            'state' => $push !== null || $live['epoch'] !== $epoch || $live['seq'] !== $seq ? $live['state'] : null,
            'editors' => $this->app->entries()->editing($entry, $this->user()->id),
        ]);
    }

    /**
     * This editor's unsaved changes, kept every half minute as a copy only they see (Drafts): JSON {updated_at, base,
     * page, body}, the page as saving sends it but its status, checked as editing together checks it. With
     * {discard: true}, the copy is removed. The page, its history and the site do not change.
     *
     * @param array<string, string> $params
     */
    public function draft(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        $input = $request->body;
        $userId = $this->user()->id;
        if (($input['discard'] ?? false) === true) {
            $this->app->drafts()->forget($entry->id, $userId);

            return Response::json(['kept' => false]);
        }
        $page = $input['page'] ?? null;
        $base = $input['base'] ?? null;
        if (
            !is_array($page) || !is_string($input['updated_at'] ?? null) || !is_array($base) || !is_array($base['body'] ?? null)
            || !is_string($page['publish_at'] ?? null) || !is_string($page['unpublish_at'] ?? null) || !is_array($page['fields'] ?? null)
        ) {
            return $this->invalid(Layout::unreadable());
        }
        try {
            $state = $this->liveState(['fields' => $page, 'body' => $input['body'] ?? null], $entry->proposed());
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        }
        $copy = [
            'updated_at' => $input['updated_at'],
            'base' => $base,
            'page' => $state['fields'] + [
                'publish_at' => $page['publish_at'],
                'unpublish_at' => $page['unpublish_at'],
                'fields' => array_filter($page['fields'], is_scalar(...)),
            ],
            'body' => $state['body'],
        ];
        // The page and the one it was edited from, each at most as large as saving takes.
        if (strlen((string) json_encode($copy)) > 2 * Entries::MAX_BODY + 100_000) {
            return $this->invalid(new ValidationException(['body' => 'The page is too large to save. Split it into smaller pages.']));
        }
        $this->app->drafts()->keep($entry->id, $userId, $copy);

        return Response::json(['kept' => true]);
    }

    /**
     * Links the page to its version in another language, or unlinks it: JSON {locale, id}, id 0 for none.
     *
     * @param array<string, string> $params
     */
    public function translate(Request $request, array $params): Response
    {
        $entry = $this->entry($params, false);
        $locale = $request->body['locale'] ?? null;
        $id = $request->body['id'] ?? null;
        if (!is_string($locale) || !is_int($id) || $entry->type !== self::TYPE) {
            return Response::jsonError(422, 'invalid', $this->t('Choose an entry of the same kind in that language.'));
        }
        try {
            $this->linkTranslation($entry, $locale, $id);
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        }

        return Response::json(['translations' => $this->translationChoices($entry)]);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $entry = $this->entry($params, false);
        $reason = $this->drop($entry);
        if ($reason !== null) {
            return $this->redirectWith('/admin/pages', 'danger', $reason);
        }

        return $this->redirectWith('/admin/pages', 'success', $this->t('%s is deleted.', $entry->title));
    }

    /** The chosen pages published, unpublished or deleted at once. */
    public function bulk(Request $request): Response
    {
        return $this->changeMany($request, self::TYPE, '/admin/pages', 'page.', fn (Entry $entry): ?string => $this->drop($entry));
    }

    /** Deletes a page unless it is the front page or has pages below it; the reason it stayed, or null. */
    private function drop(Entry $entry): ?string
    {
        if ($entry->id === $this->app->settings()->int('site.front_page')) {
            return $this->t('This is the front page. Choose another front page before you delete it.');
        }
        try {
            if (!$this->app->entries()->delete($entry)) {
                throw HttpException::notFound();
            }
        } catch (ValidationException $exception) {
            return $this->t($exception->first());
        }
        $this->audit('page.deleted', 'content:' . $entry->id, ['path' => $entry->path]);

        return null;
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
    private function entry(array $params, bool $held = true): Entry
    {
        $entry = $this->app->entries()->find((int) ($params['id'] ?? 0));
        // The post template is edited here too.
        if ($entry === null || !in_array($entry->type, [self::TYPE, 'template'], true)) {
            throw HttpException::notFound();
        }
        if (!$this->mayEdit($entry->authorId, $entry->status, $held && $this->reviewing())) {
            throw HttpException::forbidden('You do not have permission to change this page.');
        }

        return $entry;
    }

    /**
     * @param array<mixed>|null $stored the layout it was edited from
     * @return array{v: int, sections: list<array<string, mixed>>}
     * @throws ValidationException
     */
    private function clean(mixed $body, ?array $stored): array
    {
        $user = $this->user();

        return Layout::clean(
            $body,
            $stored,
            $user->can('content.design'),
            $user->can('content.html'),
            fn (int $id): ?array => $this->app->media()->image($id),
        );
    }

    /**
     * A state the editor sent for editing together: the page's fields but its status, and its layout, checked as
     * saving would check them.
     *
     * @return array{fields: array<string, mixed>, body: array<string, mixed>}
     */
    private function liveState(mixed $state, Entry $stored): array
    {
        $fields = is_array($state) ? ($state['fields'] ?? null) : null;
        if (
            !is_array($fields) || !is_string($fields['title'] ?? null) || !is_string($fields['slug'] ?? null)
            || !is_string($fields['frame'] ?? null) || !is_bool($fields['show_title'] ?? null) || !is_bool($fields['members_only'] ?? null)
            || !is_array($fields['seo'] ?? null) || !array_key_exists('parent_id', $fields)
            || !(is_int($fields['parent_id']) || $fields['parent_id'] === null)
        ) {
            throw Layout::unreadable();
        }

        return [
            'fields' => [
                'title' => $fields['title'], 'slug' => $fields['slug'], 'parent_id' => $fields['parent_id'], 'frame' => $fields['frame'],
                'show_title' => $fields['show_title'], 'members_only' => $fields['members_only'], 'seo' => Entries::seo($fields['seo']),
            ],
            'body' => $this->clean($state['body'] ?? null, $stored->body),
        ];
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
            // A header or footer on the home page; the page-not-found template at its own address, which shows nothing
            // else; the post template on the newest post.
            $path = match (true) {
                $this->app->themeParts()->of($entry->id) !== null => $home === '' ? '/' : '',
                $entry->path === Entries::NOT_FOUND => Entries::NOT_FOUND,
                default => $this->sample($entry)->path ?? '/',
            };

            return $this->app->url($home . $path, ['editor' => '1', 'template' => (string) $entry->id]);
        }
        $frontId = $this->app->settings()->int('site.front_page');
        $front = $frontId > 0 ? $this->app->entries()->find($frontId) : null;
        $isFront = $front !== null && $this->app->entries()->translation($front, $entry->locale)?->id === $entry->id;

        return $this->app->url($isFront ? ($home === '' ? '/' : $home) : $home . $entry->path, ['editor' => '1']);
    }
}
