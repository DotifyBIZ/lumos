<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\Content\Contact;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;

/**
 * Privacy (owners): how long the site keeps form submissions and IP addresses; one person's data, found by their
 * email address, exported as JSON or erased; and a draft privacy page that says what this site keeps.
 */
final class PrivacyController extends Controller
{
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

    /** A draft page, in the site's first language, saying what this site keeps; the owner reads it and publishes it. */
    public function policy(Request $request): Response
    {
        $locale = $this->app->contentLocales()[0];
        $this->app->setLocale($locale);
        $settings = $this->app->settings();
        $site = $settings->string('site.name', 'Lumos');
        $contact = Contact::all($settings)['email'] ?? '';
        $privacy = $this->app->privacy();
        $comments = $settings->bool('comments.enabled');
        $accounts = $settings->bool('members.registration');
        $used = $this->app->consent()->tools();
        $names = ['ga4' => 'Google Analytics', 'gtm' => 'Google Tag Manager', 'matomo_url' => 'Matomo', 'pixel' => 'Meta Pixel'];
        $tools = array_values(array_intersect_key($names, array_filter($used)));
        $parts = [
            ['h2', $this->t('Who we are')],
            ['p', $this->t(
                'This site is run by %s. Write to %s with any question about your data.',
                $site,
                $contact !== '' ? $contact : $site,
            )],
            ['h2', $this->t('What we keep')],
            $comments
                ? ['p', $this->t('When you comment, we keep your name, your email address and your comment. Your address is never shown.')]
                : null,
            ['p', $this->t('When you send a form, we keep what you wrote for %d months, then delete it.', $privacy->submissionsMonths())],
            $accounts
                ? ['p', $this->t('If you make an account, we keep your name, your email address and a hash of your password.')]
                : null,
            ['p', $this->t('The server keeps IP addresses for %d days, to keep the site safe.', $privacy->addressesDays())],
            $settings->bool('stats.enabled', true)
                ? ['p', $this->t('We count visits to each page without cookies and without keeping anything that could tell who you are.')]
                : null,
            ['h2', $this->t('Cookies')],
            ['p', $this->t('This site sets a cookie only when you sign in, to keep you signed in, and deletes it when you sign out.')],
            $tools !== []
                ? ['p', $this->t(
                    'Only if you allow it, the site also loads %s, which set their own cookies. You can change your choice at any time.',
                    implode(', ', $tools),
                )]
                : null,
            ['h2', $this->t('Your rights')],
            ['p', $this->t('You may ask what we keep about you, have it corrected, exported or deleted, and complain to the authority.')],
        ];
        $html = '';
        foreach (array_filter($parts) as [$tag, $words]) {
            $html .= '<' . $tag . '>' . htmlspecialchars($words) . '</' . $tag . '>';
        }
        $text = ['id' => 'text', 'type' => 'text', 'content' => ['html' => $html]];
        $column = ['id' => 'column', 'type' => 'column', 'children' => [$text]];
        $body = Layout::clean(
            ['v' => 1, 'sections' => [['id' => 'privacy', 'type' => 'section', 'children' => [$column]]]],
            null,
            false,
            false,
            fn (int $id): ?array => $this->app->media()->image($id),
        );
        $title = $this->t('Privacy policy');
        $entry = $this->app->entries()->create('page', $locale, ['title' => $title, 'body' => $body], $this->user()->id);
        $this->audit('page.created', 'content:' . $entry->id, ['path' => $entry->path]);

        return Response::redirect($this->app->url('/admin/pages/' . $entry->id), 303);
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
        ], $status);
    }
}
