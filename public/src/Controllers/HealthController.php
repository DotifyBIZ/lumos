<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers;

use Dotify\Lumos\App;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * GET /api/v1/health: public on purpose, so deploy pipelines and uptime
 * monitors can probe a site without a token. It says only whether the site
 * answers and reaches its database; details are on /api/v1/metrics.
 *
 * GET /api/v1/metrics: for monitoring, with an API token that has the metrics scope.
 */
final class HealthController
{
    public function __construct(private readonly App $app)
    {
    }

    public function show(Request $request): Response
    {
        try {
            $this->app->db()->value('SELECT 1');
        } catch (\PDOException $exception) {
            $this->app->log->error('Health check cannot reach the database', ['message' => $exception->getMessage()]);

            return Response::json(['status' => 'fail'], 503);
        }

        return Response::json(['status' => 'ok']);
    }

    public function metrics(Request $request): Response
    {
        return Response::json([
            'version' => App::VERSION,
            'php' => PHP_VERSION,
            'database_updates_pending' => count($this->app->pendingMigrations()),
        ]);
    }
}
