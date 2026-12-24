<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Exceptions\LumosException;

/** A folder on an SFTP server, through PHP's ssh2 extension, signed in with a password once the server's key matches. */
final class SftpStore implements RemoteStore
{
    /** @var resource|null */
    private $sftp = null;

    private string $folder = '';

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly string $directory,
        private readonly string $fingerprint,
    ) {
    }

    public static function available(): bool
    {
        return extension_loaded('ssh2');
    }

    public function put(string $file, string $name): void
    {
        $sftp = $this->connect();
        // Written under another name and renamed, so a copy cut short is never taken for a whole one.
        $part = $this->path($name . '.part');
        $in = @fopen($file, 'rb');
        $out = @fopen($part, 'wb');
        if ($in === false || $out === false || @stream_copy_to_stream($in, $out) === false) {
            throw new LumosException('The file could not be written there.');
        }
        fclose($in);
        fclose($out);
        @ssh2_sftp_unlink($sftp, $this->folder . '/' . $name);
        if (!@ssh2_sftp_rename($sftp, $this->folder . '/' . $name . '.part', $this->folder . '/' . $name)) {
            throw new LumosException('The file could not be written there.');
        }
    }

    public function names(): array
    {
        $this->connect();
        $names = [];
        foreach (@scandir($this->path('')) ?: [] as $name) {
            if (is_file($this->path($name))) {
                $names[] = $name;
            }
        }

        return $names;
    }

    public function delete(string $name): void
    {
        if (!@ssh2_sftp_unlink($this->connect(), $this->folder . '/' . $name)) {
            throw new LumosException('An old copy could not be removed.');
        }
    }

    /** @return resource */
    private function connect()
    {
        if ($this->sftp !== null) {
            return $this->sftp;
        }
        $ssh = @ssh2_connect($this->host, $this->port);
        if ($ssh === false) {
            throw new LumosException('The copy could not reach the server.');
        }
        $key = @ssh2_fingerprint($ssh, SSH2_FINGERPRINT_SHA1 | SSH2_FINGERPRINT_HEX);
        if ($this->fingerprint === '' || !is_string($key) || !hash_equals($this->fingerprint, strtolower($key))) {
            throw new LumosException('The server\'s key does not match the fingerprint.');
        }
        if (!@ssh2_auth_password($ssh, $this->user, $this->password)) {
            throw new LumosException('The server refused the sign-in.');
        }
        $sftp = @ssh2_sftp($ssh);
        $folder = $sftp === false ? false : @ssh2_sftp_realpath($sftp, $this->directory === '' ? '.' : $this->directory);
        if ($sftp === false || $folder === false) {
            throw new LumosException('The folder cannot be opened there.');
        }
        $this->folder = rtrim($folder, '/');

        return $this->sftp = $sftp;
    }

    private function path(string $name): string
    {
        return 'ssh2.sftp://' . (int) $this->sftp . $this->folder . '/' . $name;
    }
}
