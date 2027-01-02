<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers;

use Dotify\Lumos\App;
use Dotify\Lumos\Consent;
use Dotify\Lumos\Auth\User;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Fields;
use Dotify\Lumos\Content\Forms;
use Dotify\Lumos\Content\Contact;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\Redirects;
use Dotify\Lumos\Content\Schema;
use Dotify\Lumos\Content\SiteStyle;
use Dotify\Lumos\Content\ThemeParts;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Spam;
use Dotify\Lumos\View;

/**
 * The public site. Entries in the default language live at the root
 * (/o-nas), the other languages below their code (/en/about-us). Pages are
 * drawn by the active theme, whose templates come before the core views.
 *
 * @phpstan-import-type Popup from \Dotify\Lumos\Content\ThemeParts
 * @phpstan-import-type Type from Types
 */
final class SiteController
{
    /** Posts on one page of a category's or a tag's archive. */
    public const PER_PAGE = 12;

    /** The header or footer the page editor is editing on this page; 0 when none is. */
    private int $editing = 0;

    /** The entry whose layout is being drawn, which its form blocks send to (form()). */
    private int $drawing = 0;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * A visitor's comment on a post, deliberately public: kept waiting for approval, then back to the post. The
     * form carries a signed token of when it was drawn, and a field people never fill in, so a form sent by a
     * script at once, or with that field filled, is not kept.
     */
    public function comment(Request $request): Response
    {
        $entry = $this->app->entries()->find((int) $request->input('entry'));
        if ($entry === null || !$this->commentsOpen($entry) || !$entry->isLive(Database::now()) || $this->shut($entry)) {
            throw HttpException::notFound();
        }
        $locales = $this->app->contentLocales();
        $home = $entry->locale === $locales[0] ? '' : '/' . $entry->locale;
        $back = fn (string $result): Response => Response::redirect(
            $this->app->url($home . $entry->path, ['comment' => $result]) . '#comments',
            303,
        );
        $user = $this->visitor();
        $member = $user === null ? $this->app->member() : null;
        if ($this->app->settings()->string('comments.who', 'everyone') === 'signed-in' && $user === null && $member === null) {
            throw HttpException::forbidden('Sign in to comment.');
        }
        $token = $this->app->crypto()->verify('comment', $request->input('token'));
        if ($request->input('website') !== '' || Spam::linked($request->input('name'), $request->input('body'))) {
            // Filled in by a script: it is told the comment is sent, and nothing is kept.
            return $back('sent');
        }
        $at = $token['at'] ?? null;
        if (($token['entry'] ?? null) !== $entry->id || !is_int($at) || time() - $at < 3) {
            return $back('expired');
        }
        if ($this->spam()->busy('comment', $request->ip())) {
            return $back('busy');
        }
        try {
            $name = $user->name ?? $member['name'] ?? $request->input('name');
            $email = $member['email'] ?? $request->input('email');
            $this->app->comments()->add($entry->id, $name, $email, $request->input('body'), $user?->id);
        } catch (ValidationException) {
            return $back('invalid');
        }
        $this->spam()->sent('comment', $request->ip());

        return $back('sent');
    }

    /** A visitor's answer to the cookie banner, sent by assets/consent.js: kept as the record of their consent. */
    public function consent(Request $request): Response
    {
        // One answer is a few requests; a network sending dozens in ten minutes is not a visitor.
        if ($this->spam()->busy('consent', $request->ip(), 20)) {
            return new Response('', 204);
        }
        $this->spam()->sent('consent', $request->ip());
        $this->app->consent()->record(
            $request->input('id'),
            (int) $request->input('v'),
            $request->input('s') === '1',
            $request->input('m') === '1',
            time(),
        );

        return new Response('', 204);
    }

    /** A page's view, sent by assets/stats.js once it is shown: counted, never answered with anything. */
    public function stats(Request $request): Response
    {
        // A network sends a page's view a few times a minute, not thousands: past that, nothing more is counted.
        if ($this->app->settings()->bool('stats.enabled', true) && !$this->spam()->busy('stats', $request->ip(), 100)) {
            $this->spam()->sent('stats', $request->ip());
            $this->app->statistics()->count(
                $this->countedPath($request->input('p')),
                $request->input('r'),
                $request->ip(),
                $request->userAgent(),
                $request->host,
                time(),
            );
        }

        return new Response('', 204);
    }

    /** What a view is counted under: the address of a live, public page, else one shared "not found" bucket. */
    private function countedPath(string $path): string
    {
        $path = (string) strtok($path, '?#');
        $locales = $this->app->contentLocales();
        $inside = $path;
        $locale = $locales[0];
        $segments = explode('/', $path, 3);
        if (in_array($segments[1] ?? '', array_slice($locales, 1), true)) {
            $locale = $segments[1];
            $inside = '/' . ($segments[2] ?? '');
        }
        if ($inside === '/') {
            return $path;
        }
        $entry = $this->app->entries()->findByPath($locale, $inside);
        $public = $entry !== null && !$entry->membersOnly && $entry->isLive(Database::now())
            && in_array($entry->type, $this->publicTypes(), true);

        return $public ? $path : Entries::NOT_FOUND;
    }

    /**
     * What a visitor sends through a form block: checked as the form asks, kept for the admin, and sent on to the
     * form's addresses. A field people never see stays empty, and the token says where and when the form was drawn.
     */
    public function form(Request $request): Response
    {
        $token = $this->app->crypto()->verify('form', $request->input('token'));
        $owner = $token['owner'] ?? null;
        $block = $token['block'] ?? null;
        $at = $token['at'] ?? null;
        $back = $token['back'] ?? null;
        if (!is_int($owner) || !is_string($block) || !is_int($at) || !is_string($back) || preg_match('#^/(?!/)#', $back) !== 1) {
            throw HttpException::notFound();
        }
        $entry = $this->app->entries()->find($owner);
        $form = $entry !== null && $entry->isLive(Database::now()) && !$this->shut($entry) ? Forms::in($entry->body, $block) : null;
        if ($entry === null || $form === null) {
            throw HttpException::notFound();
        }
        $answer = fn (string $result): Response => Response::redirect(
            $this->app->url($back, ['form' => $block . ':' . $result]) . '#form-' . $block,
            303,
        );
        if ($request->input('website') !== '') {
            // Filled in by a script: it is told the message is sent, and nothing is kept.
            return $answer('sent');
        }
        if (time() - $at < 3) {
            return $answer('expired');
        }
        if ($this->spam()->busy('form', $request->ip())) {
            return $answer('busy');
        }
        try {
            $answers = Forms::answers($form, $request->inputArray('f'));
        } catch (ValidationException) {
            return $answer('invalid');
        }
        if (Spam::linked(...array_column($answers, 'value'))) {
            // Link markup is not something people type into a form: a script is told it is sent.
            return $answer('sent');
        }
        $this->spam()->sent('form', $request->ip());
        $this->app->forms()->store($entry->id, $block, $form['name'], $entry->title, $answers);
        $this->tell($form, $entry, $back, $answers);

        return $form['redirect'] === '' ? $answer('sent') : Response::redirect($form['redirect'], 303);
    }

    /**
     * A page of the site's own, such as a visitor's account, in the theme's layout and the site's first language.
     * Never kept and never indexed.
     *
     * @param array<string, mixed> $data
     */
    public function themed(string $template, array $data, int $status = 200): Response
    {
        $locale = $this->app->contentLocales()[0];
        $this->app->setLocale($locale);

        return $this->render($template, $data, $locale, '/', $status)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        $path = '/' . ($params['path'] ?? '');
        if (preg_match('#^(/[A-Za-z0-9-]+)+/$#D', $path) === 1) {
            // Addresses from WordPress end in a slash: one address per page is better for search engines.
            // Only plain addresses move, so nothing decoded from the request can change where the redirect leads.
            $query = http_build_query($request->query);
            // An old address that has a redirect goes straight to its target: one hop, not two.
            [$locale, $inner] = Redirects::split($this->app->contentLocales(), $path);
            $redirect = $this->app->redirects()->find($locale, $inner);
            if ($redirect !== null && $this->app->entries()->findByPath($locale, $inner) === null) {
                $to = $this->leadsTo($redirect, Database::now());
                if ($to !== null) {
                    $this->app->redirects()->hit($redirect['id']);

                    return Response::redirect($to, 301);
                }
            }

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
        if ($home === '/' && ($path === '/sitemap.xml' || $path === '/robots.txt')) {
            return $path === '/robots.txt' ? $this->robots() : $this->sitemap();
        }
        // Decided before the entry is looked up, and only for someone with a session already: a visitor's
        // request starts no session, so the answer cannot tell a draft from an address that does not exist.
        // The page editor shows the page in a frame, with every part of the layout marked.
        $editor = $request->queryString('editor') === '1';
        $preview = ($editor || $request->queryString('preview') === '1')
            && isset($request->cookies[$this->app->session()->cookieName()])
            && $this->app->auth()->user()?->can('content.view') === true;
        $editor = $editor && $preview;
        // The page editor edits a header or footer on a page of the site: that part is what it marks, not the page.
        $part = $editor ? $this->app->themeParts()->of((int) $request->queryString('template', '0')) : null;
        $this->editing = $part === null ? 0 : (int) $request->queryString('template', '0');
        // A synced section is edited on a page of its own, between the header and the footer.
        if ($part !== null && $part['part'] === 'section') {
            $this->editing = 0;
            $section = $this->app->entries()->find((int) $request->queryString('template', '0'));

            return $this->render('page', ['entry' => $section], $locale, $locale === $locales[0] ? '/' : '/' . $locale, 200, true)
                ->withHeader('Cache-Control', 'no-store')
                ->withHeader('X-Robots-Tag', 'noindex');
        }
        $editor = $editor && $part === null;
        $now = Database::now();

        if ($path === '/' && isset($request->query['s'])) {
            // At the address WordPress searched at, so links and search engines' search boxes keep working.
            return $this->results($request, $locale, $home);
        }
        $front = $this->frontPage($locale);
        if ($path === '/') {
            $entry = $front;
            // Until a front page is chosen, every language's home welcomes the owner; after that, a language whose
            // front page has no translation has no home.
            if ($entry === null && ($locale === $locales[0] || $this->app->settings()->int('site.front_page') <= 0)) {
                return $this->render('welcome', [], $locale, $home);
            }
        } else {
            $entry = $this->app->entries()->findByPath($locale, $path);
            // Templates, and the entries of an internal content type, have no page of their own.
            if ($entry !== null && !in_array($entry->type, ['page', 'post'], true) && !($this->types()[$entry->type]['public'] ?? false)) {
                $entry = null;
            }
            if ($entry !== null && $entry->id === $front?->id && $entry->isLive($now)) {
                // Kept for an hour only: the front page can change, and browsers keep a 301 without one.
                return Response::redirect($this->app->url($home), 301)->withHeader('Cache-Control', 'max-age=3600');
            }
        }

        if ($entry === null) {
            // Below any page at that address.
            if (preg_match('#^/(category|tag)/([a-z0-9-]{1,100})$#D', $path, $match) === 1) {
                return $this->archive($request, $match[1], $match[2], $locale, $home);
            }
            foreach ($this->types() as $type) {
                if ($type['public'] && $path === '/' . $type['base']) {
                    return $this->entries($request, $type, $locale, $home);
                }
            }

            $edited = $editor ? (int) $request->queryString('template', '0') : 0;

            if ($path === '/feed') {
                return $this->feed($locale, $home);
            }
            // Nothing here: an old address may lead on.
            $redirect = $this->app->redirects()->find($locale, $path);
            $to = $redirect === null ? null : $this->leadsTo($redirect, $now);
            if ($redirect !== null && $to !== null) {
                $this->app->redirects()->hit($redirect['id']);

                return Response::redirect($to, 301);
            }
            if (!$editor) {
                $this->app->redirects()->missed($locale, $path);
            }

            return $this->notFound($request, $locale, $home, $edited);
        }
        $data = ['entry' => $entry, 'front' => $entry->id === $front?->id];
        if ($entry->type === 'post') {
            // The template editor shows its template, saved or not, on a post.
            $data['design'] = $this->design($locale, $editor ? (int) $request->queryString('template', '0') : 0);
        }
        if ($entry->isLive($now) && !$editor && $entry->membersOnly) {
            // For visitors signed in to an account, and the site's own people; anyone else is asked to sign in.
            if ($this->visitor() === null && $this->app->member() === null) {
                return Response::redirect($this->app->url('/account/sign-in', ['back' => $request->path]), 303)
                    ->withHeader('Cache-Control', 'no-store');
            }

            return $this->render('page', $data, $locale, $home)
                ->withHeader('Cache-Control', 'private, no-store')
                ->withHeader('X-Robots-Tag', 'noindex');
        }
        if ($entry->isLive($now) && !$editor) {
            return $this->render('page', $data, $locale, $home);
        }
        if ($preview) {
            return $this->render('page', $data, $locale, $home, 200, $editor || $this->editing > 0)
                ->withHeader('Cache-Control', 'no-store')
                ->withHeader('X-Robots-Tag', 'noindex');
        }

        return $this->notFound($request, $locale, $home);
    }

    /**
     * The page-not-found template once it is published, else the theme's page, for people; the core JSON error for
     * programs. The editor shows the template it edits, saved or not.
     */
    private function notFound(Request $request, string $locale, string $home, int $edited = 0): Response
    {
        if ($request->wantsJson()) {
            throw HttpException::notFound();
        }
        $entries = $this->app->entries();
        $asked = $edited > 0 ? $entries->find($edited) : null;
        if ($asked?->type === 'template' && $asked->path === Entries::NOT_FOUND) {
            return $this->render('page', ['entry' => $asked, 'missing' => true], $locale, $home, 200, true)
                ->withHeader('Cache-Control', 'no-store')
                ->withHeader('X-Robots-Tag', 'noindex');
        }
        foreach (array_unique([$locale, $this->app->contentLocales()[0]]) as $language) {
            $template = $entries->findByPath($language, Entries::NOT_FOUND);
            if ($template?->type === 'template' && $template->status === Entries::PUBLISHED) {
                return $this->render('page', ['entry' => $template, 'missing' => true], $locale, $home, 404);
            }
        }

        return $this->render('404', [], $locale, $home, 404);
    }

    /** A category's or a tag's live posts, newest first, a page at a time. */
    private function archive(Request $request, string $taxonomy, string $slug, string $locale, string $home): Response
    {
        $term = $this->app->terms()->find($taxonomy, $locale, $slug);
        $moved = $term === null ? $this->app->terms()->moved($taxonomy, $locale, $slug) : null;
        if ($moved !== null) {
            return Response::redirect($this->app->url(rtrim($home, '/') . '/' . $taxonomy . '/' . $moved['slug']), 301);
        }
        $page = $request->page();
        $offset = ($page - 1) * self::PER_PAGE;
        $posts = $term === null ? [] : $this->app->entries()->latest('post', $locale, self::PER_PAGE + 1, $term['id'], $offset);
        if ($term === null || ($posts === [] && $page > 1)) {
            return $this->notFound($request, $locale, $home);
        }

        return $this->render('archive', [
            'heading' => $term['name'],
            'kind' => $term['taxonomy'],
            'address' => $home . ($home === '/' ? '' : '/') . $term['taxonomy'] . '/' . $term['slug'],
            'posts' => array_slice($posts, 0, self::PER_PAGE),
            'page' => $page,
            'more' => count($posts) > self::PER_PAGE,
        ], $locale, $home);
    }

    /**
     * A public content type's live entries at its address, newest first, a page at a time, unless a page has that address.
     *
     * @param Type $type
     */
    private function entries(Request $request, array $type, string $locale, string $home): Response
    {
        $page = $request->page();
        $entries = $this->app->entries()->latest($type['key'], $locale, self::PER_PAGE + 1, null, ($page - 1) * self::PER_PAGE);
        if ($entries === [] && $page > 1) {
            return $this->notFound($request, $locale, $home);
        }

        return $this->render('archive', [
            'heading' => $type['plural'],
            'kind' => null,
            'address' => $home . ($home === '/' ? '' : '/') . $type['base'],
            'posts' => array_slice($entries, 0, self::PER_PAGE),
            'page' => $page,
            'more' => count($entries) > self::PER_PAGE,
        ], $locale, $home);
    }

    /**
     * Where a language switcher leads in each of the site's languages: to the entry's published version there, its
     * front page at its home, or else to that language's home page. Own says the entry has its version there.
     *
     * @return list<array{locale: string, url: string, own: bool}>
     */
    private function languages(?Entry $entry): array
    {
        $locales = $this->app->contentLocales();
        $versions = $entry === null ? [] : $this->app->entries()->translations($entry);
        $languages = [];
        foreach ($locales as $locale) {
            $home = $locale === $locales[0] ? '/' : '/' . $locale;
            $version = $versions[$locale] ?? null;
            $shown = $version !== null && $version->status === Entries::PUBLISHED
                && (in_array($version->type, ['page', 'post'], true) || ($this->types()[$version->type]['public'] ?? false));
            $url = !$shown || $version->id === $this->frontPage($locale)?->id ? $home : rtrim($home, '/') . $version->path;
            $languages[] = ['locale' => $locale, 'url' => $url, 'own' => $shown];
        }

        return $languages;
    }

    /**
     * The cookie banner: its look as CSS variables, allowed by their hash, its closed markup in a template, and its
     * script with what it needs to know: the question's version, where answers go, the tools to load and the site's own
     * code, by category (s or m).
     *
     * @param array<string, list<string>> $csp
     */
    private function banner(View $view, Consent $consent, string $home, array &$csp): string
    {
        $settings = $this->app->settings();
        $policy = $this->linked($settings->int('consent.page'), $home);
        $design = $consent->design();
        $css = Consent::css($design);
        $csp['style-src'][] = "'sha256-" . base64_encode(hash('sha256', $css, true)) . "'";
        $config = ['v' => $consent->version(), 'url' => $view->url('/consent'), 'tools' => $consent->tools(), 'code' => array_map(
            static fn (array $snippet): array => ['c' => $snippet['category'][0], 'p' => Consent::parts($snippet['code'])],
            $consent->snippets(),
        )];

        return '<link rel="stylesheet" href="' . $view->asset('assets/consent.css') . '"><style>' . $css . '</style>'
            . '<template id="l-consent">' . $view->insert('partials/consent', [
                'design' => $design,
                't' => $view->translator(),
                'policy' => $policy === null || $policy['path'] === '' ? '' : $view->url($policy['path']),
                'button' => $settings->bool('consent.button', true),
            ]) . '</template>'
            . '<script src="' . $view->asset('assets/consent.js') . '" data-config="'
            . $view->e((string) json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '" defer></script>';
    }

    /**
     * A published entry an entry field points to: its title, and its address when it has a page.
     *
     * @return array{title: string, path: string}|null
     */
    private function linked(int $id, string $home): ?array
    {
        $entry = $this->app->entries()->find($id);
        if ($entry === null || $entry->status !== Entries::PUBLISHED) {
            return null;
        }
        $page = in_array($entry->type, ['page', 'post'], true) || ($this->types()[$entry->type]['public'] ?? false);

        return ['title' => $entry->title, 'path' => $page ? rtrim($home, '/') . $entry->path : ''];
    }

    /** @return array<string, Type> */
    private function types(): array
    {
        return Types::all($this->app->settings());
    }

    /** @return list<string> the types whose entries have a page of their own: pages, posts and the public types */
    private function publicTypes(): array
    {
        return Types::public($this->app->settings());
    }

    /**
     * What a visitor searched the site for, best first, a page at a time, only of a type, in a category or from a
     * recent month or year when they choose; for a search box as they type, the first few as JSON. Search engines
     * index no results page.
     */
    private function results(Request $request, string $locale, string $home): Response
    {
        $query = mb_substr(trim($request->queryString('s')), 0, 200);
        $types = $this->publicTypes();
        $categories = $this->app->terms()->all('category', $locale);
        // A filter the site does not have is no filter.
        $pick = static fn (string $value, array $allowed): string => in_array($value, $allowed, true) ? $value : '';
        $chosen = [
            'type' => $pick($request->queryString('type'), $types),
            'category' => $pick($request->queryString('category'), array_column($categories, 'slug')),
            'period' => $pick($request->queryString('period'), ['month', 'year']),
        ];
        $only = array_filter([
            'type' => $chosen['type'],
            'category' => array_column($categories, 'id', 'slug')[$chosen['category']] ?? null,
            'since' => $chosen['period'] === '' ? '' : gmdate('Y-m-d H:i:s', time() - ($chosen['period'] === 'month' ? 30 : 365) * 86400),
        ], static fn (mixed $value): bool => $value !== '' && $value !== null);
        $found = $query === '' ? [] : $this->app->search()->site($query, $locale, $types, 240, $only);
        $entries = $this->app->entries();
        if ($request->queryString('suggest') === '1') {
            $prefix = $home === '/' ? '' : $home;
            $suggested = array_map(fn (array $card): array => [
                'title' => $card['title'],
                'url' => $this->app->url($prefix . $card['path']),
            ], $entries->cards(array_column(array_slice($found, 0, 6), 'id')));

            return Response::json($suggested)->withHeader('X-Robots-Tag', 'noindex');
        }
        $page = $request->page();
        if ($query !== '' && $page === 1) {
            $this->app->search()->searched($locale, $query, count($found));
        }

        $names = ['page' => $this->app->translator()->t('Pages'), 'post' => $this->app->translator()->t('Posts')];
        foreach ($this->types() as $key => $type) {
            $names[(string) $key] = $type['plural'];
        }

        return $this->render('search', [
            'query' => $query,
            'chosen' => $chosen,
            'types' => array_intersect_key($names, array_flip($types)),
            'categories' => array_column($categories, 'name', 'slug'),
            'total' => count($found),
            'posts' => $entries->cards(array_column(array_slice($found, ($page - 1) * self::PER_PAGE, self::PER_PAGE), 'id')),
            'page' => $page,
            'more' => count($found) > $page * self::PER_PAGE,
        ], $locale, $home)->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * Every address search engines may index, in every language: live pages, posts and public entries that are not
     * hidden from them, each language's front page at its home, public types' lists and the archives with posts.
     */
    private function sitemap(): Response
    {
        $site = rtrim($this->app->settings()->string('site.url', $this->app->request()->origin()), '/');
        $locales = $this->app->contentLocales();
        $home = static fn (string $locale): string => $locale === $locales[0] ? '' : '/' . $locale;
        $types = $this->publicTypes();
        $fronts = [];
        foreach ($locales as $locale) {
            $fronts[$locale] = $this->frontPage($locale)?->id;
        }
        $urls = [];
        foreach ($this->app->entries()->indexable($types) as $entry) {
            if (!in_array($entry['locale'], $locales, true)) {
                continue;
            }
            $front = $entry['id'] === $fronts[$entry['locale']];
            $path = $front ? ($home($entry['locale']) === '' ? '/' : $home($entry['locale'])) : $home($entry['locale']) . $entry['path'];
            $urls[$path] = substr($entry['updated_at'], 0, 10);
        }
        foreach ($locales as $locale) {
            foreach ($this->types() as $type) {
                $urls += $type['public'] ? [$home($locale) . '/' . $type['base'] => null] : [];
            }
        }
        foreach ($this->app->terms()->used() as $term) {
            if (in_array($term['locale'], $locales, true)) {
                $urls[$home($term['locale']) . '/' . $term['taxonomy'] . '/' . $term['slug']] = null;
            }
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as $path => $changed) {
            $xml .= '<url><loc>' . htmlspecialchars($site . $path, ENT_XML1) . '</loc>'
                . ($changed === null ? '' : '<lastmod>' . $changed . '</lastmod>') . "</url>\n";
        }

        return Response::text($xml . "</urlset>\n", 200, 'application/xml');
    }

    /** The rules robots.txt starts with until the admin sets others. */
    public const ROBOTS = "User-agent: *\nDisallow: /admin";

    /** The rules set in the admin, then where the sitemap is. */
    private function robots(): Response
    {
        $settings = $this->app->settings();
        $site = rtrim($settings->string('site.url', $this->app->request()->origin()), '/');
        $rules = trim($settings->string('seo.robots', self::ROBOTS));

        return Response::text(($rules === '' ? '' : $rules . "\n\n") . 'Sitemap: ' . $site . "/sitemap.xml\n", 200, 'text/plain');
    }

    /**
     * Where a redirect leads: the live entry it was made for, at its address now, or the address it was given.
     *
     * @param array{id: int, content_id: int|null, target: string} $redirect
     */
    private function leadsTo(array $redirect, string $now): ?string
    {
        if ($redirect['content_id'] === null) {
            return str_starts_with($redirect['target'], '/') ? $this->app->url($redirect['target']) : $redirect['target'];
        }
        $entry = $this->app->entries()->find($redirect['content_id']);
        $public = $entry !== null && (in_array($entry->type, ['page', 'post'], true) || ($this->types()[$entry->type]['public'] ?? false));
        if ($entry === null || !$public || !$entry->isLive($now)) {
            return null;
        }
        $locales = $this->app->contentLocales();
        $home = $entry->locale === $locales[0] ? '/' : '/' . $entry->locale;

        return $this->app->url($entry->id === $this->frontPage($entry->locale)?->id ? $home : rtrim($home, '/') . $entry->path);
    }

    /**
     * The message about a form's answers, to the form's addresses or else the site's contact address. Kept
     * already, so a message that cannot be sent is logged and the visitor still told it is sent.
     *
     * @param array{name: string, email: string, subject: string} $form
     * @param list<array{label: string, value: string, type: string}> $answers
     */
    private function tell(array $form, Entry $entry, string $back, array $answers): void
    {
        $settings = $this->app->settings();
        $to = $form['email'] !== '' ? $form['email'] : (Contact::all($settings)['email'] ?: $settings->string('mail.from'));
        if ($to === '') {
            return;
        }
        $site = $settings->string('site.name', 'Lumos');
        $text = '';
        $replyTo = '';
        foreach ($answers as $answer) {
            $text .= $answer['label'] . ":\n" . ($answer['value'] === '' ? '-' : $answer['value']) . "\n\n";
            $replyTo = $replyTo === '' && $answer['type'] === 'email' ? $answer['value'] : $replyTo;
        }
        $text .= "-- \n" . $entry->title . ', ' . rtrim($settings->string('site.url', $this->app->request()->origin()), '/') . $back . "\n";
        $subject = $form['subject'] !== ''
            ? $form['subject']
            : $this->app->translator()->t('New message from %s', $form['name'] !== '' ? $form['name'] : $site);
        foreach (explode(', ', $to) as $address) {
            try {
                $this->app->mailer()->send($address, $subject, $text, $replyTo);
            } catch (LumosException $exception) {
                $this->app->log->warning('A form\'s message was not sent.', ['to' => $address, 'error' => $exception->getMessage()]);
            }
        }
    }

    /** The newest posts in this language, for feed readers. */
    private function feed(string $locale, string $home): Response
    {
        $base = rtrim($this->app->settings()->string('site.url', $this->app->request()->origin()), '/') . ($home === '/' ? '' : $home);
        $xml = $this->app->view()->render('feed', [
            'title' => $this->app->settings()->string('site.name', 'Lumos'),
            'base' => $base,
            'locale' => $locale,
            'posts' => $this->app->entries()->latest('post', $locale, 20),
        ]);

        return Response::text($xml, 200, 'application/rss+xml');
    }

    /** The template posts are drawn with: the one asked for, or the published one of this language, else of the first. */
    private function design(string $locale, int $id): ?Entry
    {
        $entries = $this->app->entries();
        if ($id > 0) {
            $asked = $entries->find($id);

            return $asked?->type === 'template' ? $asked : null;
        }
        foreach (array_unique([$locale, $this->app->contentLocales()[0]]) as $language) {
            $template = $entries->findByPath($language, Entries::POST_TEMPLATE);
            if ($template?->type === 'template' && $template->status === Entries::PUBLISHED) {
                return $template;
            }
        }

        return null;
    }

    /** The front page in this language: the one chosen in the settings, or its translation. */
    /** Whether the post takes comments: the site's choice, then the post's own. */
    private function spam(): Spam
    {
        return new Spam($this->app->db(), $this->app->crypto(), $this->app->log);
    }

    /** A members-only entry, for someone who is neither a member signed in nor one of the site's own people. */
    private function shut(Entry $entry): bool
    {
        return $entry->membersOnly && $this->visitor() === null && $this->app->member() === null;
    }

    private function commentsOpen(Entry $entry): bool
    {
        return $entry->type === 'post' && $entry->comments && $this->app->settings()->bool('comments.enabled');
    }

    /** Someone signed in, for someone with a session already: a visitor's request starts none. */
    private function visitor(): ?User
    {
        $request = $this->app->request();

        return isset($request->cookies[$this->app->session()->cookieName()]) ? $this->app->auth()->user() : null;
    }

    /** A post's approved comments and the form for a new one, below its text. */
    private function comments(View $view, Entry $entry): string
    {
        $user = $this->visitor();
        $member = $user === null ? $this->app->member() : null;

        return $view->insert('partials/comments', [
            'entry' => $entry,
            'comments' => $this->app->comments()->shown($entry->id),
            'user' => $user,
            'member' => $member,
            'open' => $user !== null || $member !== null || $this->app->settings()->string('comments.who', 'everyone') !== 'signed-in',
            'token' => $this->app->crypto()->sign('comment', ['entry' => $entry->id, 'at' => time()], 86400),
            'result' => $this->app->request()->queryString('comment'),
        ]);
    }

    private function frontPage(string $locale): ?Entry
    {
        $id = $this->app->settings()->int('site.front_page');
        $front = $id > 0 ? $this->app->entries()->find($id) : null;

        return $front === null ? null : $this->app->entries()->translation($front, $locale);
    }

    /**
     * The header and footer built in the editor that show at this place, drawn, with their CSS and scripts added to the
     * head. In this language, else in the site's first; the part being edited instead of the one that would show.
     *
     * @param array{entry: Entry|null, front: bool, archive: bool, missing: bool} $place
     * @param array<string, list<string>>                                         $csp
     * @param array<string, true>                                                 $printed see Layout::render()
     * @return array<string, string>
     */
    private function parts(View $view, string $locale, array $place, string &$head, array &$csp, array &$printed): array
    {
        $themeParts = $this->app->themeParts();
        $editing = $this->editing > 0 ? $themeParts->of($this->editing) : null;
        $drawn = [];
        foreach (['header', 'footer'] as $part) {
            $id = $editing !== null && $editing['part'] === $part ? $this->editing : null;
            foreach (array_unique([$locale, $this->app->contentLocales()[0]]) as $language) {
                $id ??= $themeParts->pick($part, $language, $place);
            }
            $entry = $id === null ? null : $this->app->entries()->find($id);
            if ($entry === null) {
                continue;
            }
            $marked = $id === $this->editing;
            // The editor replaces the CSS of the part it edits as it changes, so that CSS stands on its own.
            $own = [];
            $this->drawing = $entry->id;
            $page = $marked ? Layout::render($entry->body, $view, true, $own) : Layout::render($entry->body, $view, false, $printed);
            $drawn[$part] = $marked ? '<div data-l-body>' . $page['html'] . '</div>' : $page['html'];
            if ($page['css'] !== '' || $marked) {
                $head .= '<style' . ($marked ? ' data-l-css' : '') . '>' . $page['css'] . '</style>';
                $csp['style-src'][] = "'sha256-" . base64_encode(hash('sha256', $page['css'], true)) . "'";
            }
            foreach ($page['scripts'] as $script) {
                $head .= '<script src="' . $view->asset($script) . '" defer></script>';
            }
        }
        $drawn['popups'] = $this->popups($view, $locale, $place, $editing, $head, $csp, $printed);

        return $drawn;
    }

    /**
     * The popups that show at this place, each a closed dialog that popup.js opens; the one being edited open, in the
     * page, marked for the editor.
     *
     * @param array{entry: Entry|null, front: bool, archive: bool, missing: bool}                                  $place
     * @param array{part: string, conditions: list<string>, settings: Popup}|null $editing the part being edited
     * @param array<string, list<string>>                                                                          $csp
     * @param array<string, true>                                                                                  $printed
     */
    private function popups(View $view, string $locale, array $place, ?array $editing, string &$head, array &$csp, array &$printed): string
    {
        $popups = $editing !== null && $editing['part'] === 'popup'
            ? [['id' => $this->editing, 'settings' => $editing['settings']]]
            : $this->app->themeParts()->popups($locale, $place);
        $html = '';
        $css = '';
        foreach ($popups as $popup) {
            $entry = $this->app->entries()->find($popup['id']);
            if ($entry === null) {
                continue;
            }
            $marked = $popup['id'] === $this->editing;
            $own = [];
            $this->drawing = $entry->id;
            $page = $marked ? Layout::render($entry->body, $view, true, $own) : Layout::render($entry->body, $view, false, $printed);
            $body = $marked ? '<div data-l-body>' . $page['html'] . '</div>' : $page['html'];
            $settings = $popup['settings'];
            $class = 'l-popup l-popup--' . $settings['place'] . ($settings['full'] ? ' l-popup--full' : '')
                . ($marked ? ' l-popup--editing' : '');
            $html .= '<dialog class="' . $class . '"' . ($marked ? ' open' : '') . ' id="popup-' . $entry->id . '" aria-label="'
                . $view->e($entry->title) . '" data-l-popup="' . $view->e(json_encode($settings, JSON_THROW_ON_ERROR)) . '">'
                . ($settings['close'] ? '<button class="l-popup__close" type="button" data-l-popup-close aria-label="'
                . $view->e($view->t('Close')) . '">'
                . '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">'
                . '<path d="M6 18 18 6M6 6l12 12"/></svg></button>' : '') . $body . '</dialog>';
            // A popup wider than the screen fills it edge to edge, square, as Elementor's did.
            $id = '#popup-' . $entry->id;
            $css .= ($marked ? '' : $page['css']) . ($settings['full'] ? $id . '{width:100%}'
                : $id . '{width:min(' . $settings['width'] . 'px,100%)}@media(max-width:' . $settings['width'] . 'px){'
                . $id . '{max-height:100%;border-radius:0}}');
            if ($marked) {
                $head .= '<style data-l-css>' . $page['css'] . '</style>';
                $csp['style-src'][] = "'sha256-" . base64_encode(hash('sha256', $page['css'], true)) . "'";
            }
            foreach ($page['scripts'] as $script) {
                $head .= '<script src="' . $view->asset($script) . '" defer></script>';
            }
        }
        if ($html === '') {
            return '';
        }
        $css = Layout::baseCss('popup') . $css;
        $head .= '<style>' . $css . '</style><script src="' . $view->asset('assets/blocks/popup.js') . '" defer></script>';
        $csp['style-src'][] = "'sha256-" . base64_encode(hash('sha256', $css, true)) . "'";

        return $html;
    }

    /**
     * What search engines and link previews read of an entry: its own search settings, or else its title, excerpt and
     * featured image; its address (null: not public, as in a preview) and whether it may be indexed.
     */
    /**
     * The title search engines and shared links show, where it differs from the entry's: its search title, or on the
     * front page the site's name, as WordPress titles it, not the page's name such as "Home".
     */
    private function searchTitle(Entry $entry): ?string
    {
        $title = $entry->seo['title'] ?? null;
        if ($title === null && $entry->id === $this->frontPage($entry->locale)?->id) {
            return $this->app->settings()->string('site.name', 'Lumos');
        }

        return $title;
    }

    private function meta(View $view, Entry $entry, ?string $url, string $site): string
    {
        $seo = $entry->seo;
        $description = $seo['description'] ?? $entry->excerpt;
        $imageId = $seo['image'] ?? $entry->imageId;
        $image = $imageId === null ? null : $this->app->media()->image($imageId);
        $tags = [
            'og:type' => $entry->type === 'post' ? 'article' : 'website',
            'og:title' => $this->searchTitle($entry) ?? $entry->title,
            'og:site_name' => $this->app->settings()->string('site.name', 'Lumos'),
            'og:url' => $url,
            'og:description' => $description,
            'og:image' => $image === null ? null : $site . $image['src'],
            'og:image:width' => $image === null || $image['width'] === null ? null : (string) $image['width'],
            'og:image:height' => $image === null || $image['height'] === null ? null : (string) $image['height'],
            'twitter:card' => $image === null ? 'summary' : 'summary_large_image',
        ];
        $html = $description === '' ? '' : '<meta name="description" content="' . $view->e($description) . '">';
        $html .= ($seo['noindex'] ?? false) ? '<meta name="robots" content="noindex">' : '';
        $html .= $url === null ? '' : '<link rel="canonical" href="' . $view->e($url) . '">';
        foreach ($tags as $key => $value) {
            if ($value !== null && $value !== '') {
                $attribute = str_starts_with($key, 'og:') ? 'property' : 'name';
                $html .= '<meta ' . $attribute . '="' . $key . '" content="' . $view->e($value) . '">';
            }
        }

        return $html;
    }

    /**
     * The schema.org data of a page (Schema): the site and who runs it, and for a public entry its article and trail.
     */
    private function schema(?Entry $entry, ?string $url, string $site, string $locale, string $home): string
    {
        $settings = $this->app->settings();
        $absolute = function (?int $id) use ($site): ?string {
            $image = $id === null || $id <= 0 ? null : $this->app->media()->image($id);

            return $image === null ? null : $site . $image['src'];
        };
        $name = $settings->string('site.name', 'Lumos');
        $page = null;
        if ($entry !== null && $url !== null) {
            $start = $site . ($home === '/' ? '/' : $home);
            // The live pages it sits under, nearest last.
            $trail = [['name' => $entry->title, 'url' => $url]];
            for ($parent = $entry->parentId, $depth = 0; $parent !== null && $depth < 20; $depth++) {
                $above = $this->app->entries()->find($parent);
                if ($above === null || !$above->isLive(Database::now()) || $above->id === $this->frontPage($locale)?->id) {
                    break;
                }
                array_unshift($trail, ['name' => $above->title, 'url' => $site . rtrim($home, '/') . $above->path]);
                $parent = $above->parentId;
            }
            $page = [
                'url' => $url,
                'title' => $this->searchTitle($entry) ?? $entry->title,
                'description' => $entry->seo['description'] ?? $entry->excerpt,
                'image' => $absolute($entry->seo['image'] ?? $entry->imageId),
                'post' => $entry->type === 'post',
                'published' => $entry->publishedAt,
                'modified' => $entry->updatedAt,
                'author' => $entry->authorName !== '' || $entry->authorId === null
                    ? $entry->authorName : (string) $this->app->users()->find($entry->authorId)?->name,
                'trail' => $url === $start ? [] : [['name' => $name, 'url' => $start], ...$trail],
            ];
        }

        return Schema::script([
            'url' => $site,
            'name' => $name,
            'locale' => $locale,
            'kind' => $settings->string('seo.schema', 'organization'),
            'logo' => $absolute($settings->int('site.logo')),
            'contact' => Contact::all($settings),
        ], $page);
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data, string $locale, string $home, int $status = 200, bool $editor = false): Response
    {
        $theme = $this->app->theme();
        $view = $this->app->view([$this->app->root . '/themes/' . $theme]);
        $view->share('theme', $theme);
        $view->share('locale', $locale);
        $view->share('home', $home);
        $languages = $this->languages(($data['entry'] ?? null) instanceof Entry ? $data['entry'] : null);
        $view->share('languages', $languages);
        $view->share('siteName', $this->app->settings()->string('site.name', 'Lumos'));
        $view->share('youtube', $this->app->settings()->bool('privacy.youtube'));
        $view->share('sections', fn (int $id): ?array => $this->app->themeParts()->section($id));
        // A form block's token: which entry's layout holds it, the page it is on, and when it was drawn (form()).
        $view->share('formSign', fn (string $block): string => $this->app->crypto()->sign('form', [
            'owner' => $this->drawing, 'block' => $block, 'at' => time(), 'back' => $this->app->request()->path,
        ], 86400));
        $sent = explode(':', $this->app->request()->queryString('form'), 2);
        $view->share('formResult', count($sent) === 2 ? ['block' => $sent[0], 'result' => $sent[1]] : null);
        // The theme's places and the site's own menus, which a menu block may show. Results are at the home's address
        // but are not the home page.
        $locations = $this->app->menus()->all($this->app->root . '/themes/' . $theme, $locale);
        $view->share('menus', $this->app->menus()->trees(
            $locations,
            $locale,
            $home === '/' ? '' : $home,
            $this->frontPage($locale)?->id,
            $template === 'search' ? '' : $view->url($this->app->request()->path),
            $view->url(...),
        ));
        $head = '<link rel="alternate" type="application/rss+xml" href="' . $view->url(rtrim($home, '/') . '/feed') . '">';
        if (!$editor && $this->app->settings()->bool('stats.enabled', true)) {
            $head .= '<script src="' . $view->asset('assets/stats.js') . '" data-url="' . $view->url('/stats') . '" defer></script>';
        }
        $csp = [];
        $consent = $this->app->consent();
        if (!$editor && $consent->used()) {
            $csp = $consent->csp();
            $head .= $this->banner($view, $consent, $home, $csp);
        }
        // Search engines learn the entry's versions in other languages, each linking all the others and itself.
        $own = array_filter($languages, static fn (array $language): bool => $language['own']);
        $site = rtrim($this->app->settings()->string('site.url', $this->app->request()->origin()), '/');
        if (count($own) > 1) {
            foreach ($own as $language) {
                $head .= '<link rel="alternate" hreflang="' . $view->e($language['locale'])
                    . '" href="' . $view->e($site . $language['url']) . '">';
            }
        }
        $entry = ($data['entry'] ?? null) instanceof Entry ? $data['entry'] : null;
        $url = null;
        if ($entry !== null) {
            $here = array_values(array_filter($own, static fn (array $language): bool => $language['locale'] === $entry->locale));
            $url = $here === [] ? null : $site . $here[0]['url'];
            $head .= $this->meta($view, $entry, $url, $site);
            // The theme shows the search title as the page's whole title.
            $view->share('documentTitle', $this->searchTitle($entry));
        }
        $head .= $this->schema($url === null ? null : $entry, $url, $site, $locale, $home);
        // The brand's colours, its own fonts, which the browser downloads only where a page uses them, and its style.
        $brand = $this->app->palette()->css() . $this->app->fonts()->css(rtrim($view->url('/uploads'), '/'))
            . SiteStyle::css($this->app->settings()->get(SiteStyle::SETTING));
        if ($brand !== '') {
            $head .= '<style>' . $brand . '</style>';
            $csp['style-src'][] = "'sha256-" . base64_encode(hash('sha256', $brand, true)) . "'";
        }
        $icon = $this->app->settings()->int('site.favicon');
        $image = $icon > 0 ? $this->app->media()->image($icon) : null;
        if ($image !== null) {
            $head .= '<link rel="icon" href="' . $view->e($view->url($image['src'])) . '">';
        }
        $page = null;
        $printed = [];
        if (($data['entry'] ?? null) instanceof Entry) {
            // How the theme frames the entry: in its column, full width, or without its header and footer.
            $view->share('frame', $data['entry']->frame);
            $design = $data['design'] ?? null;
            $text = null;
            $placed = false;
            if ($design instanceof Entry) {
                // The post template draws the post: its post blocks show the post the view shares.
                $view->share('post', $data['entry']);
                // A post built as a layout (one that came in from Elementor) is drawn whole where the post-content block
                // stands, its CSS in a style of its own so the editor's replacing the template's CSS leaves it.
                if (Layout::onlyText($data['entry']->body) === null) {
                    $this->drawing = $data['entry']->id;
                    $own = Layout::render($data['entry']->body, $view, false, $printed);
                    $view->share('postBody', $own['html']);
                    if ($own['css'] !== '') {
                        $head .= '<style>' . $own['css'] . '</style>';
                        $csp['style-src'][] = "'sha256-" . base64_encode(hash('sha256', $own['css'], true)) . "'";
                    }
                    foreach ($own['scripts'] as $script) {
                        $head .= '<script src="' . $view->asset($script) . '" defer></script>';
                    }
                }
                // Its comments block draws the comments where the template puts it, and they are not drawn below the text too.
                $entry = $data['entry'];
                $view->share('comments', function () use ($view, $entry, &$placed, $editor): string {
                    // The editor shows where they will be, not the comments.
                    if ($editor && $this->editing === 0) {
                        return '<p class="l-comments__title">' . $view->e($view->t('Comments')) . '</p>';
                    }
                    if (!$this->commentsOpen($entry)) {
                        return '';
                    }
                    $placed = true;

                    return $this->comments($view, $entry);
                });
                $template = 'post-template';
            } elseif ($data['entry']->type !== 'page') {
                // A theme draws posts, and other types' entries, with its own template if it has one.
                $template = $view->exists('post') ? 'post' : $template;
                $data['image'] = $data['entry']->imageId === null ? null : $this->app->media()->image($data['entry']->imageId);
                $data['terms'] = $this->app->terms()->of($data['entry']->id);
                $data['fields'] = Fields::shown(
                    $this->types()[$data['entry']->type]['fields'] ?? [],
                    $data['entry']->fields,
                    fn (int $id): ?array => $this->app->media()->find($id),
                    fn (int $id): ?array => $this->linked($id, $home),
                );
                $text = Layout::onlyText($data['entry']->body);
            }
            $layout = $design instanceof Entry ? $design->body : $data['entry']->body;
            $marked = $editor && $this->editing === 0;
            $this->drawing = $design instanceof Entry ? $design->id : $data['entry']->id;
            $page = $text === null ? Layout::render($layout, $view, $marked, $printed) : ['html' => $text, 'css' => '', 'scripts' => []];
            // The editor finds the layout and its CSS by these attributes, and replaces both as the page changes.
            $data['body'] = $marked ? '<div data-l-body>' . $page['html'] . '</div>' : $page['html'];
            if (!$marked && $this->commentsOpen($data['entry'])) {
                $data['body'] .= $placed ? '' : $this->comments($view, $data['entry']);
                $page['css'] .= Layout::baseCss('comments');
            }
        } elseif ($template === 'archive' || $template === 'search') {
            // Its cards are the posts block's.
            $page = ['html' => '', 'css' => Layout::baseCss('posts'), 'scripts' => []];
            $printed['posts'] = true;
        } elseif ($template === 'account') {
            // Its fields are the form block's.
            $page = ['html' => '', 'css' => Layout::baseCss('form'), 'scripts' => []];
            $printed['form'] = true;
        }
        if ($page !== null) {
            if ($page['css'] !== '') {
                // Allowed by its hash: the policy still refuses every other inline style.
                $head .= '<style' . ($editor && $this->editing === 0 ? ' data-l-css' : '') . '>' . $page['css'] . '</style>';
                $csp['style-src'][] = "'sha256-" . base64_encode(hash('sha256', $page['css'], true)) . "'";
            }
            foreach ($page['scripts'] as $script) {
                $head .= '<script src="' . $view->asset($script) . '" defer></script>';
            }
        }
        $view->share('parts', $this->parts($view, $locale, [
            'entry' => ($data['entry'] ?? null) instanceof Entry ? $data['entry'] : null,
            'front' => ($data['front'] ?? false) === true || $template === 'welcome',
            'archive' => $template === 'archive',
            'missing' => $template === '404' || ($data['missing'] ?? false) === true,
        ], $head, $csp, $printed));
        $view->share('head', $head);
        $response = Response::html($view->render($template, $data), $status);
        $response->csp = $csp;

        return $response;
    }
}
