<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Conventions;

use Dotify\Lumos\Content\Entries;
use PHPUnit\Framework\TestCase;

/**
 * public/ is the web root and holds the code, so only deny rules keep the code
 * private. These tests fail when a new folder would ship without one.
 */
final class WebRootTest extends TestCase
{
    /** Folders the web may read files from. */
    private const PUBLIC_FOLDERS = ['assets', 'uploads'];

    /** Folders that publish only the assets/ folder of each item inside them. */
    private const ASSET_ONLY_FOLDERS = ['modules', 'themes'];

    public function testEveryPrivateFolderDeniesTheWeb(): void
    {
        foreach ($this->topLevelFolders() as $folder) {
            if (in_array($folder, [...self::PUBLIC_FOLDERS, ...self::ASSET_ONLY_FOLDERS], true)) {
                continue;
            }
            $htaccess = LUMOS_ROOT . '/' . $folder . '/.htaccess';
            self::assertFileExists($htaccess, "public/$folder/ has no .htaccess, so it would be served.");
            $rules = (string) file_get_contents($htaccess);
            self::assertStringContainsString('Require all denied', $rules, "public/$folder/.htaccess does not deny.");
        }
    }

    public function testRootRulesDenyEveryPrivateFolderByPathToo(): void
    {
        $root = (string) file_get_contents(LUMOS_ROOT . '/.htaccess');
        if (preg_match('/RewriteRule \^\(([a-z|]+)\)\(\/\|\$\) - \[F,L\]/', $root, $match) !== 1) {
            self::fail('public/.htaccess has no folder deny rule.');
        }
        $denied = explode('|', $match[1]);

        foreach ($this->topLevelFolders() as $folder) {
            if (in_array($folder, [...self::PUBLIC_FOLDERS, ...self::ASSET_ONLY_FOLDERS], true)) {
                continue;
            }
            self::assertContains($folder, $denied, "public/.htaccess does not deny public/$folder/ by path.");
        }
        foreach ($denied as $folder) {
            self::assertContains($folder, Entries::RESERVED, "A page at /$folder would be denied to every visitor.");
        }
    }

    public function testModulesAndThemesPublishOnlyTheirAssets(): void
    {
        foreach (self::ASSET_ONLY_FOLDERS as $folder) {
            $rules = (string) file_get_contents(LUMOS_ROOT . '/' . $folder . '/.htaccess');
            self::assertStringContainsString('RewriteRule ^[^/]+/assets/ - [L]', $rules);
            self::assertStringContainsString('RewriteRule ^ - [F,L]', $rules);
            self::assertStringContainsString('Require all denied', $rules, "Without mod_rewrite, public/$folder/ must close.");
        }
    }

    public function testNoPhpFileRunsUnderAnAssetsFolder(): void
    {
        foreach (['', ...self::ASSET_ONLY_FOLDERS] as $folder) {
            $rules = (string) file_get_contents(LUMOS_ROOT . '/' . ($folder === '' ? '' : $folder . '/') . '.htaccess');
            preg_match('/RewriteRule (\S*php\S*) - \[F,L,NC\]/', $rules, $rule);
            // Apache matches RewriteRule with PCRE, as preg_match does; NC is the i flag.
            $pattern = '#' . ($rule[1] ?? '^$') . '#i';
            foreach (['a/assets/x.php', 'a/assets/x.php/y', 'a/assets/x.PHP', 'a/assets/x.php.jpg', 'a/assets/x.phar/'] as $path) {
                self::assertSame(1, preg_match($pattern, $path), "public/$folder would run $path.");
            }
            self::assertSame(0, preg_match($pattern, 'a/assets/photo.jpg'));
            if ($folder !== '') {
                $deny = '/<FilesMatch "[^"]*php[^"]*">\s*<IfModule mod_authz_core\.c>\s*Require all denied/';
                self::assertMatchesRegularExpression($deny, $rules, "public/$folder/ must deny PHP files without mod_rewrite.");
            }
        }
    }

    public function testUploadsNeverRunCode(): void
    {
        $rules = (string) file_get_contents(LUMOS_ROOT . '/uploads/.htaccess');
        preg_match('/<FilesMatch "([^"]+)">\s*<IfModule mod_authz_core\.c>\s*Require all denied/', $rules, $deny);
        $pattern = '#' . ($deny[1] ?? '^$') . '#';

        // Apache matches FilesMatch with PCRE, as preg_match does.
        foreach (['shell.php', 'photo.php.jpg', 'photo.PHP', 'x.php7', 'x.phtml', 'x.phar', '.htaccess'] as $name) {
            self::assertSame(1, preg_match($pattern, $name), "public/uploads/ would serve $name.");
        }
        self::assertSame(0, preg_match($pattern, 'photo.jpg'));

        preg_match('/<FilesMatch "([^"]+)">\s*Header set Content-Security-Policy "[^"]*sandbox"/', $rules, $sandbox);
        foreach (['logo.svg', 'page.HTML', 'page.xhtml', 'feed.xml'] as $name) {
            self::assertSame(1, preg_match('#' . ($sandbox[1] ?? '^$') . '#', $name), "public/uploads/$name would open unsandboxed.");
        }
    }

    public function testIndexIsTheOnlyPhpFileInTheWebRoot(): void
    {
        self::assertSame(['index.php'], array_map('basename', glob(LUMOS_ROOT . '/*.php') ?: []));
    }

    /** @return list<string> */
    private function topLevelFolders(): array
    {
        $folders = array_map('basename', glob(LUMOS_ROOT . '/*', GLOB_ONLYDIR) ?: []);
        self::assertNotEmpty($folders);

        return $folders;
    }
}
