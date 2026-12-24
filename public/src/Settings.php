<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Security\Crypto;

/**
 * Every setting the owner changes in the admin, stored as JSON in the settings
 * table and read once per request. Secrets are stored encrypted and are never
 * sent back to the browser.
 */
final class Settings
{
    /** @var array<string, mixed>|null */
    private ?array $values = null;

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
    ) {
    }

    public function get(string $name, mixed $default = null): mixed
    {
        $values = $this->load();

        return array_key_exists($name, $values) ? $values[$name] : $default;
    }

    public function string(string $name, string $default = ''): string
    {
        $value = $this->get($name, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    public function int(string $name, int $default = 0): int
    {
        $value = $this->get($name, $default);

        return is_numeric($value) ? (int) $value : $default;
    }

    public function bool(string $name, bool $default = false): bool
    {
        $value = $this->get($name, $default);

        return is_bool($value) ? $value : $default;
    }

    /** @return list<string> */
    public function list(string $name): array
    {
        $value = $this->get($name, []);

        return is_array($value) ? array_values(array_filter(array_map(
            static fn (mixed $item): string => is_scalar($item) ? (string) $item : '',
            $value,
        ), static fn (string $item): bool => $item !== '')) : [];
    }

    public function set(string $name, mixed $value): void
    {
        $this->db->run(
            'INSERT INTO settings (name, value, updated_at) VALUES (:name, :value, :now)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)',
            [
                'name' => $name,
                'value' => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'now' => Database::now(),
            ],
        );
        $this->values = null;
    }

    public function secret(string $name): ?string
    {
        $stored = $this->get($name);

        return is_string($stored) && $stored !== '' ? $this->crypto->decrypt($stored) : null;
    }

    public function hasSecret(string $name): bool
    {
        $stored = $this->get($name);

        return is_string($stored) && $stored !== '';
    }

    /** An empty value removes the secret. */
    public function setSecret(string $name, string $plaintext): void
    {
        $this->set($name, $plaintext === '' ? '' : $this->crypto->encrypt($plaintext));
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        if ($this->values === null) {
            // Kept only once read: a failed read must not leave the defaults standing in for the real settings.
            $values = [];
            foreach ($this->db->all('SELECT name, value FROM settings') as $row) {
                $values[(string) $row['name']] = json_decode((string) $row['value'], true);
            }
            $this->values = $values;
        }

        return $this->values;
    }
}
