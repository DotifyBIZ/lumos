<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Packages;
use PHPUnit\Framework\TestCase;

/** Zips of modules, themes and releases: refused with a reason when unsafe, put in place whole or not at all. */
final class PackagesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/lumos-packages-' . bin2hex(random_bytes(4));
        $this->files([
            'index.php' => 'old',
            'src/App.php' => "<?php const VERSION = '1.0.0';",
            'src/Gone.php' => 'old',
            'config/lumos-config.php' => 'secret',
            'uploads/photo.jpg' => 'photo',
            'modules/other/module.json' => '{}',
            'modules/calculator/module.json' => 'old',
            'storage/.htaccess' => 'deny',
        ]);
    }

    protected function tearDown(): void
    {
        @chmod($this->root . '/modules', 0775);
        self::remove($this->root);
    }

    public function testAnUnsafeOrUnknownZipIsRefusedWithAReason(): void
    {
        $module = ['hello/module.json' => '{"name": "Hello", "version": "1.0.0"}', 'hello/module.php' => '<?php return fn () => null;'];
        $cases = [
            'This is not a zip file.' => null,
            'The zip holds a link or a file name that is not safe.' => ['hello/../../index.php' => 'x'] + $module,
            'Hidden files such as .htaccess are not allowed in a module or theme.' => ['hello/.htaccess' => 'Allow from all'] + $module,
            'Put everything in one folder, named as the module or theme.' => ['other/x.txt' => 'x'] + $module,
            'Name the folder in the zip with small letters, digits and hyphens.' => ['Hello World/module.json' => '{}'],
            'The module needs a valid module.json and a module.php.' => ['hello/module.json' => '{"name": "Hi"}', 'hello/module.php' => ''],
            'The zip holds no module, theme or Lumos release.' => ['hello/readme.txt' => 'hi'],
            'This release is older than the one running.' => [
                'lumos/public/index.php' => '', 'lumos/public/src/App.php' => "const VERSION = '0.9.0';",
            ],
        ];
        foreach ($cases as $reason => $files) {
            $zip = $files === null ? $this->plain('not a zip') : $this->zip($files);
            try {
                (new Packages($this->root, '1.0.0'))->install($zip);
                self::fail('Taken: ' . $reason);
            } catch (ValidationException $exception) {
                self::assertSame($reason, $exception->errors['package']);
            }
        }
        $link = $this->zip($module, 'hello/link');
        $this->expectExceptionObject(new ValidationException(['package' => 'The zip holds a link or a file name that is not safe.']));
        (new Packages($this->root, '1.0.0'))->install($link);
    }

    public function testAModuleIsPutInPlaceAndReplacesTheOldOneWhole(): void
    {
        $package = (new Packages($this->root, '1.0.0'))->install($this->zip([
            'calculator/module.json' => '{"name": "Calculator", "version": "2.0.0"}',
            'calculator/module.php' => '<?php return fn () => null;',
            'calculator/assets/calculator.js' => '//',
        ]));

        self::assertSame(['kind' => 'module', 'key' => 'calculator', 'version' => '2.0.0'], $package);
        self::assertStringContainsString('2.0.0', (string) file_get_contents($this->root . '/modules/calculator/module.json'));
        self::assertFileExists($this->root . '/modules/calculator/assets/calculator.js');
        self::assertFileExists($this->root . '/modules/other/module.json', 'Others stay.');
        $left = array_values(array_diff(scandir($this->root . '/storage/packages') ?: [], ['.', '..']));
        self::assertSame(['previous-module-calculator'], $left, 'Only the one replaced, to go back to.');
    }

    public function testAModuleCanGoBackToTheOneBefore(): void
    {
        $packages = new Packages($this->root, '1.0.0');
        $calculator = ['calculator/module.json' => '{"name": "Calculator", "version": "2.0.0"}', 'calculator/module.php' => ''];
        $packages->install($this->zip($calculator), 7);
        $packages->install($this->zip(['hello/module.json' => '{"name": "Hello", "version": "1.0.0"}', 'hello/module.php' => '']));
        self::assertSame(['version' => '', 'migrations' => 7], $packages->previous('module', 'calculator'));
        self::assertNull($packages->previous(), 'Lumos itself has nothing to go back to.');

        $packages->back('module', 'calculator');
        $packages->back('module', 'hello');
        self::assertSame('old', file_get_contents($this->root . '/modules/calculator/module.json'));
        self::assertDirectoryDoesNotExist($this->root . '/modules/hello', 'A new one goes.');
        self::assertNull($packages->previous('module', 'calculator'));
        $this->expectExceptionObject(new ValidationException(['package' => 'There is no earlier release to go back to.']));
        $packages->back('module', '../x');
    }

    public function testAReleaseReplacesLumosAndLeavesTheSiteItsOwnFiles(): void
    {
        $package = (new Packages($this->root, '1.0.0'))->install($this->release());

        self::assertSame(['kind' => 'release', 'key' => 'lumos', 'version' => '1.1.0'], $package);
        self::assertSame('new', file_get_contents($this->root . '/index.php'));
        self::assertFileDoesNotExist($this->root . '/src/Gone.php', 'Lumos\'s own folders are replaced whole.');
        self::assertSame('secret', file_get_contents($this->root . '/config/lumos-config.php'));
        self::assertSame('deny all', file_get_contents($this->root . '/config/.htaccess'));
        self::assertFileExists($this->root . '/uploads/photo.jpg');
        self::assertFileDoesNotExist($this->root . '/uploads/planted.php');
        self::assertFileExists($this->root . '/modules/other/module.json');
        self::assertSame('new', file_get_contents($this->root . '/modules/calculator/module.json'));
        self::assertSame([], array_values(array_diff(
            scandir($this->root) ?: [],
            ['.', '..', 'index.php', 'src', 'config', 'modules', 'storage', 'uploads'],
            preg_grep('/^upload-/', scandir($this->root) ?: []) ?: [],
        )), 'Nothing outside the release\'s public/ comes in.');
    }

    public function testTheSiteCanGoBackToTheReleaseBefore(): void
    {
        $packages = new Packages($this->root, '1.0.0');
        self::assertNull($packages->previous());
        $packages->install($this->release(), 42);
        self::assertSame(['index.php', 'src', 'config', 'modules', 'storage', 'uploads'], array_values(array_filter(
            ['index.php', 'src', 'config', 'modules', 'storage', 'uploads', 'tests', 'Test.php'],
            fn (string $item): bool => file_exists($this->root . '/' . $item),
        )), 'Nothing outside the release\'s public/ comes in.');
        self::assertSame(['version' => '1.0.0', 'migrations' => 42], $packages->previous());

        self::assertSame('1.0.0', (new Packages($this->root, '1.1.0'))->back());
        self::assertSame('old', file_get_contents($this->root . '/index.php'));
        self::assertFileExists($this->root . '/src/Gone.php');
        self::assertFileDoesNotExist($this->root . '/config/.htaccess', 'What the release added goes.');
        self::assertSame('secret', file_get_contents($this->root . '/config/lumos-config.php'));
        self::assertSame('old', file_get_contents($this->root . '/modules/calculator/module.json'));
        self::assertNull($packages->previous());
        $this->expectExceptionObject(new ValidationException(['package' => 'There is no earlier release to go back to.']));
        $packages->back();
    }

    public function testAReleaseThatCannotBeWrittenWholeLeavesTheSiteAsItWas(): void
    {
        // The calculator cannot be moved aside: on Windows, a file in it is open; elsewhere, its folder is read-only.
        $open = fopen($this->root . '/modules/calculator/module.json', 'r');
        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($this->root . '/modules', 0555);
        }
        try {
            (new Packages($this->root, '1.0.0'))->install($this->release());
            self::fail('Installed');
        } catch (ValidationException $exception) {
            self::assertSame('Lumos cannot write its own files here.', $exception->errors['package']);
        } finally {
            is_resource($open) && fclose($open);
        }

        self::assertSame('old', file_get_contents($this->root . '/index.php'), 'Moved before the failure, and back.');
        self::assertFileExists($this->root . '/src/Gone.php');
        self::assertFileDoesNotExist($this->root . '/config/.htaccess');
        self::assertSame('old', file_get_contents($this->root . '/modules/calculator/module.json'));
    }

    private function release(): string
    {
        return $this->zip([
            'lumos-1.1.0/public/index.php' => 'new',
            'lumos-1.1.0/public/src/App.php' => "<?php const VERSION = '1.1.0';",
            'lumos-1.1.0/public/config/.htaccess' => 'deny all',
            'lumos-1.1.0/public/config/lumos-config.php' => 'theirs',
            'lumos-1.1.0/public/uploads/planted.php' => '<?php',
            'lumos-1.1.0/public/modules/calculator/module.json' => 'new',
            'lumos-1.1.0/tests/AppTest.php' => '<?php',
        ]);
    }

    /** @param array<string, string> $files */
    private function zip(array $files, ?string $link = null): string
    {
        $path = $this->root . '/upload-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        if ($link !== null) {
            $zip->addFromString($link, '/etc/passwd');
            $zip->setExternalAttributesName($link, \ZipArchive::OPSYS_UNIX, (0120777 << 16));
        }
        $zip->close();

        return $path;
    }

    private function plain(string $content): string
    {
        $path = $this->root . '/upload-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($path, $content);

        return $path;
    }

    /** @param array<string, string> $files */
    private function files(array $files): void
    {
        foreach ($files as $name => $content) {
            @mkdir(dirname($this->root . '/' . $name), 0775, true);
            file_put_contents($this->root . '/' . $name, $content);
        }
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $item) {
                if ($item !== '.' && $item !== '..') {
                    self::remove($path . '/' . $item);
                }
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }
}
