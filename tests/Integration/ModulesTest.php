<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Modules: found in their folder, turned on with their data, and gone again when turned off. */
#[RunTestsInSeparateProcesses]
final class ModulesTest extends DatabaseTestCase
{
    private string $folder;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->folder = sys_get_temp_dir() . '/lumos-modules-' . bin2hex(random_bytes(4));
        $this->module('calculator', '{"name": "Kalkulator", "version": "1.2.0", "description": "Ceny"}', <<<'PHP'
            <?php
            return static function (Dotify\Lumos\App $app): void {
                $app->events->on('routes.register', static function (array $payload): void {
                    $payload['router']->get('/kalkulator', static fn () => Dotify\Lumos\Http\Response::html('<p>Kalkulator</p>'));
                });
                $app->events->addFilter('permissions', static fn (array $groups): array => $groups
                    + ['Kalkulator' => ['calculator.edit' => 'Edit prices']]);
            };
            PHP);
        mkdir($this->folder . '/calculator/database/migrations', 0777, true);
        file_put_contents(
            $this->folder . '/calculator/database/migrations/20270101000000_create_prices.sql',
            "CREATE TABLE calculator_prices (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB;\n",
        );
        $this->module('broken', '{"name": "Zepsuty", "version": "1.0"}', "<?php\nthrow new RuntimeException('Nie działa.');\n");
        $this->module('unnamed', '{"version": "1.0"}', "<?php\nreturn static fn () => null;\n");
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($this->folder);
    }

    public function testAModuleTurnedOnAddsItsAddressesAndTurnedOffTakesThemAway(): void
    {
        $modules = $this->app()->modules()->all();
        self::assertSame(['Kalkulator', 'unnamed', 'Zepsuty'], array_column($modules, 'name'), 'by name');
        self::assertSame('module.json is missing or not valid.', $modules[1]['error']);
        self::assertSame(404, $this->get('/kalkulator')->status);

        $this->app()->modules()->enable('calculator');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM calculator_prices'), 'its data is set up');
        self::assertSame(200, $this->get('/kalkulator')->status);
        $app = $this->app();
        $this->get('/', $app);
        self::assertContains('calculator.edit', Permissions::keys($app->events));
        self::assertArrayHasKey('calculator:20270101000000_create_prices', array_flip(array_map(
            strval(...),
            array_column(self::$db->all('SELECT version FROM schema_migrations'), 'version'),
        )));

        $this->app()->modules()->disable('calculator');
        self::assertSame(404, $this->get('/kalkulator')->status);
        $app = $this->app();
        $this->get('/', $app);
        self::assertNotContains('calculator.edit', Permissions::keys($app->events));
    }

    public function testAModuleThatFailsIsLeftOutAndTheSiteGoesOn(): void
    {
        $this->app()->modules()->enable('broken');
        $this->app()->modules()->enable('calculator');

        self::assertSame(200, $this->get('/kalkulator')->status);
    }

    private function app(): App
    {
        $app = new App(LUMOS_ROOT, self::config());
        $app->modulesDirectory = $this->folder;

        return $app;
    }

    private function get(string $path, ?App $app = null): Response
    {
        return ($app ?? $this->app())->handle(new Request('GET', $path, ''));
    }

    private function module(string $key, string $manifest, string $code): void
    {
        mkdir($this->folder . '/' . $key, 0777, true);
        file_put_contents($this->folder . '/' . $key . '/module.json', $manifest);
        file_put_contents($this->folder . '/' . $key . '/module.php', $code);
    }
}
