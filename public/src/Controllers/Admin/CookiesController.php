<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Consent;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Translator;

/**
 * Cookies (settings.manage): the outside tools the site loads after consent, the banner's look, words and policy
 * page with a preview in each of the site's languages, asking everyone again, and the record of what visitors allowed.
 * The site's own code for other tools is shown and saved only for someone who may also add raw HTML (content.html).
 */
final class CookiesController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->form([], []);
    }

    public function update(Request $request): Response
    {
        [$tools, $errors] = Consent::check($request->body, $this->app->translator());
        $consent = $this->app->consent();
        [$design, $wrong] = $consent->checkDesign($request->body);
        $errors += array_map(fn (string $message): string => $this->t($message), $wrong);
        $snippets = null;
        if ($this->user()->can('content.html')) {
            $rows = is_array($request->body['code'] ?? null) ? $request->body['code'] : [];
            [$snippets, $wrong] = Consent::checkSnippets($rows, $this->app->translator());
            $errors += $wrong;
        }
        $page = (int) $request->input('page');
        if ($page !== 0 && !in_array($page, array_column($this->pages(), 'id'), true)) {
            $errors['page'] = $this->t('Choose a published page.');
        }
        if ($errors !== []) {
            return $this->form($errors, $request->body, 422);
        }
        $settings = $this->app->settings();
        $consent->save($tools);
        if ($snippets !== null) {
            $consent->saveSnippets($snippets);
        }
        $settings->set('consent.design', $design);
        $settings->set('consent.page', $page);
        $settings->set('consent.button', $request->input('button') === '1');
        $this->audit('consent.updated', 'settings', [
            'tools' => implode(', ', array_keys(array_filter($tools))),
            'code' => implode(', ', array_column($snippets ?? $consent->snippets(), 'name')),
        ]);

        return $this->redirectWith('/admin/cookies', 'success', $this->t('Settings saved.'));
    }

    public function again(Request $request): Response
    {
        $this->app->consent()->askAgain();
        $this->audit('consent.again', 'settings');

        return $this->redirectWith('/admin/cookies', 'success', $this->t('Every visitor will be asked again.'));
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, mixed>  $old
     */
    private function form(array $errors, array $old, int $status = 200): Response
    {
        $consent = $this->app->consent();
        $settings = $this->app->settings();
        $values = $consent->tools() + [
            'page' => (string) $settings->int('consent.page'),
            'button' => $settings->bool('consent.button', true) ? '1' : '',
        ];
        foreach ($values as $key => $value) {
            $values[$key] = $old === [] ? $value : (is_string($old[$key] ?? null) ? $old[$key] : '');
        }
        // What was sent, as far as it holds, so the preview shows what the owner tried.
        $design = $old === [] ? $consent->design() : $consent->checkDesign($old)[0];
        $fonts = $this->app->fonts();
        $uploads = rtrim($this->app->view()->url('/uploads'), '/');
        // The theme's stylesheet under the preview, for its type and page colours.
        $theme = 'themes/' . $this->app->theme() . '/assets/theme.css';
        $languages = [];
        foreach ($this->app->contentLocales() as $locale) {
            $languages[$locale] = new Translator($locale, $this->app->languageDirectories());
        }

        // The site's own code as saved and a row for one more, or the rows as they were sent.
        $code = [];
        if ($old === []) {
            foreach ($consent->snippets() as $snippet) {
                $code[] = ['addresses' => implode("\n", $snippet['addresses'])] + $snippet + ['remove' => ''];
            }
            if (count($code) < Consent::MAX_SNIPPETS) {
                $code[] = ['name' => '', 'category' => 'marketing', 'code' => '', 'addresses' => '', 'remove' => ''];
            }
        } else {
            foreach (is_array($old['code'] ?? null) ? array_values($old['code']) : [] as $row) {
                $row = is_array($row) ? $row : [];
                $code[] = array_map(
                    static fn (string $key): string => is_string($row[$key] ?? null) ? $row[$key] : '',
                    ['name' => 'name', 'category' => 'category', 'code' => 'code', 'addresses' => 'addresses', 'remove' => 'remove'],
                );
            }
        }

        return $this->page('admin/cookies', [
            'values' => $values,
            'code' => $this->user()->can('content.html') ? $code : null,
            'design' => $design,
            'low' => Consent::lowContrast($design),
            'themeCss' => is_file($this->app->root . '/' . $theme) ? $theme : '',
            'languages' => $languages,
            'fonts' => array_map(static fn (array $font): array => [
                'family' => $font['family'],
                'faces' => array_map(static fn (array $face): array => [
                    'style' => $face['style'], 'weight' => $face['weight'], 'range' => $face['range'],
                    'src' => $uploads . '/' . $face['file'],
                ], $font['faces']),
            ], $fonts->all()),
            'errors' => $errors,
            'pages' => $this->pages(),
            'version' => $consent->version(),
            'totals' => $consent->totals(time() - 30 * 86400),
            'recent' => $consent->recent(20),
        ], $status);
    }

    /** @return list<array{id: int, title: string}> */
    private function pages(): array
    {
        $locale = $this->app->contentLocales()[0];
        $pages = [];
        foreach ($this->app->entries()->listing('page') as $page) {
            if ($page['locale'] === $locale && $page['status'] === Entries::PUBLISHED) {
                $pages[] = ['id' => (int) $page['id'], 'title' => (string) $page['title']];
            }
        }

        return $pages;
    }
}
