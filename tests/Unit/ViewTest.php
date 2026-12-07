<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Exceptions\LumosException;
use Dotify\Lumos\Translator;
use Dotify\Lumos\View;
use PHPUnit\Framework\TestCase;

final class ViewTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/lumos-views-' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/partials', 0777, true);
        file_put_contents($this->directory . '/layout.php', '<main><?= $content ?></main><?= $this->e($title) ?>');
        file_put_contents(
            $this->directory . '/page.php',
            '<?php $this->layout("layout", ["title" => "T&C"]); ?><p><?= $this->e($text) ?></p><?= $this->insert("partials/note") ?>',
        );
        file_put_contents($this->directory . '/partials/note.php', '<small>note</small>');
    }

    protected function tearDown(): void
    {
        foreach (['/partials/note.php', '/layout.php', '/page.php'] as $file) {
            unlink($this->directory . $file);
        }
        rmdir($this->directory . '/partials');
        rmdir($this->directory);
    }

    public function testRendersALayoutAroundEscapedContent(): void
    {
        $view = new View([$this->directory], new Translator('en', []), '/sub');

        $html = $view->render('page', ['text' => '<script>alert(1)</script>']);

        self::assertSame('<main><p>&lt;script&gt;alert(1)&lt;/script&gt;</p><small>note</small></main>T&amp;C', $html);
    }

    public function testBuildsUrlsUnderTheBasePath(): void
    {
        $view = new View([$this->directory], new Translator('en', []), '/sub', [], '1.0');

        self::assertSame('/sub/admin/pages?q=a%20b', $view->url('/admin/pages', ['q' => 'a b']));
        self::assertSame('/sub/assets/lumos.css?v=1.0', $view->asset('assets/lumos.css'));
        self::assertSame('/', View::path('', '/'));
    }

    public function testPathsStayOnTheSite(): void
    {
        // Browsers read a backslash as a slash and drop tabs and newlines.
        self::assertSame('/evil.example', View::path('', '//evil.example'));
        self::assertSame('/evil.example', View::path('', '\\evil.example'));
        self::assertSame('/evil.example', View::path('', '/\\evil.example'));
        self::assertSame('/evil.example', View::path('', "/\t/evil.example"));
    }

    public function testRefusesTemplateNamesThatLeaveTheFolder(): void
    {
        $view = new View([$this->directory], new Translator('en', []));

        $this->expectException(LumosException::class);
        $view->render('../page');
    }
}
