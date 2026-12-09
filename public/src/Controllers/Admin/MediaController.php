<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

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
        $search = trim($request->queryString('q'));
        $page = max(1, (int) $request->queryString('page', '1'));
        $result = $this->app->media()->list($search, $page, self::PER_PAGE);
        $user = $this->user();

        return $this->page('admin/media/index', [
            'items' => $result['items'],
            'page' => $page,
            'hasMore' => $result['hasMore'],
            'search' => $search,
            'canManage' => $user->can('media.manage'),
            'userId' => $user->id,
            'maxMb' => max(1, $this->app->settings()->int('media.max_upload_mb', 20)),
        ]);
    }

    /** What a picker needs: the shape is shared with the block editor. */
    public function library(Request $request): Response
    {
        $page = max(1, (int) $request->queryString('page', '1'));
        $result = $this->app->media()->list(trim($request->queryString('q')), $page, self::PER_PAGE);

        return Response::json([
            'items' => array_map(fn (array $item): array => [
                'id' => $item['id'],
                'url' => $this->app->url(Media::urlPath($item)),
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
        foreach ($files as $file) {
            $name = is_string($file['name'] ?? null) ? $file['name'] : '';
            try {
                $item = $this->app->media()->storeUpload($file, $this->user()->id);
            } catch (ValidationException $exception) {
                $errors[] = ($name === '' ? '' : mb_substr($name, 0, 80) . ': ') . $this->t($exception->first());
                continue;
            }
            $stored++;
            $this->audit('media.uploaded', 'media:' . $item['id'], ['path' => $item['path']]);
        }
        if ($files === []) {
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
        $item = $this->item($params);
        if (!$this->user()->can('media.manage') && $item['uploaded_by'] !== $this->user()->id) {
            throw HttpException::forbidden('You can only change the files you uploaded.');
        }
        $this->app->media()->updateAlt($item['id'], $request->input('alt'));
        if ($request->wantsJson()) {
            return Response::json(['saved' => true]);
        }

        return $this->redirectWith('/admin/media', 'success', $this->t('The description is saved.'));
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $item = $this->item($params);
        $this->app->media()->delete($item['id']);
        $this->audit('media.deleted', 'media:' . $item['id'], ['path' => $item['path']]);

        return $this->redirectWith('/admin/media', 'success', $this->t('%s is deleted.', $item['filename']));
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
