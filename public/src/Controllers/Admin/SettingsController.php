<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Translator;

/**
 * The site's settings: its name, languages, front page, theme and time zone.
 * The first language is the main one, with addresses that have no prefix; the
 * others start with their code. A language that still has content cannot be
 * removed, and a new prefix cannot hide a page that already has that address.
 */
final class SettingsController extends Controller
{
    public function edit(): Response
    {
        return $this->form([], []);
    }

    public function update(Request $request): Response
    {
        $name = trim($request->input('site_name'));
        $timezone = $request->input('timezone');
        $theme = $request->input('theme');
        $frontId = (int) $request->input('front_page');
        $locales = array_values(array_unique(preg_split('/[\s,]+/', $request->input('languages'), -1, PREG_SPLIT_NO_EMPTY) ?: []));

        $errors = [];
        if ($name === '' || mb_strlen($name) > 190) {
            $errors['site_name'] = $this->t('Enter the site name, at most 190 characters.');
        }
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $errors['timezone'] = $this->t('Choose a time zone from the list.');
        }
        if (!in_array($theme, $this->themes(), true)) {
            $errors['theme'] = $this->t('Choose a theme from the list.');
        }
        $front = $frontId > 0 ? $this->app->entries()->find($frontId) : null;
        if ($frontId > 0 && $front?->type !== 'page') {
            $errors['front_page'] = $this->t('Choose a page from the list.');
        }
        $language = $this->languageError($locales);
        if ($language !== null) {
            $errors['languages'] = $language;
        }
        if ($errors !== []) {
            return $this->form($errors, $request->body, 422);
        }

        $settings = $this->app->settings();
        $settings->set('site.name', $name);
        $settings->set('content.locales', $locales);
        $settings->set('site.front_page', $frontId > 0 ? $frontId : null);
        $settings->set('site.theme', $theme);
        $settings->set('site.timezone', $timezone);
        $this->audit('settings.updated', 'settings', ['languages' => implode(', ', $locales), 'front_page' => $frontId, 'theme' => $theme]);

        return $this->redirectWith('/admin/settings', 'success', $this->t('Settings saved.'));
    }

    /**
     * @param array<string, string> $errors already translated
     * @param array<string, mixed>  $old
     */
    private function form(array $errors, array $old, int $status = 200): Response
    {
        $settings = $this->app->settings();
        $locales = $this->app->contentLocales();

        return $this->page('admin/settings', [
            'errors' => $errors,
            'values' => [
                'site_name' => $settings->string('site.name'),
                'languages' => implode(', ', $locales),
                'front_page' => (string) $settings->int('site.front_page'),
                'theme' => $this->app->theme(),
                'timezone' => $settings->string('site.timezone', 'UTC'),
            ],
            'old' => $old,
            'pages' => array_values(array_filter(
                $this->app->entries()->listing('page'),
                static fn (array $page): bool => $page['locale'] === $locales[0],
            )),
            'themes' => $this->themes(),
            'timezones' => \DateTimeZone::listIdentifiers(),
        ], $status);
    }

    /**
     * Why these languages cannot be saved, translated, or null if they can.
     *
     * @param list<string> $locales
     */
    private function languageError(array $locales): ?string
    {
        if ($locales === [] || count($locales) > 20) {
            return $this->t('Enter between 1 and 20 language codes, such as pl or en, separated by commas.');
        }
        foreach ($locales as $locale) {
            if (!Translator::isLocaleCode($locale) || in_array($locale, Entries::RESERVED, true)) {
                return $this->t('%s is not a language code. Use codes such as pl or en.', $locale);
            }
        }
        foreach (array_keys($this->app->entries()->locales()) as $locale) {
            if (!in_array($locale, $locales, true)) {
                return $this->t('%s still has content. Delete it before you remove the language.', strtoupper($locale));
            }
        }
        foreach (array_slice($locales, 1) as $prefix) {
            if ($this->app->entries()->findByPath($locales[0], '/' . $prefix) !== null) {
                return $this->t('The page at /%s would be hidden behind the language. Change its address first.', $prefix);
            }
        }

        return null;
    }

    /** @return list<string> the folders in themes/ that App::theme() accepts */
    private function themes(): array
    {
        $themes = [];
        foreach (scandir($this->app->root . '/themes') ?: [] as $name) {
            if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) === 1 && is_dir($this->app->root . '/themes/' . $name)) {
                $themes[] = $name;
            }
        }

        return $themes;
    }
}
