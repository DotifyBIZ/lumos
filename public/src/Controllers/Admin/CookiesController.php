<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Consent;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Cookies (settings.manage): the outside tools the site loads after consent, the banner's words and policy page,
 * asking everyone again, and the record of what visitors allowed.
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
        $title = trim($request->input('title'));
        $text = trim($request->input('text'));
        $page = (int) $request->input('page');
        if (mb_strlen($title) > 120) {
            $errors['title'] = $this->t('Use at most 120 characters.');
        }
        if (mb_strlen($text) > 600) {
            $errors['text'] = $this->t('Use at most 600 characters.');
        }
        if ($page !== 0 && !in_array($page, array_column($this->pages(), 'id'), true)) {
            $errors['page'] = $this->t('Choose a published page.');
        }
        if ($errors !== []) {
            return $this->form($errors, $request->body, 422);
        }
        $settings = $this->app->settings();
        $this->app->consent()->save($tools);
        $settings->set('consent.title', $title);
        $settings->set('consent.text', $text);
        $settings->set('consent.page', $page);
        $settings->set('consent.button', $request->input('button') === '1');
        $this->audit('consent.updated', 'settings', ['tools' => implode(', ', array_keys(array_filter($tools)))]);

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
            'title' => $settings->string('consent.title'),
            'text' => $settings->string('consent.text'),
            'page' => (string) $settings->int('consent.page'),
            'button' => $settings->bool('consent.button', true) ? '1' : '',
        ];
        foreach ($values as $key => $value) {
            $values[$key] = $old === [] ? $value : (is_string($old[$key] ?? null) ? $old[$key] : '');
        }

        return $this->page('admin/cookies', [
            'values' => $values,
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
