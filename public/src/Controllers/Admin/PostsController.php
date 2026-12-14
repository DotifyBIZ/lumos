<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Html;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Posts: the list, newest first, and the article editor: a title, rich text,
 * a main image, a summary and a date. The text is stored as a layout of one
 * text block, so a post draws like a page and a theme's post template can
 * place it. Saving works as for pages: the first save wins.
 */
final class PostsController extends Controller
{
    private const TYPE = 'post';

    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->queryString('page', '1'));
        $posts = $this->app->entries()->newest(self::TYPE, $page, self::PER_PAGE);

        return $this->page('admin/posts/index', [
            'posts' => $posts['items'],
            'editable' => array_map(fn (array $post): bool => $this->mayEdit($post['author_id'], $post['status']), $posts['items']),
            'page' => $page,
            'more' => $posts['more'],
            'languages' => count($this->app->contentLocales()) > 1,
            'canCreate' => $this->user()->can('content.create'),
            'canDesign' => $this->user()->can('content.design'),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null, [], []);
    }

    public function store(Request $request): Response
    {
        $user = $this->user();
        try {
            $input = $this->input($request, Entries::DRAFT);
            $locale = $request->input('locale', $this->app->contentLocales()[0]);
            $terms = $this->terms($request, $locale);
            $entry = $this->app->entries()->create(self::TYPE, $locale, $input, $user->id);
        } catch (ValidationException $exception) {
            return $this->form(null, $request->body, $this->translateErrors($exception->errors), 422);
        }
        $this->file($entry, $terms);
        $action = $entry->status === Entries::PUBLISHED ? 'post.published' : 'post.created';
        $this->audit($action, 'content:' . $entry->id, ['path' => $entry->path]);

        $message = $entry->status === Entries::PUBLISHED ? 'The post is published.' : 'The post is saved.';

        return $this->redirectWith('/admin/posts/' . $entry->id, 'success', $this->t($message));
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
        return $this->form($this->entry($params), [], []);
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        $user = $this->user();
        // Who may edit was checked on $entry; any change since then moves updated_at.
        $guard = function (Entry $current) use ($request): ?array {
            if ($request->input('updated_at') !== $current->updatedAt) {
                throw new HttpException(
                    409,
                    'Someone else saved this post after you opened it. Reload the page to see their version; your changes are not saved.',
                );
            }

            return null;
        };
        try {
            $terms = $this->terms($request, $entry->locale);
            $saved = $this->app->entries()->update($entry, $this->input($request, $entry->status), $guard, $user->id);
        } catch (ValidationException $exception) {
            return $this->form($entry, $request->body, $this->translateErrors($exception->errors), 422);
        } catch (HttpException $exception) {
            if ($exception->status !== 409) {
                throw $exception;
            }

            return $this->form($entry, $request->body, ['form' => $this->t($exception->getMessage())], 409);
        }
        $this->file($saved, $terms);
        $action = match (true) {
            $saved->status === $entry->status => 'post.updated',
            $saved->status === Entries::PUBLISHED => 'post.published',
            default => 'post.unpublished',
        };
        $this->audit($action, 'content:' . $saved->id, ['path' => $saved->path]);
        $message = match ($action) {
            'post.published' => 'The post is published.',
            'post.unpublished' => 'The post is a draft again: visitors no longer see it.',
            default => 'The post is saved.',
        };

        return $this->redirectWith('/admin/posts/' . $saved->id, 'success', $this->t($message));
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

        return Response::json(['editors' => $this->app->entries()->editing($entry, $this->user()->id), 'updatedAt' => $entry->updatedAt]);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $entry = $this->entry($params);
        if (!$this->app->entries()->delete($entry)) {
            throw HttpException::notFound();
        }
        $this->audit('post.deleted', 'content:' . $entry->id, ['path' => $entry->path]);

        return $this->redirectWith('/admin/posts', 'success', $this->t('%s is deleted.', $entry->title));
    }

    /**
     * The form's fields as an entry: the text cleaned, the image checked, the date turned to UTC.
     * The status comes from the button: publish, unpublish, or keep as it is.
     *
     * @return array{title: string, slug: string, excerpt: string, image_id: int|null, published_at: string|null,
     *               body: array<string, mixed>, status: string}
     * @throws ValidationException
     */
    private function input(Request $request, string $status): array
    {
        $user = $this->user();
        $status = match ($request->input('status')) {
            Entries::PUBLISHED => Entries::PUBLISHED,
            Entries::DRAFT => Entries::DRAFT,
            default => $status,
        };
        if ($status === Entries::PUBLISHED && !$user->can('content.publish')) {
            throw HttpException::forbidden('You do not have permission to publish.');
        }
        $imageId = (int) $request->input('image_id');
        if ($imageId > 0 && $this->app->media()->image($imageId) === null) {
            throw new ValidationException(['image_id' => 'Choose an image from the media library.']);
        }

        return [
            'title' => $request->input('title'),
            'slug' => $request->input('slug'),
            'excerpt' => $request->input('excerpt'),
            'image_id' => $imageId > 0 ? $imageId : null,
            'published_at' => $this->utc($request->input('published_at')),
            'body' => self::body($request->input('body')),
            'status' => $status,
        ];
    }

    /**
     * The categories ticked or typed, and the tags typed, checked before the post is saved.
     *
     * @return array<string, array{ids: list<int>, names: list<string>}>
     * @throws ValidationException
     */
    private function terms(Request $request, string $locale): array
    {
        $ids = $request->body['categories'] ?? [];
        $ids = is_array($ids) ? array_values($ids) : [];

        return [
            'category' => $this->app->terms()->check('category', $locale, $ids, [$request->input('category')]),
            'tag' => $this->app->terms()->check('tag', $locale, [], explode(',', $request->input('tags'))),
        ];
    }

    /** @param array<string, array{ids: list<int>, names: list<string>}> $terms */
    private function file(Entry $entry, array $terms): void
    {
        foreach ($terms as $taxonomy => $checked) {
            $this->app->terms()->file($entry->id, $entry->locale, $taxonomy, $checked);
        }
    }

    /** A date and time from the form, in the site's time zone, as UTC for the database; null when empty. */
    private function utc(string $local): ?string
    {
        if (trim($local) === '') {
            return null;
        }
        $zone = new \DateTimeZone($this->app->settings()->string('site.timezone', 'UTC'));
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $local, $zone);
        if ($time === false || $time->format('Y-m-d\TH:i') !== $local) {
            throw new ValidationException(['published_at' => 'Enter a valid date and time.']);
        }

        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Rich text as the layout a post stores: one section, one column, one text block, cleaned by Layout::clean.
     *
     * @return array<string, mixed>
     */
    private static function body(string $html): array
    {
        $text = ['id' => 'text', 'type' => 'text', 'content' => ['html' => $html]];
        $column = ['id' => 'column', 'type' => 'column', 'children' => [$text]];

        $document = ['v' => 1, 'sections' => [['id' => 'post', 'type' => 'section', 'children' => [$column]]]];

        return Layout::clean($document, null, false, false, static fn (int $id): ?array => null);
    }

    /** The rich text of a post: its text block's HTML. */
    private static function html(Entry $entry): string
    {
        return Layout::onlyText($entry->body) ?? '';
    }

    /** @param array<string, string> $params */
    private function entry(array $params): Entry
    {
        $entry = $this->app->entries()->find((int) ($params['id'] ?? 0));
        if ($entry === null || $entry->type !== self::TYPE) {
            throw HttpException::notFound();
        }
        if (!$this->mayEdit($entry->authorId, $entry->status)) {
            throw HttpException::forbidden('You do not have permission to change this post.');
        }

        return $entry;
    }

    /**
     * @param array<string, mixed>  $old what was sent, shown again after a refused save
     * @param array<string, string> $errors already translated
     */
    private function form(?Entry $entry, array $old, array $errors, int $status = 200): Response
    {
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

        return $this->page('admin/posts/edit', [
            'entry' => $entry,
            'values' => [
                'title' => is_string($old['title'] ?? null) ? $old['title'] : $entry->title ?? '',
                'slug' => is_string($old['slug'] ?? null) ? $old['slug'] : $entry->slug ?? '',
                'excerpt' => is_string($old['excerpt'] ?? null) ? $old['excerpt'] : $entry->excerpt ?? '',
                'published_at' => is_string($old['published_at'] ?? null) ? $old['published_at'] : $date,
                // Cleaned again: what was sent is shown, never run.
                'body' => Html::rich(is_string($old['body'] ?? null) ? $old['body'] : ($entry === null ? '' : self::html($entry))),
                'locale' => $locale,
                'category' => is_string($old['category'] ?? null) ? $old['category'] : '',
                'tags' => is_string($old['tags'] ?? null) ? $old['tags'] : implode(', ', $tags),
            ],
            'categories' => $this->app->terms()->all('category', $locale),
            'chosen' => $chosen,
            'image' => $image === null ? null : $image + ['id' => $imageId],
            'updatedAt' => $entry->updatedAt ?? '',
            'locales' => $this->app->contentLocales(),
            'errors' => $errors,
            'canPublish' => $user->can('content.publish'),
            'canDelete' => $entry !== null && $user->can('content.delete'),
            'live' => $entry !== null && $entry->status === Entries::PUBLISHED,
            'scheduled' => $entry !== null && $entry->status === Entries::PUBLISHED && !$entry->isLive(gmdate('Y-m-d H:i:s')),
        ], $status);
    }
}
