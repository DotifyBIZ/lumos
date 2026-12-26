<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Backups;
use Dotify\Lumos\Content\Contact;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Utils\Slug;

/**
 * Privacy (owners): how long the site keeps form submissions and IP addresses; one person's data, found by their
 * email address, exported as JSON or erased; and draft legal pages that say what this site does.
 */
final class PrivacyController extends Controller
{
    /** The legal pages it drafts, each with its title in Polish and in English: the page's text, not the admin's. */
    public const DOCUMENTS = [
        'privacy' => ['pl' => 'Polityka prywatności', 'en' => 'Privacy policy'],
        'cookies' => ['pl' => 'Polityka cookies', 'en' => 'Cookie policy'],
        'accessibility' => ['pl' => 'Deklaracja dostępności', 'en' => 'Accessibility statement'],
    ];

    public function index(Request $request): Response
    {
        $email = trim($request->queryString('email'));

        return $this->form($email, [], []);
    }

    public function update(Request $request): Response
    {
        $months = (int) $request->input('submissions_months');
        $days = (int) $request->input('addresses_days');
        $errors = [];
        if ($months < 1 || $months > 120) {
            $errors['submissions_months'] = $this->t('Enter from 1 to 120 months.');
        }
        if ($days < 1 || $days > 3650) {
            $errors['addresses_days'] = $this->t('Enter from 1 to 3650 days.');
        }
        if ($errors !== []) {
            return $this->form('', $errors, $request->body, 422);
        }
        $this->app->settings()->set('privacy.submissions_months', $months);
        $this->app->settings()->set('privacy.addresses_days', $days);
        $this->audit('privacy.updated', 'settings', ['submissions_months' => $months, 'addresses_days' => $days]);

        return $this->redirectWith('/admin/privacy', 'success', $this->t('Settings saved.'));
    }

    public function export(Request $request): Response
    {
        $found = $this->app->privacy()->find($request->input('email'));
        $this->audit('privacy.exported', 'privacy');

        return Response::json($found)
            ->withHeader('Content-Disposition', 'attachment; filename="data-' . gmdate('Y-m-d') . '.json"')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function erase(Request $request): Response
    {
        $erased = $this->app->privacy()->erase($request->input('email'));
        // The address is not kept in the log: only how much went.
        $this->audit('privacy.erased', 'privacy', $erased);

        return $this->redirectWith('/admin/privacy', 'success', $this->t(
            'Erased: %d account, %d comments and %d form submissions.',
            $erased['account'],
            $erased['comments'],
            $erased['submissions'],
        ));
    }

    /**
     * A draft privacy policy, cookie policy or accessibility statement in one of the site's languages, written from
     * what this site really does (views/legal/). Never over an existing page, such as an imported one: at the next
     * free address. The owner reads it and publishes it.
     */
    public function policy(Request $request): Response
    {
        $document = $request->input('document', 'privacy');
        $locale = $request->input('locale', $this->app->contentLocales()[0]);
        if (!isset(self::DOCUMENTS[$document]) || !in_array($locale, $this->app->contentLocales(), true)) {
            throw new HttpException(422, 'Choose a document and a language.');
        }
        // ponytail: Polish or English text; a site language other than Polish gets the English one.
        $language = $locale === 'pl' ? 'pl' : 'en';
        $html = $this->app->view()->render('legal/' . $document . '-' . $language, $this->facts());
        $html = (string) preg_replace(['/\s+/u', '#\s*(<br>|</?(?:h2|p|ul|li)>)\s*#'], [' ', '$1'], $html);
        // Each heading starts a text block, so the owner can move or drop a part in the editor.
        $blocks = [];
        foreach (preg_split('/(?=<h2>)/', trim($html), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $i => $part) {
            $blocks[] = ['id' => 'legal' . $i, 'type' => 'text', 'content' => ['html' => $part]];
        }
        $column = ['id' => 'column', 'type' => 'column', 'children' => $blocks];
        $body = Layout::clean(
            ['v' => 1, 'sections' => [['id' => 'legal', 'type' => 'section', 'children' => [$column]]]],
            null,
            false,
            false,
            fn (int $id): ?array => $this->app->media()->image($id),
        );
        $title = self::DOCUMENTS[$document][$language];
        $input = ['title' => $title, 'body' => $body];
        for ($n = 2;; $n++) {
            try {
                $entry = $this->app->entries()->create('page', $locale, $input, $this->user()->id);
                break;
            } catch (ValidationException $exception) {
                if ($exception->first() !== Entries::ADDRESS_TAKEN || $n > 50) {
                    throw $exception;
                }
                $input['slug'] = Slug::make($title) . '-' . $n;
            }
        }
        $this->audit('page.created', 'content:' . $entry->id, ['path' => $entry->path]);

        return Response::redirect($this->app->url('/admin/pages/' . $entry->id), 303);
    }

    /**
     * What the legal pages say about this site: who runs it and what it keeps, from its settings and its pages.
     *
     * @return array<string, mixed>
     */
    private function facts(): array
    {
        $settings = $this->app->settings();
        $db = $this->app->db();
        $contact = Contact::all($settings);
        $tools = $this->app->consent()->tools();
        $own = ['statistics' => [], 'marketing' => []];
        foreach ($this->app->consent()->snippets() as $snippet) {
            $own[$snippet['category']][] = $snippet['name'];
        }
        $google = $tools['ga4'] !== '' || $tools['gtm'] !== '';
        // A block of this type anywhere: on a page, a post, a template or a part, draft or published.
        $uses = static fn (string $type): bool
            => $db->value('SELECT 1 FROM content WHERE body LIKE ? LIMIT 1', ['%"type":"' . $type . '"%']) !== null;

        return [
            'site' => $settings->string('site.name', 'Lumos'),
            'url' => rtrim($settings->string('site.url', $this->app->request()->origin()), '/'),
            'company' => $contact['company'],
            'address' => $contact['address'],
            'taxId' => $contact['tax_id'],
            'email' => $contact['email'],
            'phone' => $contact['phone'],
            'forms' => $uses('form'),
            'comments' => $settings->bool('comments.enabled'),
            'signedIn' => $settings->string('comments.who') === 'signed-in',
            'accounts' => $settings->bool('members.registration') || $db->value('SELECT 1 FROM members LIMIT 1') !== null,
            'stats' => $settings->bool('stats.enabled', true),
            'consent' => $this->app->consent()->used(),
            'statistics' => array_values(array_filter([
                $tools['ga4'] !== '' ? 'Google Analytics' : '',
                $tools['gtm'] !== '' ? 'Google Tag Manager' : '',
                $tools['matomo_url'] !== '' ? 'Matomo' : '',
                ...$own['statistics'],
            ])),
            'marketing' => array_values(array_filter([
                $tools['pixel'] !== '' ? 'Meta Pixel' : '',
                $tools['gtm'] !== '' ? '[Google Tag Manager]' : '',
                ...$own['marketing'],
            ])),
            'tools' => $tools,
            'own' => $own,
            'background' => $settings->bool('privacy.youtube'),
            'videos' => $uses('video'),
            'maps' => $uses('map'),
            'backups' => $settings->bool('backups.daily', true),
            'kept' => Backups::KEEP,
            'remote' => $this->app->remoteCopy()->target() !== '',
            'months' => $this->app->privacy()->submissionsMonths(),
            'days' => $this->app->privacy()->addressesDays(),
            'cookie' => $this->app->session()->cookieName(),
            'published' => $db->value("SELECT MIN(published_at) FROM content WHERE type = 'page' AND status = 'published'"),
            'today' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param array<string, string> $errors translated
     * @param array<string, mixed>  $old
     */
    private function form(string $email, array $errors, array $old, int $status = 200): Response
    {
        $privacy = $this->app->privacy();

        return $this->page('admin/privacy', [
            'months' => is_string($old['submissions_months'] ?? null) ? $old['submissions_months'] : (string) $privacy->submissionsMonths(),
            'days' => is_string($old['addresses_days'] ?? null) ? $old['addresses_days'] : (string) $privacy->addressesDays(),
            'email' => $email,
            'found' => filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $privacy->find($email),
            'errors' => $errors,
            'locales' => $this->app->contentLocales(),
        ], $status);
    }
}
