<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/** The activity log, newest first, fifty to a page. */
final class ActivityController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $page = max(1, (int) ($request->query['page'] ?? 1));
        $action = $request->query['action'] ?? '';
        $action = is_string($action) && preg_match('/^[a-z_.]{0,100}$/', $action) === 1 ? $action : '';
        $entries = $this->app->audit()->recent(self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE, $action);

        return $this->page('admin/activity', [
            'entries' => array_slice($entries, 0, self::PER_PAGE),
            'page' => $page,
            'hasMore' => count($entries) > self::PER_PAGE,
            'action' => $action,
        ]);
    }
}
