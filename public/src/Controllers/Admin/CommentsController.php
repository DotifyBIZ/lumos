<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Comments;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/** Comments waiting for approval, and those approved: approved, or deleted (content.publish). */
final class CommentsController extends Controller
{
    public function index(Request $request): Response
    {
        $status = $request->queryString('status') === Comments::APPROVED ? Comments::APPROVED : Comments::PENDING;
        $page = max(1, (int) $request->queryString('page', '1'));

        return $this->page('admin/comments', [
            'status' => $status,
            'page' => $page,
            'list' => $this->app->comments()->listing($status, $page),
            'waiting' => $this->app->comments()->waiting(),
            'enabled' => $this->app->settings()->bool('comments.enabled'),
        ]);
    }

    /** @param array<string, string> $params */
    public function approve(Request $request, array $params): Response
    {
        $this->app->comments()->approve((int) $params['id']);
        $this->audit('comment.approved', 'comment:' . $params['id']);

        return $this->redirectWith('/admin/comments', 'success', $this->t('The comment is approved.'));
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        $this->app->comments()->delete((int) $params['id']);
        $this->audit('comment.deleted', 'comment:' . $params['id']);
        $back = $request->input('status') === Comments::APPROVED ? '/admin/comments?status=' . Comments::APPROVED : '/admin/comments';

        return $this->redirectWith($back, 'success', $this->t('The comment is deleted.'));
    }
}
