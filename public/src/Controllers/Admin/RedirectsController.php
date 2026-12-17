<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Old addresses that lead on (Redirects): those made when a page moved, and those added here, which may be deleted
 * (content.publish: a redirect changes what visitors reach). Below, the 404 log, each address a click from a redirect.
 */
final class RedirectsController extends Controller
{
    public function index(Request $request): Response
    {
        // From the 404 log: the old address is filled in.
        $from = $request->queryString('from', '');

        return $this->list(max(1, (int) $request->queryString('page', '1')), [], $from === '' ? [] : ['from' => $from]);
    }

    public function add(Request $request): Response
    {
        try {
            $id = $this->app->redirects()->add($this->app->contentLocales(), $request->input('from'), $request->input('to'));
        } catch (ValidationException $exception) {
            return $this->list(1, $this->translateErrors($exception->errors), $request->body, 422);
        }
        $this->audit('redirect.added', 'redirect:' . $id, ['from' => $request->input('from'), 'to' => $request->input('to')]);

        return $this->redirectWith('/admin/redirects', 'success', $this->t('The redirect is added.'));
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $this->app->redirects()->delete((int) $params['id']);
        $this->audit('redirect.deleted', 'redirect:' . $params['id']);

        return $this->redirectWith('/admin/redirects', 'success', $this->t('The redirect is deleted.'));
    }

    /** @param array<string, string> $params */
    public function forget(Request $request, array $params): Response
    {
        $this->app->redirects()->forget((int) $params['id']);

        return $this->redirectWith('/admin/redirects', 'success', $this->t('The address is off the list.'));
    }

    /**
     * @param array<string, string> $errors translated
     * @param array<string, mixed>  $old
     */
    private function list(int $page, array $errors, array $old, int $status = 200): Response
    {
        $locales = $this->app->contentLocales();
        $list = $this->app->redirects()->listing($page);
        // Where each one made when a page moved leads now.
        $paths = [];
        foreach ($list['items'] as $item) {
            if ($item['content_id'] !== null) {
                $paths[$item['id']] = $this->app->entries()->find($item['content_id'])?->path;
            }
        }

        return $this->page('admin/redirects', [
            'page' => $page,
            'list' => $list,
            'missing' => $this->app->redirects()->missing(),
            'paths' => $paths,
            'main' => $locales[0],
            'errors' => $errors,
            'old' => $old,
        ], $status);
    }
}
