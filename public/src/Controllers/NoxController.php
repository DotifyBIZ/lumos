<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers;

use Dotify\Lumos\App;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * The API Nox reads, each request signed (Nox::verify, route option "nox").
 *
 * GET /api/nox/v1/site: the site, its versions, theme and modules, and its health in figures.
 */
final class NoxController
{
    public function __construct(private readonly App $app)
    {
    }

    public function site(Request $request): Response
    {
        $settings = $this->app->settings();
        $theme = $this->app->theme();
        $manifest = json_decode((string) @file_get_contents($this->app->root . '/themes/' . $theme . '/theme.json'), true);
        $version = is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : '';

        return Response::json([
            'site' => [
                'name' => $settings->string('site.name', 'Lumos'),
                'url' => rtrim($settings->string('site.url', $this->app->request()->origin()), '/'),
                'languages' => $this->app->contentLocales(),
            ],
            'versions' => [
                'lumos' => App::VERSION,
                'php' => PHP_VERSION,
                'database' => (string) $this->app->db()->value('SELECT VERSION()'),
            ],
            'theme' => ['key' => $theme, 'version' => $version],
            'modules' => array_map(static fn (array $module): array => [
                'key' => $module['key'],
                'name' => $module['name'],
                'version' => $module['version'],
                'on' => $module['on'],
                'error' => $module['error'],
            ], $this->app->modules()->all()),
            'health' => (new HealthController($this->app))->figures(),
        ])->withHeader('Cache-Control', 'no-store');
    }
}
