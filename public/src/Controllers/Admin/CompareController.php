<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Import\Client;
use Dotify\Lumos\Import\Compare;

/**
 * An imported page beside the old one, signed off or sent back (Compare). It publishes nothing, but signing a page
 * off says the import is right, so it takes content.publish.
 */
final class CompareController extends Controller
{
    public function index(Request $request): Response
    {
        $state = $request->queryString('state');
        $state = in_array($state, [Compare::OPEN, Compare::MATCHES, Compare::NEEDS_WORK], true) ? $state : '';
        $page = $request->page();
        $compare = new Compare($this->app->db());

        return $this->page('admin/import-compare', [
            'state' => $state,
            'page' => $page,
            'list' => $compare->listing($state, $page),
            'counts' => $compare->counts(),
            'main' => $this->app->contentLocales()[0],
        ]);
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->one((int) $params['id'], [], 200);
    }

    /** @param array<string, string> $params */
    public function save(Request $request, array $params): Response
    {
        $id = (int) $params['id'];
        $compare = new Compare($this->app->db());
        $row = $compare->find($id) ?? throw HttpException::notFound();
        try {
            $compare->set($id, $request->input('state'), $request->input('note'), $this->user()->id);
        } catch (ValidationException $exception) {
            return $this->one($id, $this->translateErrors($exception->errors), 422);
        }
        $this->audit('import.compared', 'entry:' . $id, ['state' => $request->input('state'), 'title' => mb_substr($row['title'], 0, 100)]);
        $next = $compare->nextOpen($id);

        return $this->app->redirect($next === null ? '/admin/import/compare' : '/admin/import/compare/' . $next);
    }

    /** @param array<string, string> $errors translated */
    private function one(int $id, array $errors, int $status): Response
    {
        $row = (new Compare($this->app->db()))->find($id) ?? throw HttpException::notFound();
        $main = $this->app->contentLocales()[0];
        $prefix = $row['locale'] === $main ? '' : '/' . $row['locale'];
        $path = $prefix . ($row['path'] === '/' && $prefix !== '' ? '' : $row['path']);
        $origin = $row['old'] === '' ? null : (string) preg_replace('~^(https?://[^/]+).*$~i', '$1', $row['old']);
        $framed = $origin !== null && str_starts_with($origin, 'https://');
        $check = $this->app->frameable ?? (new Client($origin . '/', '', false))->frameable(...);
        $frameable = $framed && $check($row['old'], $this->app->request()->origin());
        $data = ['row' => $row, 'path' => $path, 'errors' => $errors, 'frameable' => $frameable];
        $response = $this->page('admin/import-compare-one', $data, $status);
        if ($framed) {
            $response->csp['frame-src'][] = $origin;
        }

        return $response;
    }
}
