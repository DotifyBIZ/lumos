<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\App;
use Dotify\Lumos\Http\Response;

final class DashboardController extends Controller
{
    public function show(): Response
    {
        $user = $this->user();

        return $this->page('admin/dashboard', [
            'secured' => $this->twoFactor()->isEnabled($user),
            'databaseFailed' => $user->isOwner() && is_array($this->app->settings()->get(App::MIGRATION_FAILED)),
        ]);
    }
}
