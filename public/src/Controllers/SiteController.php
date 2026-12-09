<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Blocks;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * The public site. Entries in the default language live at the root
 * (/o-nas), the other languages below their code (/en/about-us). Pages are
 * drawn by the active theme, whose templates come before the core views.
 */
final class SiteController
{
    public function __construct(private readonly App $app)
    {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        $path = '/' . ($params['path'] ?? '');
        if ($path !== '/' && str_ends_with($path, '/')) {
            // Addresses from WordPress end in a slash: one address per page is better for search engines.
            $query = http_build_query($request->query);

            return Response::redirect($this->app->url(rtrim($path, '/')) . ($query === '' ? '' : '?' . $query), 301);
        }

        $locales = $this->app->contentLocales();
        $locale = $locales[0];
        $segments = explode('/', $path, 3);
        if (in_array($segments[1], array_slice($locales, 1), true)) {
            $locale = $segments[1];
            $path = '/' . ($segments[2] ?? '');
        }
        $this->app->setLocale($locale);
        $home = $locale === $locales[0] ? '/' : '/' . $locale;

        $front = $this->frontPage($locale);
        if ($path === '/') {
            $entry = $front;
            if ($entry === null && $locale === $locales[0]) {
                return $this->render('welcome', [], $locale, $home);
            }
        } else {
            $entry = $this->app->entries()->findByPath($locale, $path);
            if ($entry !== null && $entry->id === $front?->id) {
                return Response::redirect($this->app->url($home), 301);
            }
        }

        if ($entry === null) {
            return $this->notFound($request, $locale, $home);
        }
        if ($entry->isLive(Database::now())) {
            return $this->render('page', ['entry' => $entry], $locale, $home);
        }
        if ($request->queryString('preview') === '1' && $this->app->auth()->user()?->can('content.view') === true) {
            return $this->render('page', ['entry' => $entry], $locale, $home)
                ->withHeader('Cache-Control', 'no-store')
                ->withHeader('X-Robots-Tag', 'noindex');
        }

        return $this->notFound($request, $locale, $home);
    }

    /** The theme's page for people; the core JSON error for programs. */
    private function notFound(Request $request, string $locale, string $home): Response
    {
        if ($request->wantsJson()) {
            throw HttpException::notFound();
        }

        return $this->render('404', [], $locale, $home, 404);
    }

    /** The front page in this language: the one chosen in the settings, or its translation. */
    private function frontPage(string $locale): ?Entry
    {
        $id = $this->app->settings()->int('site.front_page');
        $front = $id > 0 ? $this->app->entries()->find($id) : null;

        return $front === null ? null : $this->app->entries()->translation($front, $locale);
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data, string $locale, string $home, int $status = 200): Response
    {
        $theme = $this->app->theme();
        $view = $this->app->view([$this->app->root . '/themes/' . $theme]);
        $view->share('theme', $theme);
        $view->share('locale', $locale);
        $view->share('home', $home);
        $view->share('siteName', $this->app->settings()->string('site.name', 'Lumos'));
        if (($data['entry'] ?? null) instanceof Entry) {
            $data['body'] = Blocks::render($data['entry']->blocks, $view);
        }

        return Response::html($view->render($template, $data), $status);
    }
}
