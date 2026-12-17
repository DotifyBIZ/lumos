<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Newer releases of Lumos, as GitHub lists them: checked when an owner asks, and downloaded for Packages to put
 * in place. Only a zip attached to a release of the Lumos repository is taken, so what the feed says cannot send
 * the download anywhere else.
 */
final class Updates
{
    public const FEED = 'https://api.github.com/repos/DotifyBIZ/lumos/releases/latest';

    public const DOWNLOADS = 'https://github.com/DotifyBIZ/lumos/releases/download/';

    /**
     * @param \Closure(string, string|null): ?string $fetch reads an address over HTTPS: into the file when one is
     *                                                     given, returning '', or as the text it returns; null when it fails
     */
    public function __construct(private readonly \Closure $fetch, private readonly string $version)
    {
    }

    /**
     * The newest release, when it is newer than the one running.
     *
     * @return array{version: string, zip: string}|null
     * @throws ValidationException with the reason under "update"
     */
    public function latest(): ?array
    {
        $release = json_decode((string) ($this->fetch)(self::FEED, null), true);
        if (!is_array($release) || !is_string($release['tag_name'] ?? null)) {
            throw new ValidationException(['update' => 'The releases cannot be read now. Try again later.']);
        }
        $version = ltrim($release['tag_name'], 'v');
        $zip = null;
        foreach (is_array($release['assets'] ?? null) ? $release['assets'] : [] as $asset) {
            $url = is_array($asset) && is_string($asset['browser_download_url'] ?? null) ? $asset['browser_download_url'] : '';
            if (str_starts_with($url, self::DOWNLOADS) && str_ends_with($url, '.zip')) {
                $zip = $url;
                break;
            }
        }
        if (preg_match('/^\d+\.\d+\.\d+[0-9A-Za-z.+-]*$/', $version) !== 1 || $zip === null) {
            throw new ValidationException(['update' => 'The latest release has no package to install.']);
        }

        return version_compare($version, $this->version, '>') ? ['version' => $version, 'zip' => $zip] : null;
    }

    /** @throws ValidationException with the reason under "update" */
    public function download(string $zip, string $file): void
    {
        if (!str_starts_with($zip, self::DOWNLOADS) || ($this->fetch)($zip, $file) === null || !is_file($file)) {
            @unlink($file);
            throw new ValidationException(['update' => 'The release cannot be downloaded now. Try again later.']);
        }
    }

    /**
     * Reads over HTTPS only, following GitHub's redirects to its file storage.
     *
     * @return \Closure(string, string|null): ?string
     */
    public static function curl(): \Closure
    {
        return static function (string $url, ?string $file): ?string {
            $curl = curl_init($url);
            $out = $file === null ? null : fopen($file, 'wb');
            curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => $file === null ? 20 : 300,
                CURLOPT_USERAGENT => 'Lumos',
                CURLOPT_HTTPHEADER => $file === null ? ['Accept: application/vnd.github+json'] : [],
                CURLOPT_MAXFILESIZE => Packages::MAX_BYTES,
            ] + ($out === null || $out === false ? [CURLOPT_RETURNTRANSFER => true] : [CURLOPT_FILE => $out]));
            $body = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            is_resource($out) && fclose($out);
            if ($status !== 200 || $body === false) {
                return null;
            }

            return is_string($body) ? $body : '';
        };
    }
}
