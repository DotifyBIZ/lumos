<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Media\Media;

/**
 * The media library. Anyone who may upload sees every file, so a picker can
 * offer them all; changing the alt text or deleting a file belongs to the
 * uploader (alt text only) or to someone with "media.manage".
 *
 * @phpstan-import-type Item from Media
 */
final class MediaController extends Controller
{
    private const PER_PAGE = 24;

    public function index(Request $request): Response
    {
        $this->mayOpen();
        $search = trim($request->queryString('q'));
        $page = $request->page();
        $result = $this->app->media()->list($search, $page, self::PER_PAGE);
        $user = $this->user();

        return $this->page('admin/media/index', [
            'items' => $result['items'],
            'page' => $page,
            'hasMore' => $result['hasMore'],
            'search' => $search,
            'canManage' => $user->can('media.manage'),
            'userId' => $user->id,
            'maxMb' => max(1, intdiv($this->app->media()->maxBytes(), 1048576)),
        ]);
    }

    /** What a picker needs: the shape is shared with the block editor. */
    public function library(Request $request): Response
    {
        $this->mayOpen();
        $page = $request->page();
        $result = $this->app->media()->list(trim($request->queryString('q')), $page, self::PER_PAGE);

        return Response::json([
            'items' => array_map(fn (array $item): array => [
                'id' => $item['id'],
                'url' => $this->app->url(Media::urlPath($item)),
                // Below the site, as a style keeps it: url(/uploads/...).
                'path' => Media::urlPath($item),
                'alt' => $item['alt'],
                'width' => $item['width'],
                'height' => $item['height'],
                'mime' => $item['mime'],
                'filename' => $item['filename'],
            ], $result['items']),
            'next_page' => $result['hasMore'] ? $page + 1 : null,
        ]);
    }

    public function upload(Request $request): Response
    {
        $stored = 0;
        $errors = [];
        $files = self::uploadedFiles($request->files['files'] ?? null);
        $postMax = Media::parseSize((string) ini_get('post_max_size'));
        $tooBig = $files === [] && $request->body === [] && $postMax > 0 && (int) $request->header('content-length') > $postMax;
        if ($tooBig) {
            // PHP threw the whole request away, token included; nothing was changed, so there is nothing to protect.
            $errors[] = $this->t('The file is larger than the server allows.');
        } elseif (!$this->app->csrf()->isValid($request)) {
            throw new HttpException(419, 'The form has expired. Go back, reload the page and try again.');
        }
        foreach ($files as $file) {
            $name = is_string($file['name'] ?? null) ? $file['name'] : '';
            try {
                $item = $this->app->media()->storeUpload($file, $this->user()->id);
            } catch (ValidationException $exception) {
                $errors[] = ($name === '' ? '' : mb_substr(mb_scrub($name), 0, 80) . ': ') . $this->t($exception->first());
                continue;
            }
            $stored++;
            $this->audit('media.uploaded', 'media:' . $item['id'], ['path' => $item['path']]);
        }
        if ($files === [] && !$tooBig) {
            $errors[] = $this->t('No file was chosen.');
        }

        if ($request->wantsJson()) {
            if ($stored === 0) {
                return Response::jsonError(422, 'upload_failed', implode(' ', $errors), ['errors' => $errors]);
            }

            return Response::json(['uploaded' => $stored, 'errors' => $errors]);
        }
        if ($stored > 0) {
            $this->app->session()->flash('success', $this->app->translator()->plural('%d file uploaded.', '%d files uploaded.', $stored));
        }
        foreach ($errors as $error) {
            $this->app->session()->flash('danger', $error);
        }

        return $this->app->redirect('/admin/media');
    }

    /** @param array<string, string> $params */
    public function alt(Request $request, array $params): Response
    {
        $this->mayOpen();
        $item = $this->item($params);
        if (!$this->user()->can('media.manage') && $item['uploaded_by'] !== $this->user()->id) {
            throw HttpException::forbidden('You can only change the files you uploaded.');
        }
        $base = $request->body['base'] ?? null;
        $theirs = $this->app->media()->updateAlt($item['id'], $request->input('alt'), is_string($base) ? $base : null);
        if ($theirs !== null) {
            $message = $this->t(
                'Not saved: someone else changed the description of %s to “%s” meanwhile. Yours was “%s”.',
                $item['filename'],
                $theirs,
                $request->input('alt'),
            );

            return $request->wantsJson()
                ? Response::jsonError(409, 'conflict', $message)
                : $this->redirectWith('/admin/media', 'danger', $message);
        }
        if ($request->wantsJson()) {
            return Response::json(['saved' => true]);
        }

        return $this->redirectWith('/admin/media', 'success', $this->t('The description is saved.'));
    }

    /** @param array<string, string> $params */
    public function confirmDelete(Request $request, array $params): Response
    {
        $item = $this->item($params);
        $uses = $this->app->media()->uses($item);
        $types = Types::all($this->app->settings());
        $found = [];
        foreach ($uses['entries'] as $entry) {
            if ($entry['type'] === 'template') {
                $found[] = [$this->t('Theme parts'), $entry['title'], match ($entry['path']) {
                    Entries::NOT_FOUND => '/admin/pages/not-found',
                    Entries::POST_TEMPLATE => '/admin/posts/template',
                    default => '/admin/theme-parts/' . $entry['id'],
                }];
                continue;
            }
            $base = match ($entry['type']) {
                'page' => '/admin/pages',
                'post' => '/admin/posts',
                default => '/admin/content/' . $entry['type'],
            };
            $kind = match ($entry['type']) {
                'page' => $this->t('Page'),
                'post' => $this->t('Post'),
                default => $types[$entry['type']]['name'] ?? $entry['type'],
            };
            $found[] = [$kind, $entry['title'], $base . '/' . $entry['id']];
        }
        foreach ($uses['settings'] as $name) {
            $found[] = $name === 'site.logo'
                ? [$this->t('Settings'), $this->t('Logo'), '/admin/settings']
                : [$this->t('Brand'), $this->t('Site icon'), '/admin/brand'];
        }

        return $this->page('admin/media/delete', ['item' => $item, 'uses' => $found]);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $item = $this->item($params);
        try {
            $this->app->media()->delete($item['id']);
        } catch (ValidationException $exception) {
            return $this->redirectWith('/admin/media', 'danger', $this->t($exception->first()));
        }
        $this->audit('media.deleted', 'media:' . $item['id'], ['path' => $item['path']]);

        return $this->redirectWith('/admin/media', 'success', $this->t('%s is deleted.', $item['filename']));
    }

    /** The library is for anyone who may upload or manage files. */
    private function mayOpen(): void
    {
        $user = $this->user();
        if (!$user->can('media.upload') && !$user->can('media.manage')) {
            throw HttpException::forbidden('You do not have permission to do this.');
        }
    }

    /**
     * @param array<string, string> $params
     * @return Item
     */
    private function item(array $params): array
    {
        return $this->app->media()->find((int) ($params['id'] ?? 0)) ?? throw HttpException::notFound();
    }

    /**
     * PHP lays out "files[]" as one array per property; this turns it into one entry per file.
     *
     * @return list<array<string, mixed>>
     */
    private static function uploadedFiles(mixed $field): array
    {
        if (!is_array($field) || !is_array($field['error'] ?? null)) {
            return is_array($field) && isset($field['error']) && $field['error'] !== UPLOAD_ERR_NO_FILE ? [$field] : [];
        }
        $files = [];
        foreach (array_keys($field['error']) as $key) {
            $file = [];
            foreach (['name', 'tmp_name', 'error'] as $property) {
                $file[$property] = is_array($field[$property] ?? null) ? ($field[$property][$key] ?? null) : null;
            }
            if ($file['error'] !== UPLOAD_ERR_NO_FILE) {
                $files[] = $file;
            }
        }

        return $files;
    }
}
