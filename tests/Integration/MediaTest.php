<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Media\Media;
use Dotify\Lumos\Security\Csrf;
use Dotify\Lumos\Translator;
use Dotify\Lumos\View;
use PHPUnit\Framework\Attributes\DataProvider;

/** The media library: what may be uploaded, how it is stored, and who may do what with it. */
final class MediaTest extends DatabaseTestCase
{
    /** A GIF of 1 by 1 pixel. */
    private const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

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

        self::assertMatchesRegularExpression('#^\d{4}/\d{2}/holiday-photo\.' . self::kept('png') . '$#', $item['path']);
        self::assertSame('Holiday Photo.PNG', $item['filename'], 'The name it was sent with.');
        self::assertSame('image/' . self::kept('png'), $item['mime']);
        self::assertSame([1, 1], [$item['width'], $item['height']]);
        self::assertFileExists($this->dir . '/uploads/' . $item['path']);
        self::assertSame('/uploads/' . $item['path'], Media::urlPath($item));
    }

    public function testALayoutFindsOnlyImages(): void
    {
        $media = $this->app->media();
        $png = $media->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'a.png', null);
        $pdf = $media->storeFile($this->source("%PDF-1.4
%%EOF
", 'a.pdf'), 'a.pdf', null);

        self::assertSame(['src' => Media::urlPath($png), 'width' => 1, 'height' => 1], $media->image($png['id']));
        self::assertNull($media->image($pdf['id']), 'A PDF is not an image.');
        self::assertNull($media->image($png['id'] + 1000));
    }

    public function testAHeicPhotoIsRefusedWithAWayOut(): void
    {
        foreach (['IMG_0001.HEIC' => 'HEIC photos do not show', 'clip.mp4' => 'This type of file is not allowed.'] as $name => $message) {
            try {
                $this->app->media()->storeFile($this->source('ftypheic', 'in-' . bin2hex(random_bytes(3))), $name, null);
                self::fail($name . ' was accepted.');
            } catch (ValidationException $exception) {
                self::assertStringStartsWith($message, $exception->first());
            }
        }
    }

    public function testALottieAnimationIsStoredWithItsSizeAndOrdinaryJsonIsRefused(): void
    {
        $media = $this->app->media();
        $lottie = (string) json_encode(['v' => '5.7.0', 'fr' => 30, 'ip' => 0, 'op' => 60, 'w' => 400, 'h' => 300, 'layers' => []]);

        $item = $media->storeFile($this->source($lottie, 'a.json'), 'Hero Animation.JSON', null);

        self::assertMatchesRegularExpression('#^\d{4}/\d{2}/hero-animation\.json$#', $item['path']);
        self::assertSame(['application/json', 400, 300], [$item['mime'], $item['width'], $item['height']]);
        self::assertSame(['src' => Media::urlPath($item), 'width' => 400, 'height' => 300], $media->image($item['id'], true));
        self::assertNull($media->image($item['id']), 'It is not an image.');
        $png = $media->storeFile($this->source(base64_decode(self::PNG), 'b.png'), 'b.png', null);
        self::assertNull($media->image($png['id'], true), 'An image is not an animation.');

        $this->assertRefused('{"name":"settings","debug":true}', 'config.json');
        $this->assertRefused('[1,2,3]', 'list.json');
        $this->assertRefused('{not json', 'broken.json');
        $base = ['v' => '5.7.0', 'fr' => 30, 'ip' => 0, 'op' => 60, 'w' => 400, 'h' => 300, 'layers' => []];
        $this->assertRefused((string) json_encode(array_diff_key($base, ['layers' => 1])), 'nolayers.json');
        $this->assertRefused((string) json_encode(['w' => 0] + $base), 'flat.json');
        $this->assertRefused(str_replace('"v"', '"x":"<?php echo 1;","v"', $lottie), 'code.json');
        self::assertCount(2, $media->list()['items']);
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

        $png = self::kept('png');
        self::assertMatchesRegularExpression('#^\d{4}/\d{2}/shell-php\.' . $png . '$#', $first['path']);
        self::assertMatchesRegularExpression('#/shell-php-2\.' . $png . '$#', $second['path']);
        self::assertMatchesRegularExpression('#/shell-php-3\.' . $png . '$#', $third['path']);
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

    public function testALargeJpegGetsSmallerCopiesThatItsSrcsetLists(): void
    {
        self::requireGd();
        $media = $this->app->media();

        $item = $media->storeFile($this->picture(2000, 1000, 'jpg'), 'Wide.jpg', null);

        $jpg = self::kept('jpg');
        $base = '/uploads/' . self::base($item['path']);
        self::assertSame([
            ['src' => $base . '-480w.' . $jpg, 'width' => 480],
            ['src' => $base . '-960w.' . $jpg, 'width' => 960],
            ['src' => $base . '-1600w.' . $jpg, 'width' => 1600],
            ['src' => $base . '.' . $jpg, 'width' => 2000],
        ], $media->srcset($item['id']));
        $type = $jpg === 'webp' ? IMAGETYPE_WEBP : IMAGETYPE_JPEG;
        self::assertSame([960, 480, $type], array_slice(getimagesize($this->dir . $base . '-960w.' . $jpg) ?: [], 0, 3));
    }

    public function testAnImageInANarrowColumnAsksForACopyAsWideAsTheColumn(): void
    {
        self::requireGd();
        $item = $this->app->media()->storeFile($this->picture(2000, 1000, 'jpg'), 'Wide.jpg', null);
        $sizes = static fn (string $html): array => preg_match_all('/sizes="([^"]*)"/', $html, $found) > 0 ? $found[1] : [];

        self::assertSame(['(min-width: 1140px) 1140px, 100vw'], $sizes($this->drawImage($item['id'])), 'The whole width.');
        self::assertSame(
            ['(min-width: 1140px) 513px, (min-width: 768px) 45vw, 100vw'],
            $sizes($this->drawImage($item['id'], ['desktop' => ['width' => '45%']])),
        );
        // An inner section's half column in that column, and an image after it that is the column's again.
        $inner = ['id' => 's2', 'type' => 'section', 'style' => [], 'children' => [
            ['id' => 'c2', 'type' => 'column', 'style' => ['desktop' => ['width' => '50%']], 'children' => [
                ['id' => 'i2', 'type' => 'image', 'content' => ['media' => $item['id']]],
            ]],
        ]];
        $again = ['id' => 'i3', 'type' => 'image', 'content' => ['media' => $item['id']]];
        self::assertSame([
            '(min-width: 1140px) 513px, (min-width: 768px) 45vw, 100vw',
            '(min-width: 1140px) 257px, (min-width: 768px) 22.5vw, 100vw',
            '(min-width: 1140px) 513px, (min-width: 768px) 45vw, 100vw',
        ], $sizes($this->drawImage($item['id'], ['desktop' => ['width' => '45%']], [$inner, $again])));
    }

    public function testPhonesGetABackgroundsLargestSmallerCopy(): void
    {
        self::requireGd();
        $path = $this->app->media()->storeFile($this->picture(2000, 1000, 'jpg'), 'Wide.jpg', null)['path'];
        $other = $this->app->media()->storeFile($this->picture(2000, 1000, 'jpg'), 'Tall.jpg', null)['path'];
        $small = $this->app->media()->storeFile($this->source(base64_decode(self::PNG), 's.png'), 's.png', null)['path'];
        $copy = static fn (string $path): string => preg_replace('/(\.[a-z0-9]+)$/', '-1600w$1', $path) ?? '';
        $url = static fn (string $path): string => 'background-image:url(/uploads/' . $path . ')';
        $section = static fn (string $id, array $style): array => ['id' => $id, 'type' => 'section', 'style' => $style, 'children' => [
            ['id' => 'c' . $id, 'type' => 'column', 'children' => []],
        ]];
        $document = Layout::clean(['v' => 1, 'sections' => [
            $section('a', ['desktop' => ['background-image' => 'url(/uploads/' . $path . ')']]),
            $section('b', [
                'desktop' => ['background-image' => 'url(/uploads/' . $path . ')'],
                'mobile' => ['background-image' => 'url(/uploads/' . $other . ')'],
            ]),
            $section('c', ['desktop' => ['background-image' => 'url(/uploads/' . $small . ')']]),
        ]], null, true, true, static fn (int $id): ?array => null);

        $css = Layout::render($document, new View([LUMOS_ROOT . '/views'], new Translator('en', []), '', ['app' => $this->app]))['css'];

        $phone = substr($css, (int) strrpos($css, '@media(max-width:767px){'));
        self::assertStringContainsString('.l-n-a{' . $url($path) . '}', $css, 'Larger screens, the image.');
        self::assertStringContainsString('.l-n-a{' . $url($copy($path)) . '}', $phone);
        self::assertStringContainsString('.l-n-b{' . $url($copy($other)) . '}', $phone, 'The phone image, as a copy.');
        self::assertStringNotContainsString('.l-n-b{' . $url($copy($path)), $phone, 'Not the larger screens\' image.');
        self::assertStringNotContainsString('.l-n-c', $phone, 'An image without copies stays as it is.');
    }

    public function testANarrowImageGetsOnlyTheCopiesBelowItsWidth(): void
    {
        self::requireGd();
        $media = $this->app->media();

        $item = $media->storeFile($this->picture(600, 400, 'jpg'), 'narrow.jpg', null);
        $tiny = $media->storeFile($this->picture(300, 200, 'jpg'), 'tiny.jpg', null);

        self::assertSame([480, 600], array_column($media->srcset($item['id']), 'width'));
        self::assertSame([], $media->srcset($tiny['id']), 'Nothing is smaller than 480.');
        self::assertSame('[]', self::$db->value('SELECT sizes FROM media WHERE id = ?', [$tiny['id']]), 'Tried, so not tried again.');
    }

    public function testAPngCopyKeepsItsTransparency(): void
    {
        self::requireGd();

        $item = $this->app->media()->storeFile($this->picture(1000, 500, 'png'), 'clear.png', null);

        $copy = imagecreatefromstring((string) file_get_contents($this->copy($item['path'], 'png')));
        $copy = $copy ?: self::fail();
        $corner = imagecolorat($copy, 10, 10);
        self::assertIsInt($corner);
        self::assertSame(127, imagecolorsforindex($copy, $corner)['alpha']);
    }

    /** @return array<string, array{int, string, string}> an EXIF orientation, and the corners at the top of what shows */
    public static function orientations(): array
    {
        return [
            'mirrored' => [2, 'green', 'red'],
            'upside down' => [3, 'white', 'blue'],
            'mirrored upside down' => [4, 'blue', 'white'],
            'mirrored and turned a quarter' => [5, 'red', 'blue'],
            'turned a quarter clockwise' => [6, 'blue', 'red'],
            'mirrored and turned back a quarter' => [7, 'white', 'green'],
            'turned a quarter anticlockwise' => [8, 'green', 'white'],
        ];
    }

    #[DataProvider('orientations')]
    public function testAJpegThatItsExifTurnsGetsUprightCopies(int $orientation, string $topLeft, string $topRight): void
    {
        self::requireGd();
        // Stored 1000 × 600 in quarters: red and green above, blue and white below.
        $image = imagecreatetruecolor(1000, 600) ?: self::fail();
        foreach ([[0, 0, 0xFF0000], [500, 0, 0x00FF00], [0, 300, 0x0000FF], [500, 300, 0xFFFFFF]] as [$x, $y, $colour]) {
            imagefilledrectangle($image, $x, $y, $x + 499, $y + 299, $colour);
        }
        $path = $this->dir . '/source/turned.jpg';
        imagejpeg($image, $path, 95);
        // An APP1 block after the start marker: EXIF, big-endian, one entry, the orientation.
        $exif = "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0" . chr($orientation) . "\0\0\0\0\0\0";
        $bytes = (string) file_get_contents($path);
        file_put_contents($path, "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($bytes, 2));

        $item = $this->app->media()->storeFile($path, 'turned.jpg', null);

        $quarter = $orientation >= 5; // it shows 600 × 1000
        $widths = array_column($this->app->media()->srcset($item['id']), 'width');
        self::assertSame([480, $quarter ? 600 : 1000], [$widths[0] ?? 0, $widths[count($widths) - 1] ?? 0], 'From a copy to the image.');
        self::assertEquals(
            ['width' => $quarter ? 600 : 1000, 'height' => $quarter ? 1000 : 600],
            self::$db->one('SELECT width, height FROM media WHERE id = ?', [$item['id']]),
            'The size it shows at.',
        );
        $copy = imagecreatefromstring((string) file_get_contents($this->copy($item['path'], 'jpg')));
        $copy = $copy ?: self::fail();
        self::assertSame([480, $quarter ? 800 : 288], [imagesx($copy), imagesy($copy)]);
        $colour = static function (int $x, int $y) use ($copy): string {
            $rgb = imagecolorsforindex($copy, (int) imagecolorat($copy, $x, $y));
            $key = ($rgb['red'] > 127 ? 'r' : '') . ($rgb['green'] > 127 ? 'g' : '') . ($rgb['blue'] > 127 ? 'b' : '');

            return ['r' => 'red', 'g' => 'green', 'b' => 'blue', 'rgb' => 'white'][$key] ?? $key;
        };
        self::assertSame([$topLeft, $topRight], [$colour(20, 20), $colour(459, 20)]);
    }

    public function testAPhotoIsKeptAsAWebpNoLargerThanTheLongestSideAndTheSentFileIsNot(): void
    {
        self::requireWebp();
        $path = $this->picture(3000, 1500, 'jpg');
        // An EXIF block, as a phone writes the place a photo was taken.
        $exif = "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x01\0\0\0\0\0\0GPS-Warszawa";
        $bytes = (string) file_get_contents($path);
        file_put_contents($path, "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($bytes, 2));

        $item = $this->app->media()->storeFile($path, 'Holiday.jpg', null);

        self::assertMatchesRegularExpression('#^\d{4}/\d{2}/holiday\.webp$#', $item['path']);
        self::assertSame(['image/webp', Media::LONGEST, 1280], [$item['mime'], $item['width'], $item['height']]);
        $stored = $this->dir . '/uploads/' . $item['path'];
        self::assertSame([Media::LONGEST, 1280, IMAGETYPE_WEBP], array_slice(getimagesize($stored) ?: [], 0, 3));
        self::assertSame(filesize($stored), $item['size']);
        self::assertStringNotContainsString('Warszawa', (string) file_get_contents($stored), 'Where it was taken is not kept.');
        $files = array_map('basename', glob($this->dir . '/uploads/*/*/*') ?: []);
        sort($files);
        self::assertSame(['holiday-1600w.webp', 'holiday-480w.webp', 'holiday-960w.webp', 'holiday.webp'], $files, 'No JPEG is kept.');
    }

    public function testAPngIsKeptAsAWebpWithoutLossAndAWebpThatFitsAsItWasSent(): void
    {
        self::requireWebp();
        $png = $this->app->media()->storeFile($this->picture(800, 400, 'png'), 'logo.png', null);
        $head = (string) file_get_contents($this->dir . '/uploads/' . $png['path'], false, null, 0, 64);
        self::assertStringContainsString('VP8L', $head, 'Saved without loss.');

        $sent = $this->picture(800, 400, 'webp');
        $webp = $this->app->media()->storeFile($sent, 'photo.webp', null);
        self::assertFileEquals($sent, $this->dir . '/uploads/' . $webp['path']);

        $gif = $this->app->media()->storeFile($this->source(base64_decode(self::GIF), 'a.gif'), 'moving.gif', null);
        self::assertSame('image/gif', $gif['mime'], 'A GIF may move: it stays as it is.');
    }

    public function testAHeicPhotoIsTakenOnlyWhereTheServerCanReadIt(): void
    {
        self::assertSame(Media::readsHeic(), Media::takes('heic'));
        self::assertTrue(Media::takes('jpg'));
        self::assertFalse(Media::takes('exe'));
    }

    public function testTheMemoryForCopiesComesFromTheLimit(): void
    {
        $mb = 1048576;
        $photo = 8160 * 6144; // a 50 MP phone photo
        $copy = 1600 * 1205;

        self::assertSame(0, Media::memoryFor($photo, $copy, 256 * $mb, 8 * $mb), 'A 256 MB limit is enough.');
        self::assertSame(227 * $mb, Media::memoryFor($photo, $copy, 128 * $mb, 8 * $mb), 'A lower one is raised.');
        self::assertSame(0, Media::memoryFor($photo, $copy, 0, 8 * $mb), 'No limit.');
        self::assertNull(Media::memoryFor(16000 * 12500, $copy, 256 * $mb, 8 * $mb), 'Not raised past 512 MB for 200 MP.');
        self::assertNull(Media::memoryFor(16000 * 12500, $copy, 0, 8 * $mb), 'Not even with no limit.');
        self::assertSame(0, Media::memoryFor(16000 * 12500, $copy, 2048 * $mb, 8 * $mb), 'Unless the host gives it.');
    }

    public function testTheMemoryLimitIsRaisedForAPhotoAndPutBack(): void
    {
        self::requireGd();
        $path = $this->picture(2000, 2000, 'jpg'); // about 18 MB in GD
        $before = (string) ini_get('memory_limit');
        $low = (string) (memory_get_usage(true) + 8 * 1048576);
        try {
            ini_set('memory_limit', $low);
            $item = $this->app->media()->storeFile($path, 'big.jpg', null);
            $after = ini_get('memory_limit');
        } finally {
            ini_set('memory_limit', $before);
        }

        self::assertSame([480, 960, 1600, 2000], array_column($this->app->media()->srcset($item['id']), 'width'));
        self::assertSame($low, $after);
    }

    public function testARequestThatSpentItsTimeOnCopiesLeavesTheRestToTheTask(): void
    {
        self::requireGd();
        $media = $this->app->media();
        (new \ReflectionProperty(Media::class, 'copyTime'))->setValue($media, 10.0);

        $item = $media->storeFile($this->picture(1000, 500, 'jpg'), 'late.jpg', null);

        self::assertNull(self::$db->value('SELECT sizes FROM media WHERE id = ?', [$item['id']]));
        self::assertSame(0, $media->makeMissingCopies(20));
        self::assertSame(1, (new Media(self::$db, $this->dir . '/uploads', 1048576))->makeMissingCopies(20), 'The next run.');
        self::assertSame([480, 960, 1000], array_column($media->srcset($item['id']), 'width'));
    }

    public function testDeletingRemovesTheCopies(): void
    {
        self::requireGd();
        $media = $this->app->media();
        $item = $media->storeFile($this->picture(1000, 500, 'webp'), 'a.webp', null);
        $copy = $this->dir . '/uploads/' . substr($item['path'], 0, -5) . '-480w.webp';
        self::assertFileExists($copy);

        $media->delete($item['id']);

        self::assertFileDoesNotExist($copy);
        self::assertSame([], glob($this->dir . '/uploads/*/*/*') ?: []);
    }

    public function testWithoutGdNothingIsCopiedAndNoSrcsetIsPrinted(): void
    {
        $without = new Media(self::$db, $this->dir . '/uploads', 1048576, null, false);
        $png = function_exists('imagecreatetruecolor')
            ? $this->picture(1000, 500, 'png')
            : $this->source(base64_decode(self::PNG), 'a.png');

        $item = $without->storeFile($png, 'a.png', null);

        self::assertSame([$item['path']], array_map(
            fn (string $file): string => substr(str_replace('\\', '/', $file), strlen($this->dir . '/uploads/')),
            glob($this->dir . '/uploads/*/*/*') ?: [],
        ));
        self::assertNull(self::$db->value('SELECT sizes FROM media WHERE id = ?', [$item['id']]), 'Left for when GD is there.');
        self::assertStringNotContainsString('srcset', $this->drawImage($item['id']));
    }

    public function testCopiesMissingFromBeforeAreMadeInBatchesAndThenPrinted(): void
    {
        self::requireGd();
        $without = new Media(self::$db, $this->dir . '/uploads', 1048576, null, false);
        $first = $without->storeFile($this->picture(1000, 500, 'jpg'), 'one.jpg', null);
        $second = $without->storeFile($this->picture(1000, 500, 'jpg'), 'two.jpg', null);
        $without->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'a.png', null);

        self::assertSame(1, $this->app->media()->makeMissingCopies(1));
        self::assertSame(2, $this->app->media()->makeMissingCopies(20), 'The second JPEG, and the PNG too small for copies.');
        self::assertSame(0, $this->app->media()->makeMissingCopies(20));

        self::assertSame([480, 960, 1000], array_column($this->app->media()->srcset($second['id']), 'width'));
        $base = '/uploads/' . substr($first['path'], 0, -4);
        self::assertStringContainsString(
            '<img class="l-image__img" src="' . $base . '.jpg" srcset="' . $base . '-480w.jpg 480w, ' . $base . '-960w.jpg 960w, '
            . $base . '.jpg 1000w" sizes="(min-width: 1140px) 1140px, 100vw" alt=""',
            $this->drawImage($first['id']),
        );
    }

    public function testTheMediaGridListsTheCopiesOfAnImage(): void
    {
        self::requireGd();
        $item = $this->app->media()->storeFile($this->picture(1000, 500, 'jpg'), 'big.jpg', null);
        $this->signIn('editor');

        $page = $this->get('/admin/media');

        [$base, $jpg] = ['/uploads/' . self::base($item['path']), self::kept('jpg')];
        self::assertStringContainsString(
            'srcset="' . $base . '-480w.' . $jpg . ' 480w, ' . $base . '-960w.' . $jpg . ' 960w, ' . $base . '.' . $jpg . ' 1000w"',
            $page->body,
        );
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
        self::assertSame([], $media->list('%')['items'], 'A percent sign is not a wildcard.');
        self::assertSame([], $media->list('_')['items'], 'An underscore is not a wildcard.');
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
            ['id', 'url', 'path', 'alt', 'width', 'height', 'mime', 'filename'],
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

    public function testTheMediaUploadOffersTheCameraAndTheLibraryWithoutForcingTheCamera(): void
    {
        $this->signIn('editor');

        $body = $this->get('/admin/media')->body;

        self::assertMatchesRegularExpression(
            '~<input[^>]*type="file"[^>]*\bmultiple\b[^>]*accept="image/\*,application/pdf,\.json"~',
            $body,
        );
        self::assertStringNotContainsString('capture', $body, 'capture would allow the camera only.');
        self::assertStringContainsString('data-upload-status', $body, 'The upload shows which file it is on.');
    }

    public function testTheDetailsPageShowsTheFileAndSavesItsDescription(): void
    {
        $item = $this->app->media()->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'cat <b>.png', null);
        $this->signIn('admin');

        $page = $this->get('/admin/media/' . $item['id']);

        self::assertSame(200, $page->status);
        self::assertStringContainsString('cat &lt;b&gt;.png', $page->body);
        self::assertStringContainsString('1 × 1', $page->body);
        self::assertStringContainsString('action="/admin/media/' . $item['id'] . '/alt"', $page->body);
        self::assertStringContainsString('/admin/media/' . $item['id'] . '/delete', $page->body);
        self::assertStringContainsString('href="/admin/media/' . $item['id'] . '"', $this->get('/admin/media')->body);

        $saved = $this->post('/admin/media/' . $item['id'] . '/alt', ['alt' => 'A cat']);
        self::assertSame(302, $saved->status);
        self::assertStringEndsWith('/admin/media/' . $item['id'], $saved->header('Location') ?? '');
        self::assertSame('A cat', $this->app->media()->find($item['id'])['alt'] ?? null);
    }

    public function testTheDetailsPageOffersOnlyWhatThePersonMayDo(): void
    {
        $item = $this->app->media()->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'a.png', null);
        $this->signIn('author');

        $body = $this->get('/admin/media/' . $item['id'])->body;

        self::assertStringNotContainsString('/alt"', $body);
        self::assertStringNotContainsString('/delete', $body);
    }

    public function testTheDetailsPageNeedsPermissionAndAFile(): void
    {
        $item = $this->app->media()->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'a.png', null);
        $this->signIn('viewer');
        self::assertSame(403, $this->get('/admin/media/' . $item['id'])->status);

        $this->signIn('editor');
        self::assertSame(404, $this->get('/admin/media/999999')->status);
    }

    public function testTheUploadAreaHasOurOwnButtonAndKeepsTheInputLabelled(): void
    {
        $this->signIn('editor');

        $body = $this->get('/admin/media')->body;

        self::assertStringContainsString('<label class="button button--secondary" for="files">', $body);
        self::assertStringContainsString('Choose files', $body);
        self::assertMatchesRegularExpression('/<input class="visually-hidden" id="files"[^>]*type="file"/', $body);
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

    public function testADescriptionChangedMeanwhileIsNotOverwritten(): void
    {
        $item = $this->app->media()->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'a.png', null);
        $this->signIn('admin');
        $alt = fn (): ?string => $this->app->media()->find($item['id'])['alt'] ?? null;
        self::assertSame(302, $this->post('/admin/media/' . $item['id'] . '/alt', ['alt' => 'Ich', 'base' => ''])->status);

        $held = $this->post('/admin/media/' . $item['id'] . '/alt', ['alt' => 'Mój', 'base' => '']);
        self::assertSame(302, $held->status);
        self::assertSame('Ich', $alt(), 'Both changed it: theirs stays.');
        self::assertStringContainsString('“Ich”', (string) json_encode($this->app->session()->get('_flash', []), JSON_UNESCAPED_UNICODE));

        self::assertSame(302, $this->post('/admin/media/' . $item['id'] . '/alt', ['alt' => '', 'base' => ''])->status);
        self::assertSame('Ich', $alt(), 'Left as it was opened: theirs stays.');
        self::assertSame(302, $this->post('/admin/media/' . $item['id'] . '/alt', ['alt' => 'Nowy', 'base' => 'Ich'])->status);
        self::assertSame('Nowy', $alt());
    }

    public function testAFileOnTheServerIsHeldToTheSettingNotToUploadLimits(): void
    {
        $media = new Media(self::$db, $this->dir . '/uploads', 10, 1048576);
        $path = $this->source(base64_decode(self::PNG), 'a.png');
        self::assertSame(1048576, $media->maxFileBytes());
        self::assertSame('image/' . self::kept('png'), $media->storeFile($path, 'a.png', null)['mime'], 'Larger than an upload may be.');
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

    public function testTheDeleteScreenListsWhereAFileIsUsed(): void
    {
        $media = $this->app->media();
        $used = $media->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'used.png', null);
        $other = $media->storeFile($this->source(base64_decode(self::PNG), 'b.png'), 'unused.png', null);
        $id = $used['id'];
        $now = date('Y-m-d H:i:s');
        $entry = static fn (string $slug, string $title, string $body, ?string $seo = null, ?int $image = null): array => [
            'type' => 'page', 'locale' => 'en', 'slug' => $slug, 'path' => $slug, 'title' => $title, 'body' => $body, 'seo' => $seo,
            'image_id' => $image, 'status' => 'published', 'created_at' => $now, 'updated_at' => $now,
        ];
        // The look-alike ids (media 1 against 12, 120) must not match.
        self::$db->insert('content', $entry('in-body', 'Has the picture', '{"type":"image","media":' . $id . ',"alt":""}'));
        self::$db->insert('content', $entry('in-icon', 'Has the icon', '{"icon":"media:' . $id . '"}'));
        self::$db->insert('content', $entry('in-seo', 'Shares the picture', '{}', '{"image":' . $id . '}'));
        self::$db->insert('content', $entry('featured', 'Features the picture', '{}', null, $id));
        self::$db->insert('content', $entry('background', 'Background picture', '{"image":"' . Media::urlPath($used) . '"}'));
        self::$db->insert('content', $entry('other', 'Other picture', '{"media":' . $other['id'] . '}', '{"image":' . $other['id'] . '}'));
        $longer = $id . '0';
        $json = static fn (string $key): string => '{"' . $key . '":' . $longer . '}';
        self::$db->insert('content', $entry('longer', 'Longer id', $json('media'), $json('image')));
        $this->app->settings()->set('site.logo', $id);
        $this->signIn('editor');

        $page = $this->get('/admin/media/' . $id . '/delete');

        self::assertSame(200, $page->status);
        foreach (['Has the picture', 'Has the icon', 'Shares the picture', 'Features the picture', 'Background picture', 'Logo'] as $t) {
            self::assertStringContainsString('>' . $t . '</a>', $page->body);
        }
        self::assertStringNotContainsString('Other picture', $page->body);
        self::assertStringNotContainsString('Longer id', $page->body);
        self::assertStringContainsString('href="/admin/settings"', $page->body);

        $none = $this->get('/admin/media/' . $other['id'] . '/delete');
        self::assertStringContainsString('Other picture', $none->body, 'Its own uses are listed.');
        self::assertStringNotContainsString('Has the picture', $none->body);
        $unused = $media->storeFile($this->source(base64_decode(self::PNG), 'c.png'), 'free.png', null);
        self::assertStringNotContainsString('<h2', $this->get('/admin/media/' . $unused['id'] . '/delete')->body);

        self::assertSame('/admin/media', $this->post('/admin/media/' . $id . '/delete', [])->header('Location'));
        self::assertNull($media->find($id), 'Deleting still works after the warning.');
    }

    public function testTwoUploadsOfTheSameNameKeepBothFiles(): void
    {
        $png = $this->source(base64_decode(self::PNG), 'a.png');
        $media = $this->app->media();
        $directory = $this->dir . '/uploads/' . gmdate('Y/m');
        mkdir($directory, 0755, true);
        $type = self::kept('png');
        file_put_contents($directory . '/dup.' . $type, 'left by something else');
        $other = new Media(self::$db, $this->dir . '/uploads', 1048576);
        // A row whose file is missing, as when another request has claimed the name and is still writing.
        self::$db->insert('media', [
            'path' => gmdate('Y/m') . '/dup-2.' . $type, 'filename' => 'x.png', 'mime' => 'image/png', 'size' => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $first = $media->storeFile($png, 'dup.png', null);
        $second = $other->storeFile($png, 'dup.png', null);

        self::assertNotSame($first['path'], $second['path']);
        self::assertMatchesRegularExpression('#/dup-3\.' . self::kept('png') . '$#', $first['path']);
        self::assertMatchesRegularExpression('#/dup-4\.' . self::kept('png') . '$#', $second['path']);
        self::assertSame('left by something else', file_get_contents($directory . '/dup.' . $type));
        self::assertFileExists($this->dir . '/uploads/' . $first['path']);
        self::assertFileExists($this->dir . '/uploads/' . $second['path']);
        self::assertSame(3, (int) self::$db->value('SELECT COUNT(*) FROM media'));
    }

    public function testBytesThatLookLikeAShortTagDoNotRefuseAPicture(): void
    {
        $png = base64_decode(self::PNG);
        $item = $this->app->media()->storeFile($this->source($png . '<?= x ?>' . random_bytes(8), 'a.png'), 'tag.png', null);
        self::assertSame('image/' . self::kept('png'), $item['mime']);

        $this->assertRefused($png . '<?php system($_GET[0]);', 'code.png');
        $this->assertRefused($png . '<?PHP system($_GET[0]);', 'code2.png');
    }

    public function testBrokenTextEncodingDoesNotBreakAnything(): void
    {
        $media = $this->app->media();
        $item = $media->storeFile($this->source(base64_decode(self::PNG), 'a.png'), "caf\xE9\xFF.png", null);
        self::assertTrue(mb_check_encoding($item['filename'], 'UTF-8'));

        $media->updateAlt($item['id'], "caf\xE9 \xC3");
        self::assertTrue(mb_check_encoding($media->find($item['id'])['alt'] ?? "\xFF", 'UTF-8'));

        $this->signIn('editor');
        self::assertSame(302, $this->post('/admin/media/' . $item['id'] . '/alt', ['alt' => "bad \xFF"])->status);
        self::assertSame(200, $this->get('/admin/media')->status);
        $failed = $this->app->handle(new Request(
            'POST',
            '/admin/media',
            '',
            body: [Csrf::FIELD => $this->app->csrf()->token()],
            files: ['files' => ['name' => ["bad\xFF.png"], 'tmp_name' => ['/nope'], 'error' => [UPLOAD_ERR_PARTIAL]]],
            headers: ['accept' => 'application/json'],
        ));
        self::assertSame(422, $failed->status);
        self::assertStringContainsString('bad', $failed->body);
    }

    public function testAHugePageNumberIsHarmless(): void
    {
        self::assertSame([], $this->app->media()->list('', PHP_INT_MAX)['items']);
        $this->signIn('author');

        self::assertSame(200, $this->get('/admin/media', ['page' => '99999999999999999999'])->status);
        self::assertSame(200, $this->get('/admin/media/library', ['page' => '99999999999999999999'])->status);
    }

    public function testEitherPermissionOpensTheLibrary(): void
    {
        $item = $this->app->media()->storeFile($this->source(base64_decode(self::PNG), 'a.png'), 'a.png', null);
        $roles = new Roles(self::$db);
        $manager = $this->signIn('manager', $roles->create('Manager', 'Manages files.', ['media.manage']));

        self::assertSame(200, $this->get('/admin/media')->status);
        self::assertSame(200, $this->get('/admin/media/library')->status);
        self::assertSame(302, $this->post('/admin/media/' . $item['id'] . '/alt', ['alt' => 'Fine'])->status);
        self::assertSame(403, $this->upload('a.png', base64_decode(self::PNG))->status, 'Uploading still needs media.upload.');
        self::assertGreaterThan(0, $manager);
        $this->post('/admin/logout', []);

        $this->signIn('viewer');
        self::assertSame(403, $this->get('/admin/media/library')->status);
        self::assertSame(403, $this->post('/admin/media/' . $item['id'] . '/alt', ['alt' => 'No'])->status);
    }

    public function testTheLibrarySearches(): void
    {
        $png = $this->source(base64_decode(self::PNG), 'a.png');
        $this->app->media()->storeFile($png, 'harbour.png', null);
        $this->app->media()->storeFile($png, 'forest.png', null);
        $this->signIn('author');

        $found = $this->json($this->app->handle(new Request('GET', '/admin/media/library', '', query: ['q' => 'harb'])));

        self::assertSame(['harbour.png'], array_column($found['items'], 'filename'));
        self::assertNull($found['next_page']);
    }

    public function testSeveralFilesAreReportedOneByOne(): void
    {
        $this->signIn('author');
        $response = $this->app->handle(new Request(
            'POST',
            '/admin/media',
            '',
            body: [Csrf::FIELD => $this->app->csrf()->token()],
            files: ['files' => [
                'name' => ['a.png', 'b.png', 'none.png'],
                'tmp_name' => ['/nope', '/nope', ''],
                'error' => [UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_INI_SIZE],
            ]],
            headers: ['accept' => 'application/json'],
        ));

        self::assertSame(422, $response->status);
        $details = $this->json($response)['error']['details']['errors'] ?? [];
        self::assertIsArray($details);
        self::assertCount(2, $details, 'An empty slot is skipped; the others each get a message.');
        self::assertStringStartsWith('a.png: ', (string) $details[0]);
    }

    public function testASingleFileFieldWorksToo(): void
    {
        $this->signIn('author');
        $response = $this->app->handle(new Request(
            'POST',
            '/admin/media',
            '',
            body: [Csrf::FIELD => $this->app->csrf()->token()],
            files: ['files' => ['name' => 'a.png', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL]],
            headers: ['accept' => 'application/json'],
        ));

        self::assertSame(422, $response->status);
        self::assertStringContainsString('a.png', $response->body);
        self::assertStringContainsString('partly', $response->body);
    }

    public function testAnUploadThatPhpThrewAwayIsExplained(): void
    {
        $this->signIn('author');
        $headers = ['accept' => 'application/json', 'content-length' => '9999999999'];
        $tooBig = $this->app->handle(new Request('POST', '/admin/media', '', headers: $headers));
        self::assertSame(422, $tooBig->status);
        self::assertStringContainsString('larger than the server allows', $tooBig->body);

        $plain = $this->app->handle(new Request('POST', '/admin/media', '', headers: ['content-length' => '9999999999']));
        self::assertSame(302, $plain->status);

        $noToken = $this->app->handle(new Request('POST', '/admin/media', '', headers: ['accept' => 'application/json']));
        self::assertSame(419, $noToken->status, 'Without the token and without a reason, it is still refused.');
    }

    public function testTheLimitNeverExceedsWhatPhpAccepts(): void
    {
        self::assertLessThanOrEqual(20 * 1048576, Media::limitBytes(20));
        self::assertSame(1048576, Media::limitBytes(1));
        self::assertLessThanOrEqual(Media::parseSize((string) ini_get('upload_max_filesize')) ?: PHP_INT_MAX, Media::limitBytes(9999));
    }

    public function testShorthandSizes(): void
    {
        self::assertSame(2097152, Media::parseSize('2M'));
        self::assertSame(1073741824, Media::parseSize('1G'));
        self::assertSame(512 * 1024, Media::parseSize('512k'));
        self::assertSame(8192, Media::parseSize('8192'));
        self::assertSame(0, Media::parseSize('-1'));
        self::assertSame(0, Media::parseSize(''));
        self::assertSame(0, Media::parseSize('lots'));
    }

    public function testAnSvgIsStoredAsCleanedMarkup(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)" width="40" height="20">'
            . '<defs><style>.cls-1{fill:#211f60}</style><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient>'
            . '<path id="a" d="M0 0h5v5z"/></defs><script>alert(2)</script>'
            . '<rect class="cls-1" fill="url(#g)" ONCLICK="alert(3)" width="5" height="5"/><use href="#a"/>'
            . '<a xlink:href="javascript:alert(4)" xmlns:xlink="http://www.w3.org/1999/xlink"><rect/></a></svg>';

        $item = $this->app->media()->storeFile($this->source($svg, 'logo.svg'), 'Logo.SVG', null);

        $stored = (string) file_get_contents($this->dir . '/uploads/' . $item['path']);
        self::assertMatchesRegularExpression('#^\d{4}/\d{2}/logo\.svg$#', $item['path']);
        self::assertSame('image/svg+xml', $item['mime']);
        self::assertSame([40, 20], [$item['width'], $item['height']]);
        self::assertSame(strlen($stored), $item['size']);
        self::assertNotSame($svg, $stored);
        self::assertStringStartsWith("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<svg", $stored);
        foreach (['script', 'alert', 'onload', 'onclick', 'javascript', '<a'] as $payload) {
            self::assertStringNotContainsStringIgnoringCase($payload, $stored);
        }
        self::assertStringContainsString('<style>.cls-1{fill:#211f60}</style>', $stored);
        self::assertStringContainsString('fill="url(#g)"', $stored);
        self::assertStringContainsString('<use href="#a"/>', $stored);
    }

    /** @return array<string, array{string}> */
    public static function unsafeSvgs(): array
    {
        $open = '<svg xmlns="http://www.w3.org/2000/svg">';

        return [
            'xxe' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . $open . '<text>&x;</text></svg>'],
            'billion laughs' => ['<!DOCTYPE svg [<!ENTITY a "aaaa"><!ENTITY b "&a;&a;&a;&a;">]>' . $open . '<text>&b;</text></svg>'],
            'stylesheet' => ['<?xml version="1.0"?><?xml-stylesheet href="x.css"?>' . $open . '</svg>'],
            'style import' => [$open . '<style>@import url(#x);</style></svg>'],
            'style url' => [$open . '<style>.a{fill:url(https://evil/x)}</style></svg>'],
            'not xml' => ['<svg><g></svg>'],
            'html' => ['<html xmlns="http://www.w3.org/1999/xhtml"><script>alert(1)</script></html>'],
        ];
    }

    #[DataProvider('unsafeSvgs')]
    public function testAnUnsafeSvgIsRefusedAndNothingIsStored(string $svg): void
    {
        $this->assertRefused($svg, 'bad.svg');

        self::assertSame([], $this->app->media()->list()['items']);
        self::assertSame([], glob($this->dir . '/uploads/*/*/*') ?: []);
    }

    /** @return array<string, array{string}> */
    public static function droppedPayloads(): array
    {
        return [
            'plain script' => ['<script>alert(1)</script>'],
            'prefixed script' => ['<s:script xmlns:s="http://www.w3.org/2000/svg">alert(1)</s:script>'],
            'script in cdata' => ['<script><![CDATA[alert(1)]]></script>'],
            'handler in any case' => ['<rect ONLOAD="alert(1)"/>'],
            'javascript link' => ['<a xmlns:xlink="http://www.w3.org/1999/xlink" xlink:href="javascript:alert(1)"><rect/></a>'],
            'external use' => ['<use href="https://evil/x.svg#a"/>'],
            'data image' => ['<image href="data:image/svg+xml;base64,AAAA"/>'],
            'foreign object' => ['<foreignObject><iframe xmlns="http://www.w3.org/1999/xhtml"/></foreignObject>'],
            'animate' => ['<rect><animate attributeName="href" to="javascript:alert(1)"/></rect>'],
            'set' => ['<rect><set attributeName="onmouseover" to="alert(1)"/></rect>'],
            'style attribute' => ['<rect style="fill:url(javascript:alert(1))"/>'],
        ];
    }

    #[DataProvider('droppedPayloads')]
    public function testAPayloadInAnSvgNeverReachesTheDisk(string $body): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">' . $body . '</svg>';

        $item = $this->app->media()->storeFile($this->source($svg, 'p.svg'), 'p.svg', null);

        $stored = (string) file_get_contents($this->dir . '/uploads/' . $item['path']);
        foreach (['script', 'alert', 'javascript', 'evil', 'data:', 'onload', 'iframe', 'foreign', 'animate', '<set', 'href'] as $payload) {
            self::assertStringNotContainsStringIgnoringCase($payload, $stored);
        }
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

    /** The type a JPEG or PNG is kept as: WebP where GD writes it (Media::webp()), as CI's does. */
    private static function kept(string $extension): string
    {
        return function_exists('imagewebp') ? 'webp' : $extension;
    }

    /** Where the 480w copy of a stored image sent as $extension is. */
    private function copy(string $path, string $extension): string
    {
        return $this->dir . '/uploads/' . self::base($path) . '-480w.' . self::kept($extension);
    }

    /** A stored path without its extension. */
    private static function base(string $path): string
    {
        return (string) preg_replace('/\.[a-z0-9]+$/', '', $path);
    }

    private static function requireWebp(): void
    {
        if (!function_exists('imagewebp')) {
            self::markTestSkipped('GD cannot write WebP.');
        }
    }

    private static function requireGd(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD is not loaded.');
        }
    }

    /**
     * A picture made with GD, a gradient so that its copies are lighter; a PNG has a transparent corner.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function picture(int $width, int $height, string $type): string
    {
        $image = imagecreatetruecolor($width, $height) ?: self::fail();
        for ($x = 0; $x < $width; $x++) {
            imageline($image, $x, 0, $x, $height - 1, (int) imagecolorallocate($image, min(255, intdiv($x * 255, $width)), 80, 160));
        }
        $path = $this->dir . '/source/' . bin2hex(random_bytes(4)) . '.' . $type;
        match ($type) {
            'jpg' => imagejpeg($image, $path, 95),
            'webp' => imagewebp($image, $path, 95),
            default => (function () use ($image, $path): void {
                imagealphablending($image, false);
                imagesavealpha($image, true);
                imagefilledrectangle($image, 0, 0, 99, 99, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
                imagepng($image, $path);
            })(),
        };

        return $path;
    }

    /** An image block of the library image, drawn as the site draws it. */
    /**
     * @param array<string, mixed> $column the column's style
     * @param list<array<string, mixed>> $after what the column holds after the image
     */
    private function drawImage(int $id, array $column = [], array $after = []): string
    {
        $image = ['id' => 'i1', 'type' => 'image', 'content' => ['media' => $id]];
        $document = ['v' => 1, 'sections' => [['id' => 's1', 'type' => 'section', 'style' => [], 'children' => [
            ['id' => 'c1', 'type' => 'column', 'style' => $column, 'children' => [$image, ...$after]],
        ]]]];
        $media = $this->app->media();
        $clean = Layout::clean($document, null, true, true, static fn (int $image): ?array => $media->image($image));

        return Layout::render($clean, new View([LUMOS_ROOT . '/views'], new Translator('en', []), '', ['app' => $this->app]))['html'];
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

    private function signIn(string $role, ?int $roleId = null): int
    {
        $roleId ??= (int) (new Roles(self::$db))->idOf($role);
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
