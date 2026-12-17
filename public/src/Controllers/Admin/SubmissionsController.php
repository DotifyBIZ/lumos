<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/** What visitors sent through the site's forms (Forms), newest first, each deleted once dealt with (content.publish). */
final class SubmissionsController extends Controller
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->queryString('page', '1'));

        return $this->page('admin/submissions', ['page' => $page, 'list' => $this->app->forms()->listing($page)]);
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $this->app->forms()->delete((int) $params['id']);
        $this->audit('submission.deleted', 'submission:' . $params['id']);

        return $this->redirectWith('/admin/submissions', 'success', $this->t('The submission is deleted.'));
    }
}
