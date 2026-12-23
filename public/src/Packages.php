<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Exceptions\ValidationException;

/**
 * A module, a theme or a Lumos release, uploaded as a zip and put in place.
 *
 * The zip is read before anything is written: one folder at the top, named as the module or theme is keyed;
 * plain relative names, no links and, but in a release, no hidden files such as .htaccess, which would change
 * what the web may reach; at most MAX_FILES files and MAX_BYTES unpacked. A module has a valid module.json and a
 * module.php, a theme a theme.json and a layout.php, a release public/index.php and public/src/App.php of a
 * version no older than the running one.
 *
 * It is unpacked into storage/packages/, then each folder it replaces is moved aside and the new one moved in;
 * if a move fails, those done are undone, so the site is as it was. A release replaces Lumos's own files and the
 * modules and themes it ships, and never the config, storage or uploads of the site. What the last package of each
 * module, theme or Lumos replaced is kept, so it can be put back (previous(), back()).
 *
 * @phpstan-type Package array{kind: 'module'|'theme'|'release', key: string, version: string}
 */
final class Packages
{
    public const MAX_FILES = 10000;

    public const MAX_BYTES = 300 * 1024 * 1024;

    private const KEY = '/^[a-z][a-z0-9-]{0,39}$/';

    /** Folders of public/ a release never touches but for their deny rules and the sample config. */
    private const SITE_OWN = ['config', 'storage', 'uploads'];

    public function __construct(private readonly string $root, private readonly string $version)
    {
    }

    /**
     * What the zip holds, checked.
     *
     * @return Package
     * @throws ValidationException with the reason under "package"
     */
    public function inspect(string $zip): array
    {
        $archive = $this->open($zip);
        try {
            return $this->read($archive)[0];
        } finally {
            $archive->close();
        }
    }

    /**
     * Puts what the zip holds in place. The files it replaces are kept, with the number of migrations the database
     * had, so the site can go back while the database is as it was (previous(), back()).
     *
     * @return Package
     * @throws ValidationException with the reason under "package"
     */
    public function install(string $zip, int $migrations = 0): array
    {
        $archive = $this->open($zip);
        try {
            [$package, $base] = $this->read($archive);
            $work = $this->root . '/storage/packages/' . bin2hex(random_bytes(6));
            if (!@mkdir($work . '/new', 0775, true)) {
                throw self::refused('The package cannot be unpacked here.');
            }
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $name = (string) $archive->getNameIndex($index);
                // Folders come with their files; a release brings only what is in its public/.
                if (str_ends_with($name, '/') || !str_starts_with($name, $base)) {
                    continue;
                }
                $target = $work . '/new/' . substr($name, strlen($base));
                $folder = is_dir(dirname($target)) || @mkdir(dirname($target), 0775, true);
                if (!$folder || @file_put_contents($target, $archive->getStream($name) ?: '') === false) {
                    self::remove($work);
                    throw self::refused('The package cannot be unpacked here.');
                }
            }
        } finally {
            $archive->close();
        }
        try {
            $done = $this->swap($this->moves($package, $work . '/new'), $work . '/old');
            $previous = $this->previousFolder($package['kind'], $package['key']);
            self::remove($previous);
            // ponytail: without room for the old files the update stands, with no way back but the backup.
            $kept = (is_dir($work . '/old') || @mkdir($work . '/old', 0775, true)) && @rename($work . '/old', $previous);
            $kept && file_put_contents($previous . '/previous.json', json_encode(
                ['version' => $package['kind'] === 'release' ? $this->version : '', 'migrations' => $migrations, 'moves' => $done],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            ));
        } finally {
            self::remove($work);
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return $package;
    }

    /**
     * What the site can go back to, and how many migrations the database had then; null when there is none. The
     * version is known for a release only.
     *
     * @return array{version: string, migrations: int}|null
     */
    public function previous(string $kind = 'release', string $key = 'lumos'): ?array
    {
        $kept = json_decode((string) @file_get_contents($this->previousFolder($kind, $key) . '/previous.json'), true);

        return is_array($kept) && is_string($kept['version'] ?? null) && is_int($kept['migrations'] ?? null)
            ? ['version' => $kept['version'], 'migrations' => $kept['migrations']] : null;
    }

    /**
     * Puts back the files the last package of this module, theme or Lumos replaced, and takes away those it added.
     * Returns the version back, for a release.
     *
     * @throws ValidationException with the reason under "package"
     */
    public function back(string $kind = 'release', string $key = 'lumos'): string
    {
        $folder = $this->previousFolder($kind, $key);
        $kept = json_decode((string) @file_get_contents($folder . '/previous.json'), true);
        $previous = $this->previous($kind, $key) ?? throw self::refused('There is no earlier release to go back to.');
        $moves = [];
        foreach (is_array($kept['moves'] ?? null) ? $kept['moves'] : [] as $move) {
            [$index, $to, $existed] = is_array($move) && count($move) === 3 ? array_values($move) : [null, null, null];
            if (!is_int($index) || !is_string($to) || preg_match('#(^|/)\.\.(/|$)#', $to) === 1) {
                throw self::refused('There is no earlier release to go back to.');
            }
            $moves[] = [$existed === true ? $folder . '/' . $index : null, $this->root . '/' . $to];
        }
        $work = $this->root . '/storage/packages/' . bin2hex(random_bytes(6));
        try {
            $this->swap($moves, $work);
        } finally {
            self::remove($work);
        }
        self::remove($folder);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return $previous['version'];
    }

    /** Where the files a package replaced are kept: one place for Lumos, one for each module and theme. */
    private function previousFolder(string $kind, string $key): string
    {
        if ($kind === 'release') {
            return $this->root . '/storage/packages/previous';
        }
        if (!in_array($kind, ['module', 'theme'], true) || preg_match(self::KEY, $key) !== 1) {
            throw self::refused('There is no earlier release to go back to.');
        }

        return $this->root . '/storage/packages/previous-' . $kind . '-' . $key;
    }

    /** Where a package is unpacked, and a zip waits to be put in place. */
    public function workFolder(): string
    {
        return $this->root . '/storage/packages';
    }

    private function open(string $zip): \ZipArchive
    {
        $archive = new \ZipArchive();
        if (!is_file($zip) || $archive->open($zip, \ZipArchive::RDONLY) !== true) {
            throw self::refused('This is not a zip file.');
        }

        return $archive;
    }

    /**
     * @return array{Package, string} what the zip holds, and the folder inside it its files are under
     */
    private function read(\ZipArchive $archive): array
    {
        if ($archive->numFiles === 0 || $archive->numFiles > self::MAX_FILES) {
            throw self::refused('The zip is empty or holds too many files.');
        }
        $names = [];
        $bytes = 0;
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $stat = $archive->statIndex($index);
            $name = is_array($stat) ? (string) $stat['name'] : '';
            $archive->getExternalAttributesIndex($index, $system, $attributes);
            $link = $system === \ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000;
            // Relative, without backslashes, drive letters, control characters, or . and .. as a folder.
            $plain = preg_match('#^(?!/)(?:[^/\\\\:\x00-\x1f]+/)*[^/\\\\:\x00-\x1f]*$#u', $name) === 1
                && preg_match('#(^|/)\.\.?(/|$)#', $name) !== 1;
            if ($link || !$plain) {
                throw self::refused('The zip holds a link or a file name that is not safe.');
            }
            $bytes += is_array($stat) ? (int) $stat['size'] : 0;
            $names[$name] = true;
        }
        if ($bytes > self::MAX_BYTES) {
            throw self::refused('The zip is too large once unpacked.');
        }
        $top = explode('/', (string) array_key_first($names))[0];
        foreach (array_keys($names) as $name) {
            if (!str_starts_with($name, $top . '/') && $name !== $top) {
                throw self::refused('Put everything in one folder, named as the module or theme.');
            }
        }
        $base = $top . '/';
        $has = static fn (string $file): bool => isset($names[$base . $file]);
        $hidden = static fn (): bool => preg_grep('#(^|/)\.#', array_keys($names)) !== [];

        // A release: the repository with public/ in it, or public/ alone.
        $release = $has('public/index.php') && $has('public/src/App.php') ? $base . 'public/'
            : ($has('index.php') && $has('src/App.php') ? $base : null);
        if ($release !== null) {
            $code = (string) $archive->getFromName($release . 'src/App.php');
            $version = preg_match("/const VERSION = '([0-9]+\.[0-9]+\.[0-9]+[0-9A-Za-z.+-]*)'/", $code, $match) === 1 ? $match[1] : '';
            if ($version === '') {
                throw self::refused('This release does not say its version.');
            }
            if (version_compare($version, $this->version, '<')) {
                throw self::refused('This release is older than the one running.');
            }

            return [['kind' => 'release', 'key' => 'lumos', 'version' => $version], $release];
        }
        if ($hidden()) {
            throw self::refused('Hidden files such as .htaccess are not allowed in a module or theme.');
        }
        if (preg_match(self::KEY, $top) !== 1) {
            throw self::refused('Name the folder in the zip with small letters, digits and hyphens.');
        }
        if ($has('module.json')) {
            $manifest = Modules::manifest((string) $archive->getFromName($base . 'module.json'));
            if ($manifest === null || !$has('module.php')) {
                throw self::refused('The module needs a valid module.json and a module.php.');
            }

            return [['kind' => 'module', 'key' => $top, 'version' => $manifest['version']], $base];
        }
        if ($has('theme.json') && $has('layout.php')) {
            $manifest = json_decode((string) $archive->getFromName($base . 'theme.json'), true);
            if (!is_array($manifest)) {
                throw self::refused('The theme needs a valid theme.json.');
            }

            $version = is_string($manifest['version'] ?? null) ? $manifest['version'] : '';

            return [['kind' => 'theme', 'key' => $top, 'version' => $version], $base];
        }
        throw self::refused('The zip holds no module, theme or Lumos release.');
    }

    /**
     * Where each unpacked folder or file goes.
     *
     * @param Package $package
     * @return list<array{string, string}> from, to
     */
    private function moves(array $package, string $new): array
    {
        if ($package['kind'] !== 'release') {
            return [[$new, $this->root . '/' . $package['kind'] . 's/' . $package['key']]];
        }
        $moves = [];
        foreach (scandir($new) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            if (in_array($item, ['modules', 'themes', ...self::SITE_OWN], true) && is_dir($new . '/' . $item)) {
                foreach (scandir($new . '/' . $item) ?: [] as $inside) {
                    $keep = in_array($item, self::SITE_OWN, true)
                        ? in_array($inside, ['.htaccess', 'lumos-config.sample.php'], true)
                        : $inside !== '.' && $inside !== '..';
                    if ($keep) {
                        $moves[] = [$new . '/' . $item . '/' . $inside, $this->root . '/' . $item . '/' . $inside];
                    }
                }
                continue;
            }
            $moves[] = [$new . '/' . $item, $this->root . '/' . $item];
        }

        return $moves;
    }

    /**
     * Moves each one in, the one it replaces aside first, or only takes that away when there is nothing to move in;
     * on a failure, puts back those already moved. Returns each place changed, relative to the root: its number
     * among the moves, which is its name aside, and whether something was there before.
     *
     * @param list<array{string|null, string}> $moves
     * @return list<array{int, string, bool}>
     */
    private function swap(array $moves, string $aside): array
    {
        $done = [];
        try {
            foreach ($moves as $index => [$from, $to]) {
                $old = $aside . '/' . $index;
                if (file_exists($to)) {
                    if (!is_dir($aside) && !@mkdir($aside, 0775, true) || !@rename($to, $old)) {
                        throw self::refused('Lumos cannot write its own files here.');
                    }
                    $done[] = [$to, $old, true, $index];
                } else {
                    $done[] = [$to, $old, false, $index];
                }
                if ($from !== null && (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0775, true) || !@rename($from, $to))) {
                    throw self::refused('Lumos cannot write its own files here.');
                }
            }
        } catch (ValidationException $exception) {
            foreach (array_reverse($done) as [$to, $old, $existed]) {
                if (file_exists($to) && (!$existed || file_exists($old))) {
                    self::remove($to);
                }
                if ($existed) {
                    @rename($old, $to);
                }
            }
            throw $exception;
        }

        return array_map(fn (array $one): array => [$one[3], substr($one[0], strlen($this->root) + 1), $one[2]], $done);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $item) {
                if ($item !== '.' && $item !== '..') {
                    self::remove($path . '/' . $item);
                }
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }

    private static function refused(string $reason): ValidationException
    {
        return new ValidationException(['package' => $reason]);
    }
}
