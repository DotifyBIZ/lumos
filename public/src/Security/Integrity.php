<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security;

/**
 * Lumos's own files checked against the list its release carries (src/checksums.sha256, "sha256sum" lines for
 * public/…, written by the Release workflow). It reports the files that changed or are gone, and PHP files that
 * the release does not have in the folders that hold only Lumos's code, or anywhere in uploads. A copy from git has
 * no list, so there is nothing to check against.
 */
final class Integrity
{
    public const LIST = 'src/checksums.sha256';

    /** Folders that hold only Lumos's code: a PHP file in them that the list does not name was put there. */
    private const OWN = ['src', 'views', 'lang', 'database', 'uploads'];

    private const CODE = '/\.(php[0-9]?|phtml|phar|pht)$/i';

    public function __construct(private readonly string $root)
    {
    }

    /** @return array{changed: list<string>, missing: list<string>, added: list<string>}|null null without a list */
    public function check(): ?array
    {
        $lines = is_file($this->root . '/' . self::LIST) ? file($this->root . '/' . self::LIST, FILE_IGNORE_NEW_LINES) : false;
        if ($lines === false) {
            return null;
        }
        $listed = [];
        foreach ($lines as $line) {
            $found = preg_match('#^([0-9a-f]{64}) [ *]public/([^\0]+)$#', $line, $match) === 1;
            if ($found && !in_array('..', explode('/', $match[2]), true)) {
                $listed[$match[2]] = $match[1];
            }
        }

        $changed = [];
        $missing = [];
        foreach ($listed as $path => $hash) {
            $file = $this->root . '/' . $path;
            if (!is_file($file)) {
                $missing[] = $path;
            } elseif (hash_file('sha256', $file) !== $hash) {
                $changed[] = $path;
            }
        }

        $added = [];
        foreach (scandir($this->root) ?: [] as $name) {
            if (is_file($this->root . '/' . $name) && preg_match(self::CODE, $name) === 1 && !isset($listed[$name])) {
                $added[] = $name;
            }
        }
        foreach (self::OWN as $folder) {
            if (!is_dir($this->root . '/' . $folder)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->root . '/' . $folder, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                $path = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($this->root . '/' . $folder) + 1));
                if ($file->isFile() && preg_match(self::CODE, $path) === 1 && !isset($listed[$path])) {
                    $added[] = $path;
                }
            }
        }
        sort($changed);
        sort($missing);
        sort($added);

        return ['changed' => $changed, 'missing' => $missing, 'added' => $added];
    }
}
