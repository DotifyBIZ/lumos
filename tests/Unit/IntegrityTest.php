<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Security\Integrity;
use PHPUnit\Framework\TestCase;

final class IntegrityTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/lumos-integrity-' . bin2hex(random_bytes(4));
        $files = [
            'index.php' => '<?php',
            'src/App.php' => '<?php // app',
            'views/home.php' => '<?php // home',
            'assets/site.css' => 'body{}',
            'themes/default/theme.json' => '{}',
        ];
        $list = '';
        foreach ($files as $path => $content) {
            $this->write($path, $content);
            $list .= hash('sha256', $content) . '  public/' . $path . "\n";
        }
        // Written by sha256sum on Windows: "*" marks binary mode.
        $list .= hash('sha256', 'x') . " *public/../outside.txt\n";
        $this->write(Integrity::LIST, $list);
        // The site's own: a theme, a config and a photo are not Lumos's code.
        $this->write('themes/mine/theme.php', '<?php');
        $this->write('config/lumos-config.php', '<?php');
        $this->write('uploads/photo.jpg', 'jpg');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testFilesAsReleasedPass(): void
    {
        self::assertSame(['changed' => [], 'missing' => [], 'added' => []], (new Integrity($this->root))->check());
    }

    public function testAChangedMissingOrAddedFileIsReported(): void
    {
        $this->write('src/App.php', '<?php // changed');
        unlink($this->root . '/views/home.php');
        $this->write('uploads/2026/12/shell.PHP', '<?php');
        $this->write('src/Extra.phtml', '<?php');
        $this->write('wp-login.php', '<?php');

        self::assertSame([
            'changed' => ['src/App.php'],
            'missing' => ['views/home.php'],
            'added' => ['src/Extra.phtml', 'uploads/2026/12/shell.PHP', 'wp-login.php'],
        ], (new Integrity($this->root))->check());
    }

    public function testACopyWithoutAListHasNothingToCheck(): void
    {
        unlink($this->root . '/' . Integrity::LIST);

        self::assertNull((new Integrity($this->root))->check());
    }

    private function write(string $path, string $content): void
    {
        $file = $this->root . '/' . $path;
        is_dir(dirname($file)) || mkdir(dirname($file), 0777, true);
        file_put_contents($file, $content);
    }
}
