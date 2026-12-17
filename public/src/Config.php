<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Exceptions\LumosException;

/**
 * config/lumos-config.php: the only settings that live in a file, because the
 * site cannot read its database without them. The installer writes it; every
 * other setting is changed in the admin and kept in the database.
 */
final class Config
{
    public const RELATIVE_PATH = '/config/lumos-config.php';

    /** @param array<string, mixed> $values */
    private function __construct(private readonly array $values)
    {
    }

    public static function path(string $root): string
    {
        return $root . self::RELATIVE_PATH;
    }

    public static function exists(string $root): bool
    {
        return is_file(self::path($root));
    }

    public static function load(string $root): self
    {
        $values = require self::path($root);
        if (!is_array($values) || !is_array($values['db'] ?? null)) {
            throw new LumosException('config/lumos-config.php is not a valid Lumos configuration file.');
        }

        /** @var array<string, mixed> $values */
        return new self($values);
    }

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        return new self($values);
    }

    /**
     * @return array{host: string, port: int, name: string, user: string, password: string, socket: string}
     */
    public function database(): array
    {
        $db = is_array($this->values['db'] ?? null) ? $this->values['db'] : [];

        return [
            'host' => (string) ($db['host'] ?? 'localhost'),
            'port' => (int) ($db['port'] ?? 3306),
            'name' => (string) ($db['name'] ?? ''),
            'user' => (string) ($db['user'] ?? ''),
            'password' => (string) ($db['password'] ?? ''),
            'socket' => (string) ($db['socket'] ?? ''),
        ];
    }

    /** False when the file says 'admin_allowlist' => false: the way back in for an owner locked out by the list. */
    public function adminAllowlist(): bool
    {
        return ($this->values['admin_allowlist'] ?? true) !== false;
    }

    /** False when the file says 'firewall' => false: request filtering (Firewall) is off. */
    public function firewall(): bool
    {
        return ($this->values['firewall'] ?? true) !== false;
    }

    /** 32 random bytes that encrypt the secrets kept in the database. */
    public function appKey(): string
    {
        return $this->key('app_key');
    }

    /** 32 random bytes mixed into the hash of every API token, kept out of the database. */
    public function tokenPepper(): string
    {
        return $this->key('token_pepper');
    }

    /**
     * Writes the file atomically and readable by the site's own user only.
     *
     * @param array<string, mixed> $values
     */
    public static function write(string $root, array $values): void
    {
        $content = "<?php\n\n"
            . "// Written by the Lumos installer. It holds the database password and the\n"
            . "// keys that protect secrets: keep it private and never commit it.\n"
            . "// Every other setting is changed in the admin.\n\n"
            . 'return ' . var_export($values, true) . ";\n";

        $path = self::path($root);
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporary, $content, LOCK_EX) === false) {
            throw new LumosException('Could not write config/lumos-config.php. Check that the config folder is writable.');
        }
        chmod($temporary, 0640);
        if (!rename($temporary, $path)) {
            unlink($temporary);
            throw new LumosException('Could not write config/lumos-config.php. Check that the config folder is writable.');
        }
    }

    public static function newKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    private function key(string $name): string
    {
        $value = (string) ($this->values[$name] ?? '');
        $raw = str_starts_with($value, 'base64:') ? base64_decode(substr($value, 7), true) : false;
        if ($raw === false || strlen($raw) !== 32) {
            throw new LumosException(sprintf('The %s in config/lumos-config.php is missing or damaged.', $name));
        }

        return $raw;
    }
}
