<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Updates;
use PHPUnit\Framework\TestCase;

/** The newest release, as GitHub lists it, taken only from the Lumos repository's own downloads. */
final class UpdatesTest extends TestCase
{
    private const ZIP = Updates::DOWNLOADS . 'v1.2.0/lumos-1.2.0.zip';

    public function testANewerReleaseIsFoundWithItsZip(): void
    {
        $feed = ['tag_name' => 'v1.2.0', 'assets' => [
            ['browser_download_url' => Updates::DOWNLOADS . 'v1.2.0/notes.txt'],
            ['browser_download_url' => self::ZIP],
        ]];

        self::assertSame(['version' => '1.2.0', 'zip' => self::ZIP], $this->updates($feed, '1.1.0')->latest());
        self::assertNull($this->updates($feed, '1.2.0')->latest(), 'Up to date.');
    }

    public function testAFeedThatCannotBeTrustedIsRefused(): void
    {
        $refused = fn (mixed $feed): string => $this->reason(fn () => $this->updates($feed, '1.0.0')->latest());

        self::assertSame('The releases cannot be read now. Try again later.', $refused(null));
        self::assertSame('The latest release has no package to install.', $refused(['tag_name' => 'v2.0.0', 'assets' => [
            ['browser_download_url' => 'https://example.com/lumos-2.0.0.zip'],
        ]]));
        self::assertSame('The latest release has no package to install.', $refused(['tag_name' => 'latest', 'assets' => [
            ['browser_download_url' => self::ZIP],
        ]]));
    }

    public function testOnlyTheRepositorysOwnDownloadsAreFetched(): void
    {
        $asked = [];
        $updates = new Updates(static function (string $url, ?string $file) use (&$asked): string {
            $asked[] = $url;
            file_put_contents((string) $file, 'zip');

            return '';
        }, '1.0.0');
        $file = sys_get_temp_dir() . '/lumos-update-' . bin2hex(random_bytes(4)) . '.zip';

        $updates->download(self::ZIP, $file);
        self::assertSame('zip', file_get_contents($file));
        unlink($file);
        self::assertSame(
            'The release cannot be downloaded now. Try again later.',
            $this->reason(fn () => $updates->download('https://example.com/lumos.zip', $file)),
        );
        self::assertSame([self::ZIP], $asked);
    }

    private function updates(mixed $feed, string $version): Updates
    {
        return new Updates(
            static fn (string $url, ?string $file): ?string => $url === Updates::FEED && $feed !== null ? json_encode($feed) ?: null : null,
            $version,
        );
    }

    private function reason(\Closure $call): string
    {
        try {
            $call();
        } catch (ValidationException $exception) {
            return $exception->errors['update'] ?? '';
        }
        self::fail('Not refused');
    }
}
