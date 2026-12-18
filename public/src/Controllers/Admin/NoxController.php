<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Nox (owners): the key this site shares with Nox. A new key is shown once, to paste into Nox; it replaces the one
 * before. Disconnecting removes it, and Nox's requests are refused.
 */
final class NoxController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->screen(null);
    }

    public function connect(Request $request): Response
    {
        $key = $this->app->nox()->connect(time());
        $this->audit('nox.connected', 'settings');

        return $this->screen($key)->withHeader('Cache-Control', 'no-store');
    }

    public function disconnect(Request $request): Response
    {
        $this->app->nox()->disconnect();
        $this->audit('nox.disconnected', 'settings');

        return $this->redirectWith('/admin/nox', 'success', $this->t('Nox is disconnected.'));
    }

    private function screen(?string $key): Response
    {
        return $this->page('admin/nox', [
            'connected' => $this->app->nox()->connected(),
            'since' => $this->app->settings()->string('nox.connected_at'),
            'key' => $key,
            'address' => rtrim($this->app->settings()->string('site.url', $this->app->request()->origin()), '/') . '/api/nox/v1',
        ]);
    }
}
