<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Schedule;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\PageCache;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Entries published and unpublished on the dates their editors set. */
#[RunTestsInSeparateProcesses]
final class ScheduleTest extends DatabaseTestCase
{
    private const NOW = '2026-12-24 12:00:00';

    private App $app;

    private string $directory;

    protected function setUp(): void
    {
        (new \Dotify\Lumos\Database\Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->directory = sys_get_temp_dir() . '/lumos-schedule-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->app = new App(LUMOS_ROOT, self::config());
        $this->app->pageCache = new PageCache($this->directory);
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->settings()->set('content.locales', ['pl']);
        $this->app->settings()->set('site.locale', 'pl');
    }

    protected function tearDown(): void
    {
        (new PageCache($this->directory))->clear();
        @unlink($this->directory . '/cleared');
        @rmdir($this->directory);
    }

    public function testADueEntryIsPublishedOnItsDateAndTheCachedPagesAreCleared(): void
    {
        $due = $this->entry('Due', ['publish_at' => '2026-12-24 11:30:00']);
        $later = $this->entry('Later', ['publish_at' => '2026-12-25 08:00:00']);
        file_put_contents($this->directory . '/page.json', '{}');

        self::assertSame(1, (new Schedule($this->app))->apply(self::NOW));

        $live = $this->reload($due);
        self::assertSame(Entries::PUBLISHED, $live->status);
        self::assertSame('2026-12-24 11:30:00', $live->publishedAt);
        self::assertNull($live->publishAt);
        self::assertFileDoesNotExist($this->directory . '/page.json');
        $untouched = $this->reload($later);
        self::assertSame([Entries::DRAFT, '2026-12-25 08:00:00'], [$untouched->status, $untouched->publishAt]);
        $log = self::$db->all("SELECT action, subject FROM audit_log WHERE action = 'page.published'");
        self::assertSame([['action' => 'page.published', 'subject' => 'content:' . $due->id]], $log);
    }

    public function testADueEntryIsTakenDownAndOneNotDueIsLeftLive(): void
    {
        $due = $this->entry('Due', ['status' => 'published', 'unpublish_at' => '2026-12-24 11:59:00'], 'post');
        $later = $this->entry('Later', ['status' => 'published', 'unpublish_at' => '2026-12-31 00:00:00']);

        (new Schedule($this->app))->apply(self::NOW);

        $down = $this->reload($due);
        self::assertSame([Entries::DRAFT, null], [$down->status, $down->unpublishAt]);
        self::assertSame(Entries::PUBLISHED, $this->reload($later)->status);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'post.unpublished'"));
    }

    public function testNothingDueChangesNothingAndLeavesThePagesCached(): void
    {
        $this->entry('Later', ['publish_at' => '2026-12-25 08:00:00']);
        file_put_contents($this->directory . '/page.json', '{}');

        self::assertSame(0, (new Schedule($this->app))->apply(self::NOW));
        self::assertFileExists($this->directory . '/page.json');
    }

    public function testWithReviewsOnAnAuthorWhoMayNotPublishHasTheChangeHeldForReview(): void
    {
        $this->app->settings()->set('content.review', true);
        $author = $this->user('author');
        $editor = $this->user('editor');
        $held = $this->entry('Held', ['publish_at' => '2026-12-24 10:00:00'], 'page', $author);
        $allowed = $this->entry('Allowed', ['publish_at' => '2026-12-24 10:00:00'], 'page', $editor);
        $live = $this->entry('Live', ['status' => 'published', 'unpublish_at' => '2026-12-24 10:00:00'], 'page', $author);

        self::assertSame(3, (new Schedule($this->app))->apply(self::NOW));

        $waiting = $this->reload($held);
        self::assertSame(Entries::DRAFT, $waiting->status);
        self::assertSame(['status' => 'published'], $waiting->pending);
        self::assertSame($author, $waiting->pendingBy);
        self::assertNull($waiting->publishAt);
        self::assertSame(Entries::PUBLISHED, $this->reload($allowed)->status);
        $stays = $this->reload($live);
        self::assertSame([Entries::PUBLISHED, ['status' => 'draft']], [$stays->status, $stays->pending]);
        self::assertSame(2, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'page.submitted'"));

        // Not again while it waits.
        self::assertSame(0, (new Schedule($this->app))->apply(self::NOW));
    }

    public function testTheUnpublishTimeMustFollowThePublishTime(): void
    {
        $this->expectException(ValidationException::class);
        $this->entry('Backwards', ['publish_at' => '2026-12-25 08:00:00', 'unpublish_at' => '2026-12-25 07:00:00']);
    }

    public function testADateMustBeValid(): void
    {
        try {
            $this->entry('Broken', ['publish_at' => 'tomorrow']);
            self::fail('Accepted.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('publish_at', $exception->errors);
        }
    }

    /** @param array<string, mixed> $input */
    private function entry(string $title, array $input, string $type = 'page', ?int $author = null): Entry
    {
        return $this->app->entries()->create($type, 'pl', ['title' => $title] + $input, $author);
    }

    private function reload(Entry $entry): Entry
    {
        return $this->app->entries()->find($entry->id) ?? self::fail('Gone.');
    }

    private function user(string $role): int
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);

        return $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
    }
}
