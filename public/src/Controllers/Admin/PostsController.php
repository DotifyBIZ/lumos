<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Fields;
use Dotify\Lumos\Content\Html;
use Dotify\Lumos\Content\Keyword;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\Merge;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Posts: the list, newest first, and the article editor: a title, rich text,
 * a main image, a summary and a date. The text is stored as a layout of one
 * text block, so a post draws like a page and a theme's post template can
 * place it. Saves made at the same time merge field by field, as pages do.
 * The entries of a content type admins add (Types) are written the same way,
 * at /admin/content/<key>, without categories and tags, with its fields (Fields).
 *
 * @phpstan-import-type Type from Types
 * @phpstan-import-type Field from Fields
 */
final class PostsController extends Controller
{
    /** What a change waiting for review keeps of the form: what the post editor sends, but its languages. */
    private const PENDING = [
        'title', 'slug', 'excerpt', 'published_at', 'publish_at', 'unpublish_at', 'body', 'image_id', 'categories', 'category', 'tags',
        'fields', 'status', 'comments', 'members_only', 'seo',
    ];

    /** What the editors of one post share as they type (Live); pictures and the type's own fields merge when saved. */
    private const LIVE = [
        'title', 'slug', 'excerpt', 'published_at', 'tags', 'categories', 'comments', 'members_only', 'seo_title', 'seo_description',
        'seo_keyword', 'seo_noindex', 'body',
    ];

    private string $type = 'post';

    /** Where this type's entries are listed in the admin. */
    private string $base = '/admin/posts';

    /** @var Type|null the added type, for others */
    private ?array $kind = null;

    private const PER_PAGE = 50;

    /** @param array<string, string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $this->kind($params);
        $page = $request->page();
        $posts = $this->app->entries()->newest($this->type, $page, self::PER_PAGE);

        return $this->page('admin/posts/index', [
            'base' => $this->base,
            'kind' => $this->kind,
            'posts' => $posts['items'],
            'editable' => array_map(fn (array $post): bool => $this->mayEdit($post['author_id'], $post['status']), $posts['items']),
            'page' => $page,
            'more' => $posts['more'],
            'languages' => count($this->app->contentLocales()) > 1,
            'canCreate' => $this->user()->can('content.create'),
            'canPublish' => $this->user()->can('content.publish'),
            'canDelete' => $this->user()->can('content.delete'),
            'canDesign' => $this->user()->can('content.design'),
            'canTerms' => $this->user()->can('content.edit_any'),
        ]);
    }

    /** @param array<string, string> $params */
    public function create(Request $request, array $params = []): Response
    {
        $this->kind($params);
        return $this->form(null, [], []);
    }

    /** @param array<string, string> $params */
    public function store(Request $request, array $params = []): Response
    {
        $this->kind($params);
        $user = $this->user();
        try {
            $input = $this->input($request->body, Entries::DRAFT);
            $locale = $request->input('locale', $this->app->contentLocales()[0]);
            $terms = $this->terms($request->body, $locale);
            // With reviews on, a wish to publish by someone who may not waits for a reviewer, as in update().
            $sent = $input['status'] === Entries::PUBLISHED && !$user->can('content.publish');
            $entry = $this->app->entries()->create($this->type, $locale, $sent ? ['status' => Entries::DRAFT] + $input : $input, $user->id);
            if ($sent) {
                $form = $request->body;
                $entry = $this->app->entries()->update($entry, [], null, $user->id, static fn (): array => array_intersect_key(
                    $form,
                    array_flip(self::PENDING),
                ) + ['categories' => [], 'tags' => '']);
            }
        } catch (ValidationException $exception) {
            return $this->form(null, $request->body, $this->translateErrors($exception->errors), 422);
        }
        $this->file($entry, $terms);
        if ($sent) {
            $this->audit($this->action('submitted'), 'content:' . $entry->id, ['path' => $entry->path]);

            return $this->redirectWith($this->base . '/' . $entry->id, 'success', $this->t('Sent for review.'));
        }
        $action = $this->action($entry->status === Entries::PUBLISHED ? 'published' : 'created');
        $this->audit($action, 'content:' . $entry->id, ['path' => $entry->path]);

        $message = $entry->status === Entries::PUBLISHED ? 'The post is published.' : 'The post is saved.';
        $problem = $this->translate($entry, $request->body);

        $tone = $problem === null ? 'success' : 'warning';

        return $this->redirectWith($this->base . '/' . $entry->id, $tone, $this->t($problem ?? $message));
    }

    /**
     * The post template of the site's first language, made the first time: posts are drawn with it once it is
     * published. It opens in the page editor.
     */
    public function template(): Response
    {
        $locale = $this->app->contentLocales()[0];
        $entry = $this->app->entries()->findByPath($locale, Entries::POST_TEMPLATE);
        if ($entry === null) {
            $parts = array_map(
                static fn (string $type): array => ['id' => str_replace('-', '', $type), 'type' => $type, 'content' => []],
                ['post-title', 'post-date', 'post-image', 'post-content', 'post-terms'],
            );
            $body = ['v' => 1, 'sections' => [['id' => 'post', 'type' => 'section', 'children' => [
                ['id' => 'column', 'type' => 'column', 'children' => $parts],
            ]]]];
            $entry = $this->app->entries()->create('template', $locale, [
                'title' => $this->t('Post template'),
                'slug' => ltrim(Entries::POST_TEMPLATE, '/'),
                'body' => Layout::clean($body, null, false, false, static fn (int $id): ?array => null),
            ], $this->user()->id);
        }

        return $this->app->redirect('/admin/pages/' . $entry->id);
    }

    /** @param array<string, string> $params */
    public function edit(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        // This person's unsaved changes from before (draft()): offered back, or with ?restore in the form, unsaved.
        $copy = $this->app->drafts()->find($entry->id, $this->user()->id);
        $form = $copy['state']['form'] ?? null;
        if (!is_array($form) || $this->comparable($form) === $this->values($entry)) {
            $copy = null;
        }
        if ($copy !== null && isset($request->query['restore'])) {
            return $this->form($entry, $copy['state']['form'], [], 200, [], $copy + ['restored' => true]);
        }

        // A change waiting for review is the form as its author sent it.
        return $this->form($entry, $entry->pending ?? [], [], 200, [], $copy);
    }

    /**
     * This editor's unsaved changes, kept every half minute as a copy only they see (Drafts): JSON {form, live}, the
     * form as saving sends it, URL-encoded, and the post it was edited from as editing together shares it (LIVE).
     * A form with discard removes the copy. The post, its history and the site do not change.
     *
     * @param array<string, string> $params
     */
    public function draft(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        $userId = $this->user()->id;
        if (isset($request->body['discard'])) {
            $this->app->drafts()->forget($entry->id, $userId);

            return $this->app->redirect($this->base . '/' . $entry->id);
        }
        $sent = $request->body['form'] ?? null;
        $live = $this->liveState($request->body['live'] ?? null);
        $unreadable = Response::jsonError(422, 'invalid', $this->t('The content could not be read. Reload the page and try again.'));
        if (!is_string($sent) || strlen($sent) > 2 * Entries::MAX_BODY + 100_000 || $live === null) {
            return $unreadable;
        }
        parse_str($sent, $form);
        // What saving reads, the text cleaned as it is stored; nothing ticked is no categories.
        $form = array_intersect_key($form, array_flip([...self::PENDING, 'updated_at', 'base'])) + ['categories' => []];
        try {
            $form['body'] = Layout::onlyText($this->body(self::text($form, 'body'))) ?? '';
        } catch (ValidationException) {
            return $unreadable;
        }
        $this->app->drafts()->keep($entry->id, $userId, ['form' => $form, 'live' => $live]);

        return Response::json(['kept' => true]);
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        $user = $this->user();
        $form = $request->body;
        $terms = [];
        $merged = false;
        $clash = null;
        // With reviews on, a change by someone who may not publish to a live post, or their wish to publish,
        // waits for a reviewer as the form they sent.
        $sent = false;
        $held = !$this->reviewing() || $user->can('content.publish') ? null
            : static function (Entry $stored, array $input) use (&$form, &$sent): array|false {
                if ($stored->status !== Entries::PUBLISHED && ($input['status'] ?? $stored->status) !== Entries::PUBLISHED) {
                    return false;
                }
                $sent = true;

                // Nothing ticked sends no categories: kept as none, not as those filed now.
                return array_intersect_key($form, array_flip(self::PENDING)) + ['categories' => [], 'tags' => ''];
            };
        // Who may edit was checked on $entry; any change since then moves updated_at. Then the form carries base,
        // the post as it was opened, and the two saves merge field by field, as pages do.
        $guard = function (Entry $current) use (&$form, &$terms, &$merged, &$clash): array {
            $stale = self::text($form, 'updated_at') !== $current->updatedAt;
            $base = $stale ? json_decode(self::text($form, 'base'), true) : null;
            // A change waiting for review is a form, not the post: there is nothing to merge with.
            if ($stale && (!is_array($base) || $current->pending !== null)) {
                throw new HttpException(
                    409,
                    'Someone else saved this post after you opened it. Reload the page to see their version; your changes are not saved.',
                );
            }
            if (is_array($base)) {
                $theirs = $this->values($current);
                $mine = $this->comparable($form);
                $merge = Merge::fields(array_intersect_key($this->comparable($base), $theirs), $mine, $theirs);
                $form = $merge['values'] + $form;
                if ($merge['conflicts'] !== []) {
                    $clash = ['entry' => $current, 'mine' => array_intersect_key($mine, array_flip($merge['conflicts']))];
                    throw new HttpException(
                        409,
                        'Not saved: someone else changed the same things. Theirs is kept and marked; your version is shown beside it.',
                    );
                }
                $merged = true;
            }
            $terms = $this->terms($form, $current->locale);

            return $this->input($form, $current->status);
        };
        try {
            $saved = $this->app->entries()->update($entry, [], $guard, $user->id, $held);
        } catch (ValidationException $exception) {
            return $this->form($entry, $form, $this->translateErrors($exception->errors), 422);
        } catch (HttpException $exception) {
            if ($exception->status !== 409) {
                throw $exception;
            }
            if ($clash === null) {
                return $this->form($entry, $form, ['form' => $this->t($exception->getMessage())], 409);
            }
            $both = $this->t('Changed on both sides: theirs is kept');
            $errors = ['form' => $this->t($exception->getMessage())] + array_map(static fn (): string => $both, $clash['mine']);

            return $this->form($clash['entry'], $form, $errors, 409, $this->yours($clash['entry'], $clash['mine']));
        }
        $this->app->drafts()->forget($saved->id, $user->id);
        if ($sent) {
            $this->audit($this->action('submitted'), 'content:' . $saved->id, ['path' => $saved->path]);

            return $this->redirectWith($this->base . '/' . $saved->id, 'success', $this->t('Sent for review.'));
        }
        $this->file($saved, $terms);
        $action = $this->action(match (true) {
            $saved->status === $entry->status => 'updated',
            $saved->status === Entries::PUBLISHED => 'published',
            default => 'unpublished',
        });
        $this->audit($action, 'content:' . $saved->id, ['path' => $saved->path]);
        $message = match (true) {
            $action === $this->action('published') => 'The post is published.',
            $action === $this->action('unpublished') => 'The post is a draft again: visitors no longer see it.',
            $merged => 'Saved, together with changes someone else saved meanwhile.',
            default => 'The post is saved.',
        };
        $problem = $this->translate($saved, $form);

        $tone = $problem === null ? 'success' : 'warning';

        return $this->redirectWith($this->base . '/' . $saved->id, $tone, $this->t($problem ?? $message));
    }

    /**
     * A reviewer approves the change waiting for review, saved as its author sent it, or rejects it. The form's
     * updated_at names the change the reviewer saw: a newer one is never approved unseen.
     *
     * @param array<string, string> $params
     */
    public function review(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        if (!$this->user()->can('content.publish')) {
            throw HttpException::forbidden('You do not have permission to publish.');
        }
        $at = $request->input('updated_at');
        $changed = 'The change waiting for review is not the one you saw. Reload the page to see it.';
        if ($request->input('decision') !== 'approve') {
            if (!$this->app->entries()->dismiss($entry, $at)) {
                return $this->redirectWith($this->base . '/' . $entry->id, 'warning', $this->t($changed));
            }
            $this->audit($this->action('rejected'), 'content:' . $entry->id, ['path' => $entry->path]);

            return $this->redirectWith($this->base . '/' . $entry->id, 'success', $this->t('Rejected: the post is as it was.'));
        }
        $form = $entry->pending ?? [];
        $terms = [];
        $guard = function (Entry $current) use ($at, $changed, &$form, &$terms): array {
            if ($current->pendingAt !== $at || $current->pending === null) {
                throw new HttpException(409, $changed);
            }
            // A change the task runner held is only the status: the rest is as the post is now.
            $form = $current->pending + $this->values($current);
            $terms = $this->terms($form, $current->locale);

            return $this->input($form, $current->status);
        };
        try {
            $saved = $this->app->entries()->update($entry, [], $guard, $entry->pendingBy);
        } catch (ValidationException $exception) {
            return $this->form($entry, $form, $this->translateErrors($exception->errors), 422);
        } catch (HttpException $exception) {
            if ($exception->status !== 409) {
                throw $exception;
            }

            return $this->redirectWith($this->base . '/' . $entry->id, 'warning', $this->t($changed));
        }
        $this->file($saved, $terms);
        $this->audit($this->action('approved'), 'content:' . $saved->id, ['path' => $saved->path]);

        return $this->redirectWith($this->base . '/' . $saved->id, 'success', $this->t('Approved: the change is saved.'));
    }

    /**
     * Links the versions changed in the form's other languages, after the entry is saved; one left as the form
     * showed it stays as it is now, whatever someone else linked meanwhile. What could not be linked, or null.
     *
     * @param array<mixed> $form
     */
    private function translate(Entry $entry, array $form): ?string
    {
        $sent = is_array($form['translations'] ?? null) ? $form['translations'] : [];
        $were = is_array($form['translations_were'] ?? null) ? $form['translations_were'] : [];
        try {
            foreach ($sent as $locale => $id) {
                if (is_string($locale) && is_string($id) && ctype_digit($id === '' ? '0' : $id) && $id !== ($were[$locale] ?? null)) {
                    $this->linkTranslation($entry, $locale, (int) $id);
                }
            }
        } catch (ValidationException) {
            return 'Saved, but a translation could not be linked: choose an entry of the same kind in that language.';
        }

        return null;
    }

    /**
     * The editor checks in while someone works in it, as the page editor does.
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
     * Editing together (Live), as the page editor does: JSON {epoch, seq} and, with changes, base and mine, each the
     * fields in LIVE. The text merges by its paragraphs; changed holds what differs from mine, for the editor to show.
     *
     * @param array<string, string> $params
     */
    public function live(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        $input = $request->body;
        $epoch = $input['epoch'] ?? null;
        $seq = $input['seq'] ?? null;
        $push = array_key_exists('mine', $input) ? [$this->liveState($input['base'] ?? null), $this->liveState($input['mine'])] : null;
        if (!(is_int($epoch) || $epoch === null) || !is_int($seq) || ($push !== null && in_array(null, $push, true))) {
            return Response::jsonError(422, 'invalid', $this->t('The content could not be read. Reload the page and try again.'));
        }
        $merge = static function (array $base, array $mine, array $theirs): array {
            $text = static fn (array $state): array => array_diff_key($state, ['body' => true]);
            $fields = Merge::fields($text($base), $text($mine), $text($theirs))['values'];
            [$body] = Merge::text($base['body'], $mine['body'], $theirs['body']);

            return array_merge(array_fill_keys(self::LIVE, ''), $fields, ['body' => $body]);
        };
        /** @var array{0: array<string, mixed>, 1: array<string, mixed>}|null $push */
        $live = $this->app->live()->sync($entry->id, $this->liveOf($entry->proposed()), $epoch, $push, $merge, time());
        $new = $push !== null || $live['epoch'] !== $epoch || $live['seq'] !== $seq;

        return Response::json([
            'epoch' => $live['epoch'],
            'seq' => $live['seq'],
            'state' => $new ? $live['state'] : null,
            'changed' => $push === null ? null : array_keys(array_filter(
                $live['state'],
                static fn (mixed $value, string $key): bool => $value !== ($push[1][$key] ?? null),
                ARRAY_FILTER_USE_BOTH,
            )),
            'editors' => $this->app->entries()->editing($entry, $this->user()->id),
        ]);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $entry = $this->entry($params, false);
        $this->drop($entry);

        return $this->redirectWith($this->base, 'success', $this->t('%s is deleted.', $entry->title));
    }

    /**
     * The chosen posts, or entries of an added type, published, unpublished or deleted at once.
     *
     * @param array<string, string> $params
     */
    public function bulk(Request $request, array $params = []): Response
    {
        $this->kind($params);

        return $this->changeMany($request, $this->type, $this->base, $this->action(''), function (Entry $entry): ?string {
            $this->drop($entry);

            return null;
        });
    }

    private function drop(Entry $entry): void
    {
        if (!$this->app->entries()->delete($entry)) {
            throw HttpException::notFound();
        }
        $this->audit($this->action('deleted'), 'content:' . $entry->id, ['path' => $entry->path]);
    }

    /**
     * The form's fields as an entry: the text cleaned, the image checked, the date turned to UTC.
     * The status comes from the button: publish, unpublish, or keep as it is.
     *
     * @param array<mixed> $form
     * @return array{title: string, slug: string, excerpt: string, image_id: int|null, published_at: string|null,
     *               body: array<string, mixed>, status: string, fields?: array<string, string>}
     * @throws ValidationException
     */
    private function input(array $form, string $status): array
    {
        $user = $this->user();
        $status = match (self::text($form, 'status')) {
            Entries::PUBLISHED => Entries::PUBLISHED,
            Entries::DRAFT => Entries::DRAFT,
            default => $status,
        };
        // With reviews on, what they may not publish waits for a reviewer instead (update()).
        if ($status === Entries::PUBLISHED && !$user->can('content.publish') && !$this->reviewing()) {
            throw HttpException::forbidden('You do not have permission to publish.');
        }
        $imageId = (int) self::text($form, 'image_id');
        if ($imageId > 0 && $this->app->media()->image($imageId) === null) {
            throw new ValidationException(['image_id' => 'Choose an image from the media library.']);
        }

        $input = [
            'title' => self::text($form, 'title'),
            'slug' => self::text($form, 'slug'),
            'excerpt' => self::text($form, 'excerpt'),
            'image_id' => $imageId > 0 ? $imageId : null,
            'published_at' => $this->utc(self::text($form, 'published_at')),
            'publish_at' => $this->utc(self::text($form, 'publish_at'), 'publish_at'),
            'unpublish_at' => $this->utc(self::text($form, 'unpublish_at'), 'unpublish_at'),
            'body' => $this->body(self::text($form, 'body')),
            'status' => $status,
        ];
        // Sent only while the site takes comments: turning them off there leaves each post's choice as it is.
        if ($this->type === 'post' && array_key_exists('comments', $form)) {
            $input['comments'] = self::text($form, 'comments') === '1';
        }
        if (array_key_exists('members_only', $form)) {
            $input['members_only'] = self::text($form, 'members_only') === '1';
        }
        if (array_key_exists('seo', $form)) {
            $input['seo'] = self::seo($form);
        }
        $defined = Types::fieldsOf($this->app->settings(), $this->type);
        if ($defined !== []) {
            $media = fn (int $id): ?array => $this->app->media()->find($id);
            $entries = fn (int $id): ?string => $this->app->entries()->find($id)?->type;
            $input['fields'] = Fields::values($defined, self::fields($form), $media, $entries);
        }

        return $input;
    }

    /**
     * The categories ticked or typed, and the tags typed, checked before the post is saved.
     *
     * @param array<mixed> $form
     * @return array<string, array{ids: list<int>, names: list<string>}>
     * @throws ValidationException
     */
    private function terms(array $form, string $locale): array
    {
        if ($this->type !== 'post') {
            return [];
        }
        $ids = is_array($form['categories'] ?? null) ? array_values($form['categories']) : [];

        return [
            'category' => $this->app->terms()->check('category', $locale, $ids, [self::text($form, 'category')]),
            'tag' => $this->app->terms()->check('tag', $locale, [], explode(',', self::text($form, 'tags'))),
        ];
    }

    /** @param array<mixed> $form */
    private static function text(array $form, string $key): string
    {
        $value = $form[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The fields two saves merge, written alike whoever sent them: the text cleaned as it is stored,
     * categories as sorted ids, tags as one list.
     *
     * @param array<mixed> $form
     * @return array{title: string, slug: string, excerpt: string, published_at: string, body: string, image_id: string,
     *               categories: list<string>, tags: string, fields: string, seo: string}
     */
    private function comparable(array $form): array
    {
        $categories = is_array($form['categories'] ?? null) ? $form['categories'] : [];
        $categories = array_map(strval(...), array_filter($categories, is_scalar(...)));
        sort($categories);
        $tags = array_filter(array_map(
            static fn (string $tag): string => trim((string) preg_replace('/\s+/u', ' ', $tag)),
            explode(',', self::text($form, 'tags')),
        ), static fn (string $tag): bool => $tag !== '');
        $imageId = (int) self::text($form, 'image_id');

        return [
            'title' => self::text($form, 'title'),
            'slug' => self::text($form, 'slug'),
            'excerpt' => self::text($form, 'excerpt'),
            'published_at' => self::text($form, 'published_at'),
            'publish_at' => self::text($form, 'publish_at'),
            'unpublish_at' => self::text($form, 'unpublish_at'),
            'body' => Layout::onlyText($this->body(self::text($form, 'body'))) ?? '',
            'image_id' => $imageId > 0 ? (string) $imageId : '',
            'categories' => array_values(array_unique($categories)),
            'tags' => implode(', ', $tags),
            // Merged as one: a save takes all of its fields, or none.
            'fields' => (string) json_encode(self::fields($form), JSON_UNESCAPED_UNICODE),
            'seo' => (string) json_encode(self::seo($form), JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * The search settings sent (seo[title], seo[description], seo[image], seo[noindex]) as stored; after a merge, the
     * JSON comparable() made of them.
     *
     * @param array<mixed> $form
     * @return array{title?: string, description?: string, image?: int, noindex?: bool, keyword?: string}
     */
    private static function seo(array $form): array
    {
        $sent = $form['seo'] ?? [];
        $sent = is_string($sent) ? json_decode($sent, true) : $sent;
        if (is_array($sent) && in_array($sent['noindex'] ?? null, ['1', true], true)) {
            $sent['noindex'] = true;
        }

        return Entries::seo($sent);
    }

    /**
     * The fields' values sent, filled ones only, by key; after a merge, the JSON comparable() made of them.
     *
     * @param array<mixed> $form
     * @return array<string, string>
     */
    private static function fields(array $form): array
    {
        $sent = $form['fields'] ?? [];
        $sent = is_string($sent) ? json_decode($sent, true) : $sent;
        $fields = [];
        foreach (is_array($sent) ? $sent : [] as $key => $value) {
            if (is_string($key) && is_scalar($value) && trim((string) $value) !== '') {
                $fields[$key] = trim((string) $value);
            }
        }
        ksort($fields);

        return $fields;
    }

    /**
     * The stored post as its form shows it, the date in the site's time zone.
     *
     * @return array{title: string, slug: string, excerpt: string, published_at: string, body: string, image_id: string,
     *               categories: list<string>, tags: string, fields: string, seo: string}
     */
    private function values(Entry $entry): array
    {
        $zone = new \DateTimeZone($this->app->settings()->string('site.timezone', 'UTC'));
        $date = $entry->publishedAt === null
            ? ''
            : (new \DateTimeImmutable($entry->publishedAt, new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d\TH:i');
        $filed = $this->app->terms()->of($entry->id);
        $of = static fn (string $taxonomy): array => array_filter($filed, static fn (array $term): bool => $term['taxonomy'] === $taxonomy);

        return $this->comparable([
            'title' => $entry->title,
            'slug' => $entry->slug,
            'excerpt' => $entry->excerpt,
            'published_at' => $date,
            'publish_at' => $this->zoned($entry->publishAt),
            'unpublish_at' => $this->zoned($entry->unpublishAt),
            'body' => self::html($entry),
            'image_id' => (string) ($entry->imageId ?? ''),
            'categories' => array_column($of('category'), 'id'),
            'tags' => implode(', ', array_column($of('tag'), 'name')),
            'fields' => $entry->fields,
            'seo' => $entry->seo,
        ]);
    }

    /**
     * What this person had in the fields that clashed, to show beside them: the text as HTML, the rest as plain text.
     *
     * @param array<string, string|list<string>> $mine
     * @return array<string, string>
     */
    private function yours(Entry $entry, array $mine): array
    {
        $names = array_column($this->app->terms()->all('category', $entry->locale), 'name', 'id');
        $shown = [];
        foreach ($mine as $key => $value) {
            $shown[$key] = match (true) {
                is_array($value) => implode(', ', array_map(static fn (string $id): string => (string) ($names[(int) $id] ?? ''), $value)),
                $key === 'image_id' => basename($this->app->media()->image((int) $value)['src'] ?? ''),
                default => $value,
            };
        }

        return $shown;
    }

    /** @param array<string, array{ids: list<int>, names: list<string>}> $terms */
    private function file(Entry $entry, array $terms): void
    {
        foreach ($terms as $taxonomy => $checked) {
            $this->app->terms()->file($entry->id, $entry->locale, $taxonomy, $checked);
        }
    }

    /**
     * The post as the editors share it (LIVE).
     *
     * @return array<string, mixed>
     */
    private function liveOf(Entry $entry): array
    {
        $values = $this->values($entry);
        $seo = $entry->seo;

        return [
            'title' => $values['title'], 'slug' => $values['slug'], 'excerpt' => $values['excerpt'],
            'published_at' => $values['published_at'],
            'tags' => $values['tags'], 'categories' => $values['categories'], 'comments' => $entry->comments ? '1' : '',
            'members_only' => $entry->membersOnly ? '1' : '', 'seo_title' => (string) ($seo['title'] ?? ''),
            'seo_description' => (string) ($seo['description'] ?? ''), 'seo_keyword' => (string) ($seo['keyword'] ?? ''),
            'seo_noindex' => ($seo['noindex'] ?? false) === true ? '1' : '', 'body' => $values['body'],
        ];
    }

    /**
     * A state an editor sent (LIVE): text fields as text, ticked categories as their ids, switches as '1' or '', the
     * text cleaned as saving cleans it. Null when it is not one.
     *
     * @return array<string, mixed>|null
     */
    private function liveState(mixed $state): ?array
    {
        if (!is_array($state)) {
            return null;
        }
        $clean = [];
        foreach (self::LIVE as $key) {
            $value = $state[$key] ?? null;
            if ($key === 'categories') {
                $ids = is_array($value) ? array_filter($value, static fn (mixed $id): bool => is_string($id) && ctype_digit($id)) : [];
                if (!is_array($value) || count($value) > 500 || count($ids) !== count($value)) {
                    return null;
                }
                $value = array_values(array_unique($value));
                sort($value);
            } elseif (!is_string($value) || strlen($value) > ($key === 'body' ? 2000000 : 5000)) {
                return null;
            } elseif (in_array($key, ['comments', 'members_only', 'seo_noindex'], true)) {
                $value = $value === '1' ? '1' : '';
            } elseif ($key === 'body') {
                $value = Layout::onlyText($this->body($value)) ?? '';
            }
            $clean[$key] = $value;
        }

        return $clean;
    }

    /**
     * Rich text as the layout a post stores: one section, one column, one text block, cleaned by Layout::clean.
     *
     * @return array<string, mixed>
     */
    private function body(string $html): array
    {
        $text = ['id' => 'text', 'type' => 'text', 'content' => ['html' => $html]];
        $column = ['id' => 'column', 'type' => 'column', 'children' => [$text]];

        $document = ['v' => 1, 'sections' => [['id' => 'post', 'type' => 'section', 'children' => [$column]]]];

        return Layout::clean($document, null, false, false, fn (int $id): ?array => $this->app->media()->image($id));
    }

    /** The rich text of a post: its text block's HTML. */
    private static function html(Entry $entry): string
    {
        return Layout::onlyText($entry->body) ?? '';
    }

    /**
     * Which type the address names: posts at /admin/posts, an added type's entries at /admin/content/<key>.
     *
     * @param array<string, string> $params
     */
    private function kind(array $params): void
    {
        if (!isset($params['type'])) {
            return;
        }
        $this->kind = Types::find($this->app->settings(), $params['type']) ?? throw HttpException::notFound();
        $this->type = $this->kind['key'];
        $this->base = '/admin/content/' . $this->kind['key'];
    }

    /** The activity log's name for something done to a post, or to another type's entry. */
    private function action(string $done): string
    {
        return ($this->type === 'post' ? 'post.' : 'entry.') . $done;
    }

    /** @param array<string, string> $params */
    private function entry(array $params, bool $held = true): Entry
    {
        $this->kind($params);
        $entry = $this->app->entries()->find((int) ($params['id'] ?? 0));
        if ($entry === null || $entry->type !== $this->type) {
            throw HttpException::notFound();
        }
        if (!$this->mayEdit($entry->authorId, $entry->status, $held && $this->reviewing())) {
            throw HttpException::forbidden('You do not have permission to change this post.');
        }

        return $entry;
    }

    /**
     * @param array<mixed>          $old what was sent, shown again after a refused save
     * @param array<string, string> $errors already translated
     * @param array<string, string> $yours what this person had in fields that clashed with someone else's save
     * @param array{state: array<string, mixed>, saved_at: string, restored?: bool}|null $copy their unsaved changes
     *        from before (draft()): offered back, or restored in $old, saved as if from the post they were made on
     */
    private function form(?Entry $entry, array $old, array $errors, int $status = 200, array $yours = [], ?array $copy = null): Response
    {
        $restored = $copy['restored'] ?? false;
        $copyBase = $restored ? json_decode(self::text($old, 'base'), true) : null;
        $zone = new \DateTimeZone($this->app->settings()->string('site.timezone', 'UTC'));
        $date = $entry?->publishedAt === null
            ? ''
            : (new \DateTimeImmutable($entry->publishedAt, new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d\TH:i');
        $imageId = (int) ($old['image_id'] ?? $entry->imageId ?? 0);
        $image = $imageId > 0 ? $this->app->media()->image($imageId) : null;
        $user = $this->user();
        $locale = is_string($old['locale'] ?? null) ? $old['locale'] : $entry->locale ?? $this->app->contentLocales()[0];
        $filed = $entry === null ? [] : $this->app->terms()->of($entry->id);
        $tags = array_column(array_filter($filed, static fn (array $term): bool => $term['taxonomy'] === 'tag'), 'name');
        $chosen = is_array($old['categories'] ?? null)
            ? array_map(intval(...), $old['categories'])
            : array_column(array_filter($filed, static fn (array $term): bool => $term['taxonomy'] === 'category'), 'id');

        $defined = Types::fieldsOf($this->app->settings(), $this->type);
        $fieldValues = is_array($old['fields'] ?? null) ? self::fields($old) : $entry->fields ?? [];
        $seo = array_key_exists('seo', $old) ? self::seo($old) : $entry->seo ?? [];
        $seoImageId = $seo['image'] ?? 0;
        $seoImage = $seoImageId > 0 ? $this->app->media()->image($seoImageId) : null;
        $seoImage = $seoImage === null ? null : $seoImage + ['id' => $seoImageId];

        return $this->page('admin/posts/edit', [
            'entry' => $entry,
            'base' => $this->base,
            'kind' => $this->kind,
            'values' => [
                'title' => is_string($old['title'] ?? null) ? $old['title'] : $entry->title ?? '',
                'slug' => is_string($old['slug'] ?? null) ? $old['slug'] : $entry->slug ?? '',
                'excerpt' => is_string($old['excerpt'] ?? null) ? $old['excerpt'] : $entry->excerpt ?? '',
                'published_at' => is_string($old['published_at'] ?? null) ? $old['published_at'] : $date,
                'publish_at' => is_string($old['publish_at'] ?? null) ? $old['publish_at'] : $this->zoned($entry?->publishAt),
                'unpublish_at' => is_string($old['unpublish_at'] ?? null) ? $old['unpublish_at'] : $this->zoned($entry?->unpublishAt),
                // Cleaned again: what was sent is shown, never run.
                'body' => Html::rich(
                    is_string($old['body'] ?? null) ? $old['body'] : ($entry === null ? '' : self::html($entry)),
                    fn (int $id): ?array => $this->app->media()->image($id),
                ),
                'locale' => $locale,
                'category' => is_string($old['category'] ?? null) ? $old['category'] : '',
                'tags' => is_string($old['tags'] ?? null) ? $old['tags'] : implode(', ', $tags),
                'comments' => is_string($old['comments'] ?? null) ? $old['comments'] === '1' : $entry->comments ?? true,
                'members_only' => is_string($old['members_only'] ?? null) ? $old['members_only'] === '1' : $entry->membersOnly ?? false,
                'seo' => $seo,
            ],
            'seoImage' => $seoImage,
            'keyword' => $entry === null ? [] : Keyword::of($entry->proposed()),
            'categories' => $this->type === 'post' ? $this->app->terms()->all('category', $locale) : [],
            'fields' => $defined,
            'fieldValues' => $fieldValues,
            'fieldFiles' => $this->fieldFiles($defined, $fieldValues),
            'fieldChoices' => $this->fieldChoices($defined, $locale),
            'translations' => $entry === null ? [] : $this->translationChoices($entry),
            'chosen' => $chosen,
            'image' => $image === null ? null : $image + ['id' => $imageId],
            'updatedAt' => $restored ? self::text($old, 'updated_at') : $entry?->proposed()->updatedAt ?? '',
            'review' => [
                'on' => $this->reviewing(),
                'at' => $entry?->pendingAt,
                'by' => $this->nameOf($entry?->pendingBy),
            ],
            'saved' => $entry === null ? null : (is_array($copyBase) ? $copyBase : $this->values($entry)),
            'copy' => $copy === null ? null : [
                'at' => $copy['saved_at'],
                'changed' => self::text(is_array($copy['state']['form'] ?? null) ? $copy['state']['form'] : [], 'updated_at')
                    !== $entry?->proposed()->updatedAt,
                'restored' => $restored,
                'live' => $copy['state']['live'] ?? null,
            ],
            'yours' => $yours,
            'locales' => $this->app->contentLocales(),
            'errors' => $errors,
            'canPublish' => $user->can('content.publish'),
            'commentsOn' => $this->type === 'post' && $this->app->settings()->bool('comments.enabled'),
            'canDelete' => $entry !== null && $user->can('content.delete'),
            'live' => $entry !== null && $entry->status === Entries::PUBLISHED,
            'scheduled' => $entry !== null && $entry->status === Entries::PUBLISHED && !$entry->isLive(gmdate('Y-m-d H:i:s')),
        ], $status);
    }
}
