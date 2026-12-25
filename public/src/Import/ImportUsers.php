<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Auth\Users;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Translator;

/**
 * The users step of an import (Importer). Before a real import starts, the admin picks who comes over and as what
 * (ImportController): a role here, or a member of the site; a dry run takes everyone, as the list starts. An account
 * whose email is here already is linked to it and left as it is, the owner's too. A new one keeps the old site's
 * password hash, when the exporter sent it over HTTPS, for its first sign-in (LegacyHash); without one it sets a
 * password by mail. Hashes are never kept anywhere else: not in the import's state, its map or its report.
 *
 * @phpstan-import-type State from Importer
 * @phpstan-type Person array{id: int, name: string, email: string, role: string, posts: int, pick: string, here: bool}
 */
final class ImportUsers
{
    /** Said when the exporter has no users route: it is older than the one that reads them. */
    public const NO_USERS = 'The users of the site were not read. Update Lumos Exporter on the site.';

    /** What a person of the old site becomes, when nobody chooses otherwise. */
    private const ROLES = ['administrator' => Roles::ADMIN, 'editor' => 'editor', 'author' => 'author', 'contributor' => 'author'];

    public const MEMBER = 'member';

    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
    ) {
    }

    /**
     * Everyone on the old site, for the admin to choose from: never their password hash.
     *
     * @return list<Person>
     */
    public function roster(): array
    {
        $people = [];
        for ($page = 1;; $page++) {
            $list = $this->client->get('users', ['page' => $page]);
            foreach (Importer::items($list) as $item) {
                $email = Users::normaliseEmail((string) ($item['email'] ?? ''));
                $roles = array_values(array_filter(is_array($item['roles'] ?? null) ? $item['roles'] : [], 'is_string'));
                $people[] = [
                    'id' => (int) ($item['id'] ?? 0),
                    'name' => self::name($item),
                    'email' => mb_substr($email, 0, 254),
                    'role' => mb_substr($roles[0] ?? '', 0, 60),
                    'posts' => (int) ($item['posts'] ?? 0),
                    'pick' => self::role($roles),
                    'here' => $this->app->users()->findByEmail($email) !== null || $this->app->members()->byEmail($email) !== null,
                ];
            }
            // ponytail: every page in one request; a site with thousands of customers would want this in steps.
            if (($list['more'] ?? false) !== true || $page >= 200) {
                return $people;
            }
        }
    }

    /**
     * What a person with these WordPress roles becomes: the strongest of theirs that Lumos has, else a member.
     *
     * @param list<string> $roles
     */
    public static function role(array $roles): string
    {
        foreach (self::ROLES as $wordpress => $lumos) {
            if (in_array($wordpress, $roles, true)) {
                return $lumos;
            }
        }

        return self::MEMBER;
    }

    /** @param State $state */
    public function users(array &$state): bool
    {
        if (!isset($state['totals']['user'])) {
            $this->run->note($state, 'user', [], self::NO_USERS);

            return false;
        }
        $list = $this->client->get('users', ['page' => $state['page']]);
        foreach (Importer::items($list) as $item) {
            $id = (int) ($item['id'] ?? 0);
            $roles = array_values(array_filter(is_array($item['roles'] ?? null) ? $item['roles'] : [], 'is_string'));
            // Unticked: not brought over, and not counted.
            $pick = $this->run->dry() ? self::role($roles) : ($state['picks'][$id] ?? null);
            if ($pick === null || $id <= 0) {
                continue;
            }
            $hash = is_string($item['password'] ?? null) ? $item['password'] : null;
            $person = ['id' => $id, 'name' => self::name($item)];
            try {
                $this->person($state, $item, $person, $pick, $hash);
            } catch (ValidationException $exception) {
                $this->run->problem($state, 'user', $person, $exception->first());
            }
        }

        return $this->run->next($state, $list);
    }

    /**
     * @param State                $state
     * @param array<string, mixed> $item
     * @param array{id: int, name: string} $person what the map and the report keep of them
     * @throws ValidationException
     */
    private function person(array &$state, array $item, array $person, string $pick, ?string $hash): void
    {
        $users = $this->app->users();
        $members = $this->app->members();
        $site = $state['site'];
        $dry = $this->run->dry();
        // A second import: what the first made is brought up to date, while nobody has signed in to it.
        $user = $users->find($this->run->mapped($site, 'user', $person['id']) ?? 0);
        $member = $user === null ? $members->find($this->run->mapped($site, 'member', $person['id']) ?? 0) : null;
        if ($user !== null || $member !== null) {
            if (!$dry && $user !== null && $user->welcome && $user->passwordHash === null) {
                $users->refreshImported($user, $person['name'], $hash);
                $this->about($state, $user->id, $item);
            } elseif (!$dry && $member !== null) {
                $members->refreshImported($member['id'], $person['name'], $hash);
            }
            $this->run->map($site, $user !== null ? 'user' : 'member', $person, $user->id ?? $member['id'] ?? 0);
            $this->run->count($state, 'user', 'updated', $person);

            return;
        }
        $email = Users::normaliseEmail((string) ($item['email'] ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
            throw new ValidationException(['email' => 'Enter a valid email address.']);
        }
        // Someone here already: linked, and nothing of theirs changes.
        $user = $users->findByEmail($email);
        $member = $user === null ? $members->byEmail($email) : null;
        if ($user !== null || $member !== null) {
            $this->run->map($site, $user !== null ? 'user' : 'member', $person, $user->id ?? $member['id'] ?? 0);
            $this->run->count($state, 'user', 'updated', $person);

            return;
        }
        if ($pick === self::MEMBER) {
            $this->run->map($site, 'member', $person, $dry ? 0 : $members->import($email, $person['name'], $hash));
            $this->run->count($state, 'user', 'created', $person);

            return;
        }
        $roleId = (new Roles($this->app->db()))->idOf($pick);
        if ($roleId === null || $pick === Roles::OWNER) {
            throw new ValidationException(['role' => 'Choose a role you are allowed to give.']);
        }
        if ($dry) {
            if (trim($person['name']) === '') {
                throw new ValidationException(['name' => 'Enter a name of up to 190 characters.']);
            }
            $id = 0;
        } else {
            $id = $users->create($email, $person['name'], $roleId);
            $users->markImported($id, $hash, ($state['entra'] ?? false) === true);
            $this->about($state, $id, $item);
            $locale = strtolower(substr((string) ($item['locale'] ?? ''), 0, 2));
            if (array_key_exists($locale, Translator::available($this->app->languageDirectories()))) {
                $users->setLocale($id, $locale);
            }
        }
        $this->run->map($site, 'user', $person, $id);
        $this->run->count($state, 'user', 'created', $person);
    }

    /**
     * Their bio, as plain text, and their picture, if it came in with the media.
     *
     * @param State                $state
     * @param array<string, mixed> $item
     */
    private function about(array $state, int $id, array $item): void
    {
        $bio = trim(html_entity_decode(strip_tags((string) ($item['description'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $bio = mb_substr((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', str_replace(["\r\n", "\r"], "\n", $bio)), 0, 500);
        $media = $this->app->media();
        $picture = $this->run->mapped($state['site'], 'media', (int) ($item['avatar'] ?? 0));
        $picture = $picture !== null && $media->image($picture) !== null ? $picture : null;
        if ($bio !== '' || $picture !== null) {
            $this->app->users()->updateAbout($id, $bio, $picture, $media);
        }
    }

    /** @param array<string, mixed> $item */
    private static function name(array $item): string
    {
        $names = [
            (string) ($item['name'] ?? ''),
            trim((string) ($item['first_name'] ?? '') . ' ' . (string) ($item['last_name'] ?? '')),
            (string) ($item['login'] ?? ''),
        ];
        foreach ($names as $name) {
            $name = trim((string) preg_replace('/\s+/u', ' ', $name));
            if ($name !== '') {
                return mb_substr($name, 0, 100);
            }
        }

        return '';
    }
}
