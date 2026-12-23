<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\SiteHealth;

/** The site's health on one screen (SiteHealth): the same checks Nox reads. */
final class HealthController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->page('admin/health', ['checks' => (new SiteHealth($this->app))->checks(time()), 'now' => time()]);
    }
}
