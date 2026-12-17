<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;

/**
 * Modules: code a site adds in modules/<key>/. Each one has
 *
 * - module.json: {"name": "…", "version": "1.0.0", "description": "…"};
 * - module.php, which returns a function given the App, where it listens to events: routes.register for its
 *   addresses and screens, and the filters admin.nav, permissions, tasks and csp.site;
 * - optionally database/migrations/*.sql (applied when it is turned on, kept under its key), lang/<code>.php,
 *   views/ and a public assets/ folder.
 *
 * Only the modules turned on are loaded, so turning one off takes away its addresses, screens, permissions and
 * tasks; its tables and settings stay for when it is turned on again. One that fails while loading is left out
 * and logged, and the site goes on without it.
 *
 * @phpstan-type Module array{key: string, name: string, version: string, description: string, on: bool, error: string|null}
 */
final class Modules
{
    public const SETTING = 'modules.enabled';

    public const KEY = '/^[a-z][a-z0-9-]{0,39}$/';

    /** @var list<string>|null the modules loaded for this request */
    private ?array $loaded = null;

    public function __construct(
        private readonly Database $db,
        private readonly Settings $settings,
        private readonly Logger $log,
        private readonly string $directory,
    ) {
    }

    /** @return list<Module> every module found, by key; one whose files are not right says why */
    public function all(): array
    {
        $on = $this->settings->list(self::SETTING);
        $modules = [];
        foreach (glob($this->directory . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $key = basename($folder);
            if (preg_match(self::KEY, $key) !== 1) {
                continue;
            }
            $manifest = is_file($folder . '/module.json') ? self::manifest((string) file_get_contents($folder . '/module.json')) : null;
            $valid = $manifest !== null;
            $modules[] = [
                'key' => $key,
                'name' => $manifest['name'] ?? $key,
                'version' => $manifest['version'] ?? '',
                'description' => $manifest['description'] ?? '',
                'on' => $valid && in_array($key, $on, true),
                'error' => match (true) {
                    !$valid => 'module.json is missing or not valid.',
                    !is_file($folder . '/module.php') => 'module.php is missing.',
                    default => null,
                },
            ];
        }
        usort($modules, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $modules;
    }

    /**
     * A module.json read: its name, version and description; null when it is not a valid one.
     *
     * @return array{name: string, version: string, description: string}|null
     */
    public static function manifest(string $json): ?array
    {
        $manifest = json_decode($json, true);
        if (
            !is_array($manifest) || !is_string($manifest['name'] ?? null) || trim($manifest['name']) === ''
            || !is_string($manifest['version'] ?? null)
            || preg_match('/^\d+\.\d+(\.\d+)?([-+][0-9A-Za-z.-]+)?$/', $manifest['version']) !== 1
            || (isset($manifest['description']) && !is_string($manifest['description']))
        ) {
            return null;
        }

        return [
            'name' => mb_substr(trim($manifest['name']), 0, 80),
            'version' => $manifest['version'],
            'description' => mb_substr(trim((string) ($manifest['description'] ?? '')), 0, 300),
        ];
    }

    /** @return list<string> the keys of the modules turned on and present */
    public function enabled(): array
    {
        return array_values(array_map(
            static fn (array $module): string => $module['key'],
            array_filter($this->all(), static fn (array $module): bool => $module['on'] && $module['error'] === null),
        ));
    }

    /** Applies the module's migrations, then turns it on. */
    public function enable(string $key): void
    {
        $module = $this->find($key) ?? throw new Exceptions\LumosException('There is no such module.');
        if ($module['error'] !== null) {
            throw new Exceptions\LumosException($module['error']);
        }
        (new Migrator($this->db))->migrate($this->migrations([$key]));
        $this->settings->set(self::SETTING, array_values(array_unique([...$this->settings->list(self::SETTING), $key])));
    }

    public function disable(string $key): void
    {
        $this->settings->set(self::SETTING, array_values(array_diff($this->settings->list(self::SETTING), [$key])));
    }

    /**
     * Where the migrations of these modules are, by key, for the Migrator.
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    public function migrations(array $keys): array
    {
        $sources = [];
        foreach ($keys as $key) {
            if (is_dir($this->directory . '/' . $key . '/database/migrations')) {
                $sources[$key] = $this->directory . '/' . $key . '/database/migrations';
            }
        }

        return $sources;
    }

    /** @return list<string> the lang folders of the modules turned on */
    public function languageDirectories(): array
    {
        return array_values(array_filter(
            array_map(fn (string $key): string => $this->directory . '/' . $key . '/lang', $this->loaded ?? []),
            is_dir(...),
        ));
    }

    /** Runs each module turned on, once for this request. */
    public function load(App $app): void
    {
        if ($this->loaded !== null) {
            return;
        }
        $this->loaded = [];
        try {
            $keys = $this->enabled();
        } catch (\Throwable $exception) {
            $this->log->error('The modules could not be read', ['type' => $exception::class, 'message' => $exception->getMessage()]);

            return;
        }
        foreach ($keys as $key) {
            try {
                $boot = (static fn (string $file): mixed => require $file)($this->directory . '/' . $key . '/module.php');
                if (!$boot instanceof \Closure) {
                    throw new Exceptions\LumosException('module.php does not return a function.');
                }
                $boot($app);
                $this->loaded[] = $key;
            } catch (\Throwable $exception) {
                $this->log->error('A module failed to load', [
                    'module' => $key,
                    'type' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            }
        }
    }

    /** @return Module|null */
    private function find(string $key): ?array
    {
        foreach ($this->all() as $module) {
            if ($module['key'] === $key) {
                return $module;
            }
        }

        return null;
    }
}
