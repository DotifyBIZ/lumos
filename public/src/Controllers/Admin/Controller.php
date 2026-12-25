<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers\Admin;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Passkeys;
use Dotify\Lumos\Auth\Throttle;
use Dotify\Lumos\Auth\TwoFactor;
use Dotify\Lumos\Auth\User;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Fields;
use Dotify\Lumos\Media\Media;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;

/**
 * What every admin controller shares.
 *
 * @phpstan-import-type Field from Fields
 */
abstract class Controller
{
    public function __construct(protected readonly App $app)
    {
    }

    /** The signed-in user. The router has already sent everyone else to the sign-in page. */
    protected function user(): User
    {
        return $this->app->auth()->user() ?? throw new HttpException(401, 'Sign in to continue.');
    }

    /** @param array<string, mixed> $data */
    protected function page(string $template, array $data = [], int $status = 200): Response
    {
        return $this->app->render($template, $data, $status);
    }

    protected function t(string $text, string|int|float ...$args): string
    {
        return $this->app->translator()->t($text, ...$args);
    }

    /**
     * Validation messages are written in English; this translates them for the form.
     *
     * @param array<string, string> $errors
     * @return array<string, string>
     */
    protected function translateErrors(array $errors): array
    {
        return array_map(fn (string $error): string => $this->t($error), $errors);
    }

    /**
     * Whether the signed-in user may change an entry: with content.edit_own one they wrote, with
     * content.edit_any any; a published one only if they may also publish, as it changes in public at once,
     * unless $held: their change then waits for a reviewer.
     */
    protected function mayEdit(?int $authorId, string $status, bool $held = false): bool
    {
        $user = $this->user();
        $allowed = $user->can('content.edit_any') || ($user->can('content.edit_own') && $authorId === $user->id);

        return $allowed && ($status !== Entries::PUBLISHED || $held || $user->can('content.publish'));
    }

    protected function nameOf(?int $userId): ?string
    {
        return $userId === null ? null : $this->app->users()->find($userId)?->name;
    }

    /** A UTC time as the form shows it, in the site's time zone; empty when there is none. */
    protected function zoned(?string $utc): string
    {
        return $utc === null ? '' : (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone($this->app->settings()->string('site.timezone', 'UTC')))->format('Y-m-d\TH:i');
    }

    /** A date and time from the form, in the site's time zone, as UTC for the database; null when empty. */
    protected function utc(string $local, string $field = 'published_at'): ?string
    {
        if (trim($local) === '') {
            return null;
        }
        $zone = new \DateTimeZone($this->app->settings()->string('site.timezone', 'UTC'));
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $local, $zone);
        if ($time === false || $time->format('Y-m-d\TH:i') !== $local) {
            throw new ValidationException([$field => 'Enter a valid date and time.']);
        }

        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Whether changes by those who may not publish wait for a reviewer, as the site chooses. */
    protected function reviewing(): bool
    {
        return $this->app->settings()->bool('content.review');
    }

    /**
     * For each of the site's other languages, the entry's version there and the entries of its kind it may be;
     * empty on a site with one language.
     *
     * @return list<array{locale: string, chosen: int|null, choices: array<int, string>}>
     */
    protected function translationChoices(Entry $entry): array
    {
        $entries = $this->app->entries();
        $versions = $entries->translations($entry);
        $listing = $entries->listing($entry->type);
        $choices = [];
        foreach ($this->app->contentLocales() as $locale) {
            if ($locale !== $entry->locale) {
                $choices[] = [
                    'locale' => $locale,
                    'chosen' => isset($versions[$locale]) ? $versions[$locale]->id : null,
                    'choices' => array_column(
                        array_filter($listing, static fn (array $row): bool => $row['locale'] === $locale),
                        'title',
                        'id',
                    ),
                ];
            }
        }

        return count($this->app->contentLocales()) > 1 ? $choices : [];
    }

    /**
     * Makes an entry the version of another in its language, or leaves it without one there (id 0); only an
     * entry this user may change can be chosen.
     *
     * @throws ValidationException
     */
    protected function linkTranslation(Entry $entry, string $locale, int $id): void
    {
        $current = $this->app->entries()->translation($entry, $locale);
        if ($current?->id === ($id === 0 ? null : $id)) {
            return;
        }
        $other = $id === 0 ? null : $this->app->entries()->find($id);
        if ($id !== 0 && ($other === null || !$this->mayEdit($other->authorId, $other->status))) {
            throw new ValidationException(['translations' => 'Choose an entry of the same kind in that language.']);
        }
        $this->app->entries()->link($entry, $locale, $other);
        $this->audit('entry.translated', 'entry:' . $entry->id, ['locale' => $locale, 'to' => $other?->id]);
    }

    /**
     * Publishes, unpublishes or deletes the rows chosen in a list of one type, each as its single action would: the same
     * permissions, the same checks on the one entry. What may not be changed is left as it is and counted.
     *
     * @param \Closure(Entry): ?string $remove deletes one entry; the reason it stayed, or null when it is gone
     * @param string                   $audit  the activity log's prefix, such as "page."
     */
    protected function changeMany(Request $request, string $type, string $back, string $audit, \Closure $remove): Response
    {
        $user = $this->user();
        $action = $request->input('action');
        $needs = match ($action) {
            'publish', 'unpublish' => 'content.publish',
            'delete' => 'content.delete',
            default => null,
        };
        if ($needs === null) {
            return $this->redirectWith($back, 'danger', $this->t('Choose what to do with the selected rows.'));
        }
        if (!$user->can($needs)) {
            throw HttpException::forbidden('You do not have permission to do this.');
        }
        // As the single delete: the user has confirmed it is them lately, or does so now and the request is replayed.
        if ($action === 'delete' && !$this->app->auth()->confirmedRecently()) {
            $body = $request->body;
            unset($body[Csrf::FIELD]);
            $this->app->session()->set('confirm.pending', ['user_id' => $user->id, 'path' => $request->path, 'body' => $body]);

            return $this->app->redirect('/admin/confirm');
        }
        $entries = [];
        foreach ($request->inputArray('ids') as $id) {
            $entry = is_scalar($id) ? $this->app->entries()->find((int) $id) : null;
            if ($entry !== null && $entry->type === $type) {
                $entries[$entry->id] = $entry;
            }
        }
        if ($entries === []) {
            return $this->redirectWith($back, 'danger', $this->t('Select at least one row.'));
        }
        // Below first, so a page goes with the pages under it.
        uasort($entries, static fn (Entry $a, Entry $b): int => strlen($b->path) <=> strlen($a->path));
        $done = 0;
        $left = 0;
        foreach ($entries as $entry) {
            $verb = ['publish' => 'published', 'unpublish' => 'unpublished', 'delete' => 'deleted'][$action];
            $status = $action === 'publish' ? Entries::PUBLISHED : Entries::DRAFT;
            $changed = false;
            if ($this->mayEdit($entry->authorId, $entry->status)) {
                try {
                    $changed = $action === 'delete'
                        ? $remove($entry) === null
                        : $this->app->entries()->update($entry, ['status' => $status], null, $user->id)->status === $status;
                } catch (ValidationException) {
                    $changed = false;
                }
            }
            if ($changed) {
                $done++;
                // A delete is logged by the one that deleted.
                if ($action !== 'delete') {
                    $this->audit($audit . $verb, 'content:' . $entry->id, ['path' => $entry->path]);
                }
            } else {
                $left++;
            }
        }
        $text = match ($action) {
            'publish' => $this->t('Published: %d', $done),
            'unpublish' => $this->t('Unpublished: %d', $done),
            default => $this->t('Deleted: %d', $done),
        };

        return $this->redirectWith(
            $back,
            $left === 0 ? 'success' : 'danger',
            $left === 0 ? $text : $text . ' · ' . $this->t('Not changed: %d', $left),
        );
    }

    /** Shows a message on the next page and goes there. The message is already translated. */
    protected function redirectWith(string $path, string $type, string $message): Response
    {
        $this->app->session()->flash($type, $message);

        return $this->app->redirect($path);
    }

    /** @param array<string, scalar|null> $details */
    protected function audit(string $action, string $subject, array $details = []): void
    {
        $user = $this->app->auth()->user();
        $this->app->audit()->record($user?->id, $action, $subject, $this->app->request()->ip(), $details);
    }

    protected function twoFactor(): TwoFactor
    {
        return new TwoFactor($this->app->db(), $this->app->users(), $this->app->crypto());
    }

    protected function passkeys(): Passkeys
    {
        return new Passkeys($this->app->db());
    }

    protected function throttle(): Throttle
    {
        return new Throttle($this->app->db(), $this->app->crypto(), $this->app->log);
    }

    /**
     * Counts a wrong password or code from a signed-in user. Too many sign
     * them out, as a stolen session must not get unlimited guesses.
     */
    protected function failedAttempt(User $user, Request $request): ?Response
    {
        $throttle = $this->throttle();
        $throttle->record($user->email, $request->ip(), false);
        if (!$throttle->isBlocked($user->email, $request->ip())) {
            return null;
        }
        $this->app->auth()->logout();

        return $this->redirectWith('/admin/login', 'danger', $this->t('Too many attempts. Wait 15 minutes and try again.'));
    }

    /** The user handle on a user's passkeys: it names the account to the authenticator without revealing its id. */
    protected function passkeyHandle(User $user): string
    {
        return $this->app->crypto()->hmac('webauthn-user', (string) $user->id);
    }

    /** An admin path from the session or a query, or the fallback. Never another site. */
    protected static function safeAdminPath(mixed $path, string $fallback = '/admin'): string
    {
        return is_string($path) && preg_match('#^/admin(/[A-Za-z0-9/_-]*)?$#', $path) === 1 ? $path : $fallback;
    }

    /**
     * Entries as places to open, as a delete screen lists where something is used: kind, title and admin address.
     *
     * @param list<array{id: int, type: string, path: string, title: string}> $entries
     * @return list<array{string, string, string}>
     */
    protected function entryLinks(array $entries): array
    {
        $types = Types::all($this->app->settings());
        $found = [];
        foreach ($entries as $entry) {
            if ($entry['type'] === 'template') {
                $found[] = [$this->t('Theme parts'), $entry['title'], match ($entry['path']) {
                    Entries::NOT_FOUND => '/admin/pages/not-found',
                    Entries::POST_TEMPLATE => '/admin/posts/template',
                    default => '/admin/theme-parts/' . $entry['id'],
                }];
                continue;
            }
            $base = match ($entry['type']) {
                'page' => '/admin/pages',
                'post' => '/admin/posts',
                default => '/admin/content/' . $entry['type'],
            };
            $kind = match ($entry['type']) {
                'page' => $this->t('Page'),
                'post' => $this->t('Post'),
                default => $types[$entry['type']]['name'] ?? $entry['type'],
            };
            $found[] = [$kind, $entry['title'], $base . '/' . $entry['id']];
        }

        return $found;
    }

    /**
     * The image or file each media field holds, as the form shows it, by input name.
     *
     * @param list<Field>           $fields
     * @param array<string, string> $values
     * @return array<string, array{id: int, src: string, name: string}>
     */
    protected function fieldFiles(array $fields, array $values): array
    {
        $files = [];
        foreach (Fields::inputs($fields, $values) as $field) {
            $id = (int) ($values[$field['name']] ?? 0);
            $item = in_array($field['kind'], ['image', 'file'], true) ? $this->app->media()->find($id) : null;
            if ($item !== null) {
                $files[$field['name']] = ['id' => $item['id'], 'src' => Media::urlPath($item), 'name' => $item['filename']];
            }
        }

        return $files;
    }

    /**
     * The entries each entry field may point to, in the entry's language, by content type: id => title.
     *
     * @param list<Field> $fields
     * @return array<string, array<int, string>>
     */
    protected function fieldChoices(array $fields, string $locale): array
    {
        $choices = [];
        foreach ($fields as $field) {
            if ($field['kind'] === 'entry' && !isset($choices[$field['options'][0]])) {
                $rows = array_filter(
                    $this->app->entries()->listing($field['options'][0]),
                    static fn (array $row): bool => $row['locale'] === $locale,
                );
                $choices[$field['options'][0]] = array_column($rows, 'title', 'id');
            }
        }

        return $choices;
    }
}
