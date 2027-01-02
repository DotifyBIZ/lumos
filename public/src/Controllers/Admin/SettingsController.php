<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Contact;
use Dotify\Lumos\Content\Schema;
use Dotify\Lumos\Controllers\SiteController;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Media\Media;
use Dotify\Lumos\Translator;

/**
 * The site's settings: its name, logo, languages, front page, theme and time zone,
 * and its company and contact details (Contact).
 * The first language is the main one, with addresses that have no prefix; the
 * others start with their code. A language that still has content cannot be
 * removed, and a new prefix cannot hide a page that already has that address.
 * The front page is a published page, kept in the main language's version.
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
        $tagline = trim($request->input('tagline'));
        $beside = $request->input('header_name') === '1';
        $search = $request->input('header_search') === '1';
        $timezone = $request->input('timezone');
        $theme = $request->input('theme');
        $frontId = (int) $request->input('front_page');
        $logo = (int) $request->input('logo');
        $youtube = $request->input('youtube') === '1';
        $review = $request->input('review') === '1';
        $comments = $request->input('comments') === '1';
        $oneAddress = $request->input('one_address') === '1';
        $largest = trim($request->input('largest_mb'));
        $who = $request->input('comments_who') === 'signed-in' ? 'signed-in' : 'everyone';
        $schema = array_key_exists($request->input('schema'), Schema::KINDS) ? $request->input('schema') : 'none';
        $robots = trim(str_replace("\r\n", "\n", $request->input('robots')));
        // One select per language in the form; a comma-separated string is still read.
        $submitted = $request->inputArray('languages') ?: preg_split('/[\s,]+/', $request->input('languages'), -1, PREG_SPLIT_NO_EMPTY);
        $locales = array_values(array_unique(array_filter(array_map(
            static fn (mixed $code): string => is_scalar($code) ? trim((string) $code) : '',
            $submitted ?: [],
        ), static fn (string $code): bool => $code !== '')));

        $errors = [];
        if ($name === '' || mb_strlen($name) > 190) {
            $errors['site_name'] = $this->t('Enter the site name, at most 190 characters.');
        }
        if (mb_strlen($tagline) > 190) {
            $errors['tagline'] = $this->t('Keep the tagline to at most 190 characters.');
        }
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $errors['timezone'] = $this->t('Choose a time zone from the list.');
        }
        if (!in_array($theme, $this->themes(), true)) {
            $errors['theme'] = $this->t('Choose a theme from the list.');
        }
        if ($logo > 0 && $this->app->media()->image($logo) === null) {
            $errors['logo'] = $this->t('Choose an image from the media library.');
        }
        // Left out of the form, the limit stays as it was.
        $largestMb = $largest === ''
            ? $this->app->settings()->int(Media::LARGEST, 20)
            : filter_var($largest, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 512]]);
        if ($largestMb === false) {
            $errors['largest_mb'] = $this->t('Enter a size from 1 to 512 MB.');
        }
        if (mb_strlen($robots) > 5000) {
            $errors['robots'] = $this->t('Keep robots.txt to at most 5000 characters.');
        }

        // Checked and saved while the languages are locked: an entry saved meanwhile either
        // finished first and is seen here, or waits and sees the new languages (Entries::languages()).
        $save = function (Database $db) use (
            $request,
            $name,
            $tagline,
            $beside,
            $search,
            $timezone,
            $theme,
            $frontId,
            $logo,
            $youtube,
            $review,
            $comments,
            $oneAddress,
            $largestMb,
            $who,
            $schema,
            $robots,
            $locales,
            $errors,
        ): Response {
            $db->run("SELECT value FROM settings WHERE name = 'content.locales' FOR UPDATE");
            $language = $this->languageError($locales);
            if ($language !== null) {
                $errors['languages'] = $language;
            }
            $front = null;
            if ($frontId > 0 && $language === null) {
                $chosen = $this->app->entries()->find($frontId);
                // The main language may have changed: its version of the page is the one kept.
                $front = $chosen?->type === 'page' ? $this->app->entries()->translation($chosen, $locales[0]) : null;
                $error = match (true) {
                    $chosen?->type !== 'page' => $this->t('Choose a page from the list.'),
                    $front === null => $this->t(
                        'The front page has no version in %s. Add one, or choose another front page.',
                        strtoupper($locales[0]),
                    ),
                    !$front->isLive(Database::now()) => $this->t('Choose a published page as the front page.'),
                    default => null,
                };
                if ($error !== null) {
                    $errors['front_page'] = $error;
                }
            }
            [$contact, $contactErrors] = Contact::clean(is_array($request->body['contact'] ?? null) ? $request->body['contact'] : []);
            foreach ($contactErrors as $field => $message) {
                $errors['contact_' . $field] = $this->t($message, Contact::FIELDS[$field] ?? 500);
            }
            if ($errors !== []) {
                return $this->form($errors, $request->body, 422);
            }

            $settings = $this->app->settings();
            $settings->set('site.name', $name);
            $settings->set('site.tagline', $tagline);
            $settings->set('site.logo', $logo > 0 ? $logo : null);
            $settings->set('site.header_name', $beside);
            $settings->set('site.header_search', $search);
            $settings->set('content.locales', $locales);
            $settings->set('site.front_page', $front?->id);
            $settings->set('site.theme', $theme);
            $settings->set('site.timezone', $timezone);
            $settings->set('privacy.youtube', $youtube);
            $settings->set('content.review', $review);
            $settings->set('comments.enabled', $comments);
            $settings->set(App::ONE_ADDRESS, $oneAddress);
            $settings->set(Media::LARGEST, $largestMb);
            $settings->set('comments.who', $who);
            $settings->set('seo.schema', $schema);
            $settings->set('seo.robots', $robots);
            $settings->set(Contact::SETTING, $contact);
            $this->audit('settings.updated', 'settings', [
                'languages' => implode(', ', $locales),
                'front_page' => $front?->id,
                'theme' => $theme,
                'youtube' => $youtube,
                'one_address' => $oneAddress,
                'largest_mb' => $largestMb,
                'review' => $review,
                'comments' => $comments ? $who : 'off',
            ]);

            return $this->redirectWith('/admin/settings', 'success', $this->t('Settings saved.'));
        };

        return $this->app->db()->transaction($save);
    }

    /**
     * @param array<string, string> $errors already translated
     * @param array<string, mixed>  $old
     */
    private function form(array $errors, array $old, int $status = 200): Response
    {
        $settings = $this->app->settings();
        $locales = $this->app->contentLocales();
        $logo = is_numeric($old['logo'] ?? null) ? (int) $old['logo'] : $settings->int('site.logo');
        $image = $logo > 0 ? $this->app->media()->image($logo) : null;

        return $this->page('admin/settings', [
            'errors' => $errors,
            'available' => Translator::available($this->app->languageDirectories()),
            'values' => [
                'site_name' => $settings->string('site.name'),
                'tagline' => $settings->string('site.tagline'),
                'header_name' => $settings->bool('site.header_name') ? '1' : '',
                'header_search' => $settings->bool('site.header_search') ? '1' : '',
                'languages' => implode(', ', $locales),
                'front_page' => (string) $this->frontInMainLanguage($locales[0]),
                'theme' => $this->app->theme(),
                'timezone' => $settings->string('site.timezone', 'UTC'),
                'youtube' => $settings->bool('privacy.youtube') ? '1' : '',
                'review' => $settings->bool('content.review') ? '1' : '',
                'comments' => $settings->bool('comments.enabled') ? '1' : '',
                'one_address' => $settings->bool(App::ONE_ADDRESS) ? '1' : '',
                'largest_mb' => (string) $settings->int(Media::LARGEST, 20),
                'comments_who' => $settings->string('comments.who', 'everyone'),
                'schema' => $settings->string('seo.schema', 'organization'),
                'robots' => $settings->string('seo.robots', SiteController::ROBOTS),
            ],
            'old' => $old,
            'pages' => array_values(array_filter(
                $this->app->entries()->listing('page'),
                static fn (array $page): bool => $page['locale'] === $locales[0] && $page['status'] === Entries::PUBLISHED,
            )),
            'themes' => $this->themes(),
            'contact' => Contact::all($settings),
            'logo' => $image === null ? null : $image + ['id' => $logo],
            'timezones' => \DateTimeZone::listIdentifiers(),
            'tasks' => $this->app->tasks()->all(),
            'runs' => $this->app->tasks()->report(),
            'cron' => '* * * * * php ' . $this->app->root . '/index.php tasks',
            'address' => rtrim($settings->string('site.url', $this->app->request()->origin()), '/'),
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
            return $this->t('Choose between 1 and 20 languages.');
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

    /** The id of the front page's version in this language, or 0. */
    private function frontInMainLanguage(string $locale): int
    {
        $id = $this->app->settings()->int('site.front_page');
        $front = $id > 0 ? $this->app->entries()->find($id) : null;

        $version = $front === null ? null : $this->app->entries()->translation($front, $locale);

        return $version === null ? 0 : $version->id;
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
