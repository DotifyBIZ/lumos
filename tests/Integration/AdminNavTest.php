<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** The admin menu: short sections in a fixed order, the current page's section open, old module groups mapped. */
#[RunTestsInSeparateProcesses]
final class AdminNavTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
        $this->app->events->addFilter('admin.nav', static fn (array $items): array => [...$items,
            ['group' => 'System', 'label' => 'Old system item', 'path' => '/admin/old-system', 'icon' => 'cog', 'permission' => null],
            ['group' => 'Content', 'label' => 'Old content item', 'path' => '/admin/old-content', 'icon' => 'folder', 'permission' => null],
            ['group' => 'Kalkulator', 'label' => 'Own section item', 'path' => '/admin/own', 'icon' => 'folder', 'permission' => null],
        ]);
        $owner = (int) (new Roles(self::$db))->idOf('owner');
        $id = $this->app->users()->create('o@example.com', 'Owner', $owner, 'correct horse battery staple');
        $user = $this->app->users()->find($id) ?? self::fail();
        $this->get('/admin/login');
        $this->app->auth()->login($user, 'password');
    }

    public function testSectionsComeInOrderWithTheirItems(): void
    {
        $sections = $this->sections($this->get('/admin')->body);

        self::assertSame(['content', 'site', 'people', 'settings', 'maintenance', 'Kalkulator'], array_keys($sections));
        self::assertSame(['Pages', 'Posts', 'Media', 'Comments', 'Submissions', 'Old content item'], $sections['content']);
        self::assertSame(['Menus', 'Brand', 'Theme parts', 'Redirects', 'Site search'], $sections['site']);
        self::assertSame(['Users', 'Roles', 'Visitor accounts'], $sections['people']);
        self::assertSame(
            ['Settings', 'Mail', 'Cookies', 'Privacy', 'Security', 'Content types', 'Modules', 'Old system item'],
            $sections['settings'],
        );
        self::assertSame(
            ['Health', 'Backups', 'Activity', 'Import', 'Link check', 'Packages', 'Nox', 'API tokens'],
            $sections['maintenance'],
        );
    }

    public function testOnlyTheCurrentSectionAndTheDefaultsAreOpen(): void
    {
        self::assertSame(['content', 'site'], $this->open($this->get('/admin')->body));
        self::assertSame(['content', 'site', 'maintenance'], $this->open($this->get('/admin/backups')->body));
    }

    public function testTheTopBarHasASearchToggleForPhones(): void
    {
        $body = $this->get('/admin')->body;

        self::assertMatchesRegularExpression('#<button[^>]*data-search-toggle[^>]*aria-label="Search"#', $body);
        self::assertStringContainsString('id="admin-find-form"', $body);
    }

    public function testOnlyTheClosestItemIsCurrent(): void
    {
        preg_match_all('#href="([^"]+)" aria-current="page"#', $this->get('/admin/import/links')->body, $current);

        self::assertSame(['/admin/import/links'], $current[1]);
    }

    /** @return array<string, list<string>> */
    private function sections(string $html): array
    {
        $pattern = '#<details class="sidebar__section" data-nav-group="([^"]+)"[^>]*>(.*?)</details>#s';
        preg_match_all($pattern, $html, $found, PREG_SET_ORDER);
        $out = [];
        foreach ($found as $one) {
            preg_match_all('#<a class="sidebar__link"[^>]*>\s*<svg.*?</svg>\s*([^<]+?)\s*</a>#s', $one[2], $labels);
            $out[$one[1]] = $labels[1];
        }

        return $out;
    }

    /** @return list<string> */
    private function open(string $html): array
    {
        preg_match_all('#<details class="sidebar__section" data-nav-group="([^"]+)" open>#', $html, $found);

        return $found[1];
    }

    private function get(string $path): Response
    {
        return $this->app->handle(new Request('GET', $path, ''));
    }
}
