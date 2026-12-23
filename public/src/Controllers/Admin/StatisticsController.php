<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Statistics (content.view): visitors and views of the last 7, 30 or 90 days, the pages and the sites visitors came
 * from; people who may change settings turn counting off and on.
 */
final class StatisticsController extends Controller
{
    private const PERIODS = [7, 30, 90];

    public function index(Request $request): Response
    {
        $days = (int) $request->queryString('days', '30');
        $days = in_array($days, self::PERIODS, true) ? $days : 30;

        return $this->page('admin/statistics', [
            'days' => $days,
            'periods' => self::PERIODS,
            'summary' => $this->app->statistics()->summary($days, time()),
            'enabled' => $this->app->settings()->bool('stats.enabled', true),
            'manage' => $this->user()->can('settings.manage'),
        ]);
    }

    public function update(Request $request): Response
    {
        $enabled = $request->input('enabled') === '1';
        $this->app->settings()->set('stats.enabled', $enabled);
        $this->audit('stats.updated', 'settings', ['enabled' => $enabled]);

        return $this->redirectWith('/admin/statistics', 'success', $this->t('Settings saved.'));
    }
}
