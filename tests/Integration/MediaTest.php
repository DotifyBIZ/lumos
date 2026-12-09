<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Media\Media;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** The media library: what may be uploaded, how it is stored, and who may do what with it. */
#[RunTestsInSeparateProcesses]
final class MediaTest extends DatabaseTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private App $app;

    private string $dir;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->dir = sys_get_temp_dir() . '/lumos-media-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/uploads', 0777, true);
        mkdir($this->dir . '/source', 0777, true);
        $this->app = new App(LUMOS_ROOT, self::config(), $this->dir . '/uploads');
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
    }

    public function testAPngIsStoredWithItsSize(): void
    {
        $item = $this->app->media()->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'Holiday Photo.PNG', null);

        self::assertMatchesRegularExpression('#^\d{4}/\d{2}/holiday-photo\.png$#', $item['path']);
        self::assertSame('Holiday Photo.PNG', $item['filename']);
        self::assertSame('image/png', $item['mime']);
        self::assertSame([1, 1], [$item['width'], $item['height']]);
        self::assertFileExists($this->dir . '/uploads/' . $item['path']);
        self::assertSame('/uploads/' . $item['path'], Media::urlPath($item));
    }

    public function testAJpegIsStoredWithItsSize(): void
    {
        $path = $this->source($this->jpeg(), 'p.jpg');

        $item = $this->app->media()->storeFile($path, 'p.jpeg', null);

        self::assertMatchesRegularExpression('#/p\.jpg$#', $item['path'], 'One spelling of the extension.');
        self::assertSame([3, 2, 'image/jpeg'], [$item['width'], $item['height'], $item['mime']]);
    }

    public function testCodeNamedAsAnImageIsRefused(): void
    {
        $this->assertRefused('<?php system($_GET["c"]);', 'photo.jpg');
        $this->assertRefused('GIF89a<?php system($_GET["c"]);', 'photo.gif');
        $this->assertRefused('not a pdf', 'document.pdf');
        $this->assertRefused(base64_decode(self::PNG), 'wrong.jpg', 'A PNG called JPG.');
    }

    public function testOtherTypesAreRefused(): void
    {
        $png = base64_decode(self::PNG);
        $this->assertRefused('<?php echo 1;', 'shell.php');
        $this->assertRefused('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'logo.svg');
        $this->assertRefused('<html><script>alert(1)</script></html>', 'page.html');
        $this->assertRefused($png, 'image.png.php');
        $this->assertRefused($png, 'image');
        $this->assertRefused($png, '.htaccess');
        $this->assertRefused('', 'empty.png');
        self::assertSame([], $this->app->media()->list()['items']);
    }

    public function testADoubleExtensionGetsASafeName(): void
    {
        $item = $this->app->media()->storeFile($this->source($this->jpeg(), 'a.jpg'), 'shell.php.jpg', null);

        self::assertMatchesRegularExpression('#^\d{4}/\d{2}/shell-php\.jpg$#', $item['path']);
    }

    public function testSlugs(): void
    {
        self::assertSame('shell-php', Media::slug('shell.php'));
        self::assertSame('zazolc-gesla-jazn', Media::slug('Zażółć gęślą jaźń'));
        self::assertSame('file', Media::slug('../../..'));
        self::assertSame(80, strlen(Media::slug(str_repeat('a', 300))));
    }

    public function testDotsInTheNameBecomeHyphensAndNamesStayUnique(): void
    {
        $png = $this->source(base64_decode(self::PNG), 'a.png');
        $media = $this->app->media();

        $first = $media->storeFile($png, 'shell.php.png', null);
        $second = $media->storeFile($png, '../../etc/shell.php.png', null);
        $third = $media->storeFile($png, 'SHELL PHP.png', null);

        self::assertMatchesRegularExpression('#^\d{4}/\d{2}/shell-php\.png$#', $first['path']);
        self::assertMatchesRegularExpression('#/shell-php-2\.png$#', $second['path']);
        self::assertMatchesRegularExpression('#/shell-php-3\.png$#', $third['path']);
        self::assertSame('shell.php.png', $second['filename'], 'The directories of the sent name are dropped.');
    }

    public function testTheSizeLimitHolds(): void
    {
        $small = new Media(self::$db, $this->dir . '/uploads', 10);

        $this->expectException(ValidationException::class);
        $small->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'a.png', null);
    }

    public function testDeletingRemovesTheFileAndTheRow(): void
    {
        $media = $this->app->media();
        $item = $media->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'a.png', null);

        $media->delete($item['id']);

        self::assertFileDoesNotExist($this->dir . '/uploads/' . $item['path']);
        self::assertNull($media->find($item['id']));
    }

    public function testListingSearchesAndPages(): void
    {
        $png = $this->source(base64_decode(self::PNG), 'a.png');
        $media = $this->app->media();
        foreach (['alpha', 'beta', 'gamma'] as $name) {
            $media->storeFile($png, $name . '.png', null);
        }
        $media->updateAlt((int) $media->list('beta')['items'][0]['id'], 'A sunny day');

        self::assertSame(['gamma.png', 'beta.png'], array_column($media->list('', 1, 2)['items'], 'filename'));
        self::assertTrue($media->list('', 1, 2)['hasMore']);
        self::assertFalse($media->list('', 2, 2)['hasMore']);
        self::assertSame(['beta.png'], array_column($media->list('sunny')['items'], 'filename'));
        self::assertSame([], $media->list('100%')['items'], 'A percent sign is not a wildcard.');
    }

    public function testTheLibraryAnswersJsonForPickers(): void
    {
        $png = $this->source(base64_decode(self::PNG), 'a.png');
        for ($i = 1; $i <= 25; $i++) {
            $this->app->media()->storeFile($png, 'photo-' . $i . '.png', null);
        }
        $this->signIn('author');

        $first = $this->json($this->get('/admin/media/library'));
        self::assertCount(24, $first['items']);
        self::assertSame(2, $first['next_page']);
        self::assertSame(
            ['id', 'url', 'alt', 'width', 'height', 'mime', 'filename'],
            array_keys($first['items'][0]),
        );
        self::assertSame('photo-25.png', $first['items'][0]['filename']);
        self::assertStringStartsWith('/uploads/', $first['items'][0]['url']);

        $second = $this->json($this->get('/admin/media/library', ['page' => '2']));
        self::assertCount(1, $second['items']);
        self::assertNull($second['next_page']);
    }

    public function testTheMediaPageShowsTheGrid(): void
    {
        $this->app->media()->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'cat <b>.png', null);
        $this->signIn('editor');

        $page = $this->get('/admin/media');

        self::assertSame(200, $page->status);
        self::assertStringContainsString('loading="lazy"', $page->body);
        self::assertStringContainsString('cat &lt;b&gt;.png', $page->body);
        self::assertStringNotContainsString('cat <b>.png', $page->body);
    }

    public function testAViewerCannotUpload(): void
    {
        $this->signIn('viewer');

        self::assertSame(403, $this->get('/admin/media')->status);
        self::assertSame(403, $this->upload('a.png', base64_decode(self::PNG))->status);
        self::assertSame([], $this->app->media()->list()['items']);
    }

    public function testAFileThatPhpDidNotReceiveIsNotAnUpload(): void
    {
        $this->signIn('author');
        // A path the client names in the request is not one PHP received: it is never read.
        $response = $this->upload('a.png', base64_decode(self::PNG));

        self::assertSame(422, $response->status);
        self::assertSame([], $this->app->media()->list()['items']);
        self::assertSame(422, $this->upload('', '', UPLOAD_ERR_INI_SIZE)->status);
        $errors = $this->json($this->upload('', '', UPLOAD_ERR_INI_SIZE));
        self::assertSame('The file is larger than the server allows.', $errors['error']['message']);
    }

    public function testOnlyTheUploaderOrAManagerChangesAltText(): void
    {
        $item = $this->app->media()->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'a.png', null);
        $author = $this->signIn('author');

        self::assertSame(403, $this->post('/admin/media/' . $item['id'] . '/alt', ['alt' => 'Mine'])->status);

        self::$db->run('UPDATE media SET uploaded_by = ? WHERE id = ?', [$author, $item['id']]);
        self::assertSame(302, $this->post('/admin/media/' . $item['id'] . '/alt', ['alt' => 'Mine'])->status);
        self::assertSame('Mine', $this->app->media()->find($item['id'])['alt'] ?? null);
    }

    public function testOnlyManagersDeleteAndTheyConfirmFirst(): void
    {
        $item = $this->app->media()->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'a.png', null);
        $path = '/admin/media/' . $item['id'] . '/delete';
        $this->signIn('author');
        self::assertSame(403, $this->post($path, [])->status);
        $this->post('/admin/logout', []);

        $this->signIn('editor');
        $this->app->session()->set('auth.confirmed_at', time() - 3600);
        $response = $this->post($path, []);
        self::assertSame('/admin/confirm', $response->header('Location'));
        self::assertNotNull($this->app->media()->find($item['id']), 'Nothing is deleted before the confirmation.');

        $this->app->session()->set('auth.confirmed_at', time());
        self::assertSame('/admin/media', $this->post($path, [])->header('Location'));
        self::assertNull($this->app->media()->find($item['id']));
        self::assertFileDoesNotExist($this->dir . '/uploads/' . $item['path']);
    }

    private function assertRefused(string $content, string $name, string $message = ''): void
    {
        try {
            $this->app->media()->storeFile($this->source($content, 'in-' . bin2hex(random_bytes(3))), $name, null);
        } catch (ValidationException) {
            self::addToAssertionCount(1);

            return;
        }
        self::fail($message !== '' ? $message : $name . ' was accepted.');
    }

    /** A JPEG of 3 by 2 pixels: just the headers PHP reads, no picture data. */
    private function jpeg(): string
    {
        return "\xFF\xD8\xFF\xC0\x00\x0B\x08\x00\x02\x00\x03\x01\x01\x11\x00\xFF\xD9";
    }

    private function source(string $content, string $name): string
    {
        $path = $this->dir . '/source/' . $name;
        file_put_contents($path, $content);

        return $path;
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->app->handle(new Request('GET', explode('?', $path)[0], '', query: $query));
    }

    /** @param array<string, string> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }

    private function upload(string $name, string $content, int $error = UPLOAD_ERR_OK): Response
    {
        $tmp = $this->source($content, 'tmp-' . bin2hex(random_bytes(3)));

        return $this->app->handle(new Request(
            'POST',
            '/admin/media',
            '',
            body: [Csrf::FIELD => $this->app->csrf()->token()],
            files: ['files' => ['name' => [$name], 'tmp_name' => [$tmp], 'error' => [$error]]],
            headers: ['accept' => 'application/json'],
        ));
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private function signIn(string $role): int
    {
        $roleId = (int) (new Roles(self::$db))->idOf($role);
        $id = $this->app->users()->create($role . '@example.com', ucfirst($role), $roleId, 'correct horse battery staple');
        $user = $this->app->users()->find($id) ?? self::fail();
        $this->get('/admin/login');
        $this->app->auth()->login($user, 'password');

        return $id;
    }

    private function remove(string $path): void
    {
        if (is_file($path)) {
            unlink($path);

            return;
        }
        foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . '/' . $entry);
            }
        }
        if (is_dir($path)) {
            rmdir($path);
        }
    }
}
