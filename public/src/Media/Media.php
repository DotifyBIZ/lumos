<?php

declare(strict_types=1);

namespace Dotify\Lumos\Media;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Logger;

/**
 * The media library: files under the uploads folder and one database row each.
 * An upload is a trust boundary. Only the types in TYPES are accepted; the
 * content must be what the extension says; and the stored name is made here,
 * from letters and digits only, so the uploader's name never reaches the disk.
 *
 * @phpstan-type Item array{
 *     id: int, path: string, filename: string, mime: string, size: int, width: int|null, height: int|null,
 *     alt: string, uploaded_by: int|null, created_at: string
 * }
 */
final class Media
{
    /** Extension => the one MIME type its content must have. SVG is rebuilt by Svg and JSON must be a Lottie animation (lottieSize()); HTML and script are never allowed. */
    public const TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'pdf' => 'application/pdf',
        'json' => 'application/json',
    ];

    /** The widths of the smaller copies of an image (makeCopies()), each made only below the image's own width. */
    private const WIDTHS = [480, 960, 1600];

    /** The types that get copies; GIF, SVG and AVIF stay as they are. */
    /** The setting with the largest file in MB: uploads also stay within PHP's limits, imports do not. */
    public const LARGEST = 'media.max_upload_mb';

    private const COPIED = ['image/jpeg', 'image/png', 'image/webp'];

    /** The longest side, in pixels, a stored photo or picture keeps (webp()). */
    public const LONGEST = 2560;

    /** The quality of a photo saved as WebP; a PNG is saved without loss. */
    private const QUALITY = 80;

    /**
     * The most that memory_limit is raised to for one image: GD holds the whole picture, 4 bytes a pixel, so this is
     * about 110 MP. An image that needs more keeps sending the original.
     */
    private const MAX_MEMORY = 512 * 1048576;

    /** The seconds one request spends on copies; the images left over get theirs from the "images" task. */
    private const COPY_SECONDS = 10;

    private const MAX_SLUG = 80;

    private const MAX_PAGE = 100000;

    private const POLISH = ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z'];

    private const UPLOAD_ERRORS = [
        UPLOAD_ERR_INI_SIZE => 'The file is larger than the server allows.',
        UPLOAD_ERR_FORM_SIZE => 'The file is larger than the server allows.',
        UPLOAD_ERR_PARTIAL => 'The file was only partly uploaded. Try again.',
        UPLOAD_ERR_NO_FILE => 'No file was chosen.',
        UPLOAD_ERR_NO_TMP_DIR => 'The server has no folder for uploads.',
        UPLOAD_ERR_CANT_WRITE => 'The server could not save the file.',
        UPLOAD_ERR_EXTENSION => 'The server stopped the upload.',
    ];

    /** The seconds this request has spent on copies (COPY_SECONDS). */
    private float $copyTime = 0.0;

    /**
     * @param int      $maxBytes     the largest upload: the media setting, and no more than PHP accepts in a request
     * @param int|null $maxFileBytes the largest file already on this server, such as an import's download: the media
     *                               setting alone, as PHP's upload limits do not apply to it; $maxBytes when null
     * @param bool     $copies       whether images get smaller copies, when the server has GD
     * @param Logger|null $log       where an image too large for copies is noted
     */
    public function __construct(
        private readonly Database $db,
        private readonly string $uploadsRoot,
        private readonly int $maxBytes,
        private readonly ?int $maxFileBytes = null,
        private readonly bool $copies = true,
        private readonly ?Logger $log = null,
    ) {
    }

    /**
     * Stores one entry of $_FILES. Only a file PHP itself received is accepted.
     *
     * @param array<string, mixed> $file
     * @return Item
     */
    public function storeUpload(array $file, ?int $userId): array
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            $error = is_int($error) ? $error : UPLOAD_ERR_NO_FILE;
            throw new ValidationException(['file' => self::UPLOAD_ERRORS[$error] ?? 'The file could not be uploaded.']);
        }
        $tmp = $file['tmp_name'] ?? '';
        $name = $file['name'] ?? '';
        if (!is_string($tmp) || !is_string($name) || !is_uploaded_file($tmp)) {
            throw new ValidationException(['file' => 'The file could not be uploaded.']);
        }

        return $this->store($tmp, $name, $userId, true);
    }

    /**
     * Stores a file already on this server, such as one an importer wrote. The
     * caller vouches for the path: it must never come from a request.
     *
     * @return Item
     */
    public function storeFile(string $path, string $originalName, ?int $userId): array
    {
        return $this->store($path, $originalName, $userId, false);
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    public function maxFileBytes(): int
    {
        return $this->maxFileBytes ?? $this->maxBytes;
    }

    /** @return Item|null */
    public function find(int $id): ?array
    {
        $row = $this->db->one('SELECT * FROM media WHERE id = ?', [$id]);

        return $row === null ? null : self::item($row);
    }

    /**
     * An image as a page draws it, or null when the file is gone or is not an image; with $animation, a Lottie
     * animation instead, and nothing else.
     *
     * @return array{src: string, width: int|null, height: int|null}|null
     */
    public function image(int $id, bool $animation = false): ?array
    {
        $item = $this->find($id);
        if ($item === null || !str_starts_with($item['mime'], $animation ? 'application/json' : 'image/')) {
            return null;
        }

        return ['src' => self::urlPath($item), 'width' => $item['width'], 'height' => $item['height']];
    }

    /**
     * An image's smaller copies and then the image itself, for a srcset; empty when it has no copies. The image is its
     * id, or its address below the site (/uploads/...), as a background keeps it.
     *
     * @return list<array{src: string, width: int}>
     */
    public function srcset(int|string $image): array
    {
        $row = is_int($image)
            ? $this->db->one('SELECT path, width, sizes FROM media WHERE id = ?', [$image])
            : (str_starts_with($image, '/uploads/')
                ? $this->db->one('SELECT path, width, sizes FROM media WHERE path = ?', [substr($image, 9)]) : null);
        $widths = $row === null ? [] : self::widths($row['sizes']);
        if ($row === null || $widths === [] || $row['width'] === null) {
            return [];
        }
        $set = array_map(
            static fn (int $width): array => ['src' => '/uploads/' . self::copyPath((string) $row['path'], $width), 'width' => $width],
            $widths,
        );

        return [...$set, ['src' => '/uploads/' . $row['path'], 'width' => (int) $row['width']]];
    }

    /**
     * Makes the copies of up to $count images that have not had them yet, such as those uploaded before GD was there,
     * for as long as COPY_SECONDS allows: a large photo takes seconds.
     *
     * @return int the images tried
     */
    public function makeMissingCopies(int $count): int
    {
        if (!$this->makesCopies()) {
            return 0;
        }
        $rows = $this->db->all(
            "SELECT * FROM media WHERE sizes IS NULL AND mime IN ('" . implode("', '", self::COPIED) . "')"
            . ' ORDER BY id LIMIT ' . max(1, $count),
        );
        $tried = 0;
        foreach ($rows as $row) {
            if (!$this->makeCopies(self::item($row))) {
                break;
            }
            $tried++;
        }

        return $tried;
    }

    /**
     * The memory_limit, in bytes, that copying an image of $pixels needs, its largest copy being $copyPixels, when PHP
     * allows $limit (0 for no limit) and $used is taken: 0 when $limit is enough, null when even MAX_MEMORY is not.
     * The picture and its largest copy are held at once, 4 bytes a pixel, with a tenth more for GD's rows and the
     * file reader; the source is freed before the smaller copies are made from the largest.
     */
    public static function memoryFor(int $pixels, int $copyPixels, int $limit, int $used): ?int
    {
        $needed = $used + (int) ceil(($pixels + $copyPixels) * 4 * 1.1);
        if ($needed <= ($limit > 0 ? $limit : self::MAX_MEMORY)) {
            return 0;
        }

        return $limit > 0 && $needed <= self::MAX_MEMORY ? (int) ceil($needed / 1048576) * 1048576 : null;
    }

    /** An SVG of the library as an icon a page holds inline (Svg::inline()); null when it is not one. */
    public function svg(int $id): ?string
    {
        $item = $this->find($id);
        $xml = $item !== null && $item['mime'] === 'image/svg+xml' ? @file_get_contents($this->uploadsRoot . '/' . $item['path']) : false;

        return is_string($xml) ? Svg::inline($xml) : null;
    }

    /**
     * Newest first; the search matches the file name and the alt text.
     *
     * @return array{items: list<Item>, hasMore: bool}
     */
    public function list(string $search = '', int $page = 1, int $perPage = 24): array
    {
        $page = max(1, min(self::MAX_PAGE, $page));
        $perPage = max(1, min(100, $perPage));
        $where = '';
        $params = [];
        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $where = 'WHERE filename LIKE ? OR alt LIKE ?';
            $params = [$like, $like];
        }
        $rows = $this->db->all(
            "SELECT * FROM media $where ORDER BY id DESC LIMIT " . ($perPage + 1) . ' OFFSET ' . (($page - 1) * $perPage),
            $params,
        );

        return ['items' => array_map(self::item(...), array_slice($rows, 0, $perPage)), 'hasMore' => count($rows) > $perPage];
    }

    /**
     * Stores a file's description. $base is the description the admin started from: if someone else changed it
     * since, a save that changes it too stores nothing and returns their description; one that left it as it was
     * keeps theirs. Null when nothing clashed.
     */
    public function updateAlt(int $id, string $alt, ?string $base = null): ?string
    {
        $clean = static fn (string $text): string => mb_substr(trim(mb_scrub($text)), 0, 500);
        $alt = $clean($alt);

        return $this->db->transaction(function (Database $db) use ($id, $alt, $base, $clean): ?string {
            $stored = (string) $db->value('SELECT alt FROM media WHERE id = :id FOR UPDATE', ['id' => $id]);
            if ($base !== null && $clean($base) !== $stored) {
                if ($alt !== $clean($base) && $alt !== $stored) {
                    return $stored;
                }

                return null;
            }
            $db->update('media', ['alt' => $alt], ['id' => $id]);

            return null;
        });
    }

    /** Removes the copies, the file and then the row, so a file that cannot be removed is never reported as deleted. */
    public function delete(int $id): void
    {
        $item = $this->find($id);
        if ($item === null) {
            return;
        }
        foreach (array_slice($this->srcset($id), 0, -1) as $copy) {
            @unlink($this->uploadsRoot . substr($copy['src'], strlen('/uploads'))); // a copy left behind only takes a name
        }
        $file = $this->uploadsRoot . '/' . $item['path'];
        if (self::isStoredPath($item['path']) && is_file($file) && !unlink($file) && is_file($file)) {
            throw new ValidationException(['file' => 'The server could not delete the file.']);
        }
        $this->db->delete('media', ['id' => $id]);
    }

    /**
     * Where a file is used: the entries (pages, posts, theme parts) whose featured image, search image or layout
     * names it, as an id (image, gallery, icon "media:<id>") or by its address (a background), and the site settings
     * that hold it ("site.logo", "site.favicon").
     *
     * @param Item $item
     * @return array{entries: list<array{id: int, type: string, path: string, title: string}>, settings: list<string>}
     */
    public function uses(array $item): array
    {
        $id = $item['id'];
        $address = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], self::urlPath($item));
        $rows = $this->db->all(
            'SELECT id, type, path, title FROM content
             WHERE image_id = :id OR seo REGEXP :seo OR body REGEXP :body OR body LIKE :address
             ORDER BY title, id',
            ['id' => $id, 'seo' => '"image":' . $id . '([^0-9]|$)', 'body' => '"media":' . $id . '([^0-9]|$)|"media:' . $id . '"',
                'address' => '%' . $address . '%'],
        );
        $entries = [];
        foreach ($rows as $row) {
            $entries[] = [
                'id' => (int) $row['id'],
                'type' => (string) $row['type'],
                'path' => (string) $row['path'],
                'title' => (string) $row['title'],
            ];
        }
        $settings = array_map(
            static fn (array $row): string => (string) $row['name'],
            $this->db->all(
                "SELECT name FROM settings WHERE name IN ('site.logo', 'site.favicon') AND value = :id ORDER BY name",
                ['id' => (string) $id],
            ),
        );

        return ['entries' => $entries, 'settings' => $settings];
    }

    /** A php.ini size such as "2M", "512K" or "1G" in bytes; 0 for no limit or nonsense. */
    public static function parseSize(string $value): int
    {
        if (preg_match('/^\s*(\d+)\s*([KMG]?)B?\s*$/i', $value, $match) !== 1) {
            return 0;
        }
        $power = ['' => 0, 'K' => 1, 'M' => 2, 'G' => 3][strtoupper($match[2])];

        return (int) $match[1] * 1024 ** $power;
    }

    /** The largest file that gets through: the site's setting, but never more than PHP itself accepts. */
    public static function limitBytes(int $settingMb): int
    {
        $limits = [max(1, $settingMb) * 1048576];
        foreach (['upload_max_filesize', 'post_max_size'] as $name) {
            $bytes = self::parseSize((string) ini_get($name));
            if ($bytes > 0) {
                $limits[] = $bytes;
            }
        }

        return min($limits);
    }

    /**
     * The path of the file below the site root, such as /uploads/2026/12/photo.jpg.
     *
     * @param Item $item
     */
    public static function urlPath(array $item): string
    {
        return '/uploads/' . $item['path'];
    }

    /**
     * @return Item
     */
    private function store(string $path, string $originalName, ?int $userId, bool $uploaded): array
    {
        $original = self::cleanName($originalName);
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        // A HEIC photo, on a server that can read it, comes in as the JPEG it holds, and from there as any photo.
        $jpeg = in_array($extension, ['heic', 'heif'], true) ? $this->fromHeic($path, $uploaded) : null;
        if ($jpeg !== null) {
            try {
                return $this->store($jpeg, pathinfo($original, PATHINFO_FILENAME) . '.jpg', $userId, false);
            } finally {
                @unlink($jpeg);
            }
        }
        $mime = self::TYPES[$extension] ?? null;
        if ($mime === null) {
            throw new ValidationException(['file' => self::refusal($extension)]);
        }
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size === 0) {
            throw new ValidationException(['file' => 'The file is empty.']);
        }
        if ($size > ($uploaded ? $this->maxBytes : $this->maxFileBytes())) {
            throw new ValidationException(['file' => 'The file is larger than the upload limit.']);
        }
        $isSvg = $extension === 'svg';
        $isJson = $extension === 'json';
        // libmagic reports SVG and JSON inconsistently, so they are judged by Svg::clean and lottieSize() alone.
        if (!$isSvg && !$isJson && (new \finfo(FILEINFO_MIME_TYPE))->file($path) !== $mime) {
            throw new ValidationException(['file' => 'The content of the file does not match its type.']);
        }
        if (self::holdsPhpCode($path)) {
            throw new ValidationException(['file' => 'The file contains program code and was refused.']);
        }
        $width = null;
        $height = null;
        $cleaned = null;
        if ($isSvg) {
            $cleaned = Svg::clean((string) file_get_contents($path));
            $size = strlen($cleaned);
            [$width, $height] = Svg::size($cleaned);
        } elseif ($isJson) {
            [$width, $height] = self::lottieSize((string) file_get_contents($path))
                ?? throw new ValidationException(['file' => 'This JSON file is not a Lottie animation.']);
        } elseif ($mime !== 'application/pdf') {
            $info = getimagesize($path);
            if ($info === false || $info['mime'] !== $mime || $info[0] < 1 || $info[1] < 1) {
                throw new ValidationException(['file' => 'The file is not a valid image.']);
            }
            [$width, $height] = $info;
        }
        // A JPEG, PNG or WebP is kept as a WebP no larger than LONGEST; the file that was sent is not kept.
        $webp = in_array($mime, self::COPIED, true) ? $this->webp($path, $mime, (int) $width, (int) $height) : null;
        if ($webp !== null) {
            [$path, $width, $height] = $webp;
            [$mime, $extension, $uploaded] = ['image/webp', 'webp', false];
            $size = (int) filesize($path);
        }
        try {
            return $this->place($path, $original, $extension, $mime, $size, $width, $height, $cleaned, $userId, $uploaded);
        } finally {
            if ($webp !== null) {
                @unlink($webp[0]);
            }
        }
    }

    /**
     * Takes a name for a checked file and puts it there: the cleaned markup of an SVG, never its original bytes.
     *
     * @return Item
     */
    private function place(
        string $path,
        string $original,
        string $extension,
        string $mime,
        int $size,
        ?int $width,
        ?int $height,
        ?string $cleaned,
        ?int $userId,
        bool $uploaded,
    ): array {
        $directory = gmdate('Y/m');
        $folder = $this->uploadsRoot . '/' . $directory;
        if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) {
            throw new ValidationException(['file' => 'The server could not save the file.']);
        }
        [$id, $target] = $this->claim($directory, self::slug(pathinfo($original, PATHINFO_FILENAME)), $extension, [
            'filename' => $original,
            'mime' => $mime,
            'size' => $size,
            'width' => $width,
            'height' => $height,
            'alt' => '',
            'uploaded_by' => $userId,
            'created_at' => Database::now(),
        ]);
        // The row is ours now, and so is the name: nobody else writes to this path.
        $full = $this->uploadsRoot . '/' . $target;
        $placed = match (true) {
            $cleaned !== null => file_put_contents($full, $cleaned) !== false, // the cleaned markup, never the original bytes
            $uploaded => move_uploaded_file($path, $full),
            default => copy($path, $full),
        };
        if (!$placed) {
            if (is_file($full)) {
                unlink($full);
            }
            $this->db->delete('media', ['id' => $id]);
            throw new ValidationException(['file' => 'The server could not save the file.']);
        }
        chmod($full, 0644);
        $item = $this->find($id) ?? throw new \LogicException('The media row was just inserted.');
        $this->makeCopies($item);

        return $item;
    }

    /**
     * A JPEG, PNG or WebP as a WebP: upright, no larger than LONGEST, without its EXIF (the place a photo was taken
     * among it). A photo is saved at QUALITY, a PNG without loss. Null leaves the file as it is: the server cannot
     * write WebP, the picture is too large for the memory PHP allows, or it is a WebP that is already small enough.
     *
     * @return array{0: string, 1: int, 2: int}|null a temporary file, to be removed, and its width and height
     */
    private function webp(string $path, string $mime, int $width, int $height): ?array
    {
        if (!$this->makesCopies() || !function_exists('imagewebp') || (imagetypes() & IMG_WEBP) === 0) {
            return null;
        }
        @getimagesize($path, $info);
        $orientation = $mime === 'image/jpeg' ? self::orientation($info['APP1'] ?? '') : 1;
        $quarter = $orientation >= 5;
        [$shownWidth, $shownHeight] = $quarter ? [$height, $width] : [$width, $height];
        $scale = min(1, self::LONGEST / max($shownWidth, $shownHeight));
        if ($mime === 'image/webp' && $scale >= 1) {
            return null;
        }
        [$newWidth, $newHeight] = [max(1, (int) round($shownWidth * $scale)), max(1, (int) round($shownHeight * $scale))];
        $limit = (string) ini_get('memory_limit');
        $memory = self::memoryFor($width * $height, $newWidth * $newHeight, self::parseSize($limit), memory_get_usage(true));
        if ($memory === null || ($memory > 0 && @ini_set('memory_limit', (string) $memory) === false)) {
            $this->log?->warning('An image is too large to save as WebP', ['pixels' => $width * $height]);

            return null;
        }
        $target = (string) tempnam(sys_get_temp_dir(), 'lumos-webp-');
        $saved = false;
        try {
            $image = match ($mime) {
                'image/jpeg' => @imagecreatefromjpeg($path),
                'image/png' => @imagecreatefrompng($path),
                default => @imagecreatefromwebp($path),
            };
            $picture = $image === false ? null : ($scale >= 1 ? $image : self::resized(
                $image,
                $quarter ? $newHeight : $newWidth,
                $quarter ? $newWidth : $newHeight,
            ));
            unset($image); // the picture is the bulk of the memory
            $picture = $picture === null ? null : self::upright($picture, $orientation);
            if ($picture !== null && (imageistruecolor($picture) || imagepalettetotruecolor($picture))) {
                imagesavealpha($picture, true);
                $saved = imagewebp($picture, $target, $mime === 'image/png' ? IMG_WEBP_LOSSLESS : self::QUALITY)
                    && (int) filesize($target) > 0;
            }
        } finally {
            unset($image, $picture);
            if ($memory > 0) {
                @ini_set('memory_limit', $limit);
            }
            if (!$saved) {
                @unlink($target);
            }
        }

        return $saved ? [$target, $newWidth, $newHeight] : null;
    }

    /**
     * A HEIC or HEIF photo as a JPEG, upright and without its EXIF, when the server's Imagick can read HEIC; null
     * otherwise, and the photo is refused (refusal()). Only a file that is one by its content is read, by the HEIC
     * coder alone, so a file that only says it is HEIC never reaches another of ImageMagick's coders.
     *
     * @return string|null a temporary file, to be removed
     */
    private function fromHeic(string $path, bool $uploaded): ?string
    {
        $size = is_file($path) ? (int) filesize($path) : 0;
        if (!self::readsHeic() || $size === 0 || $size > ($uploaded ? $this->maxBytes : $this->maxFileBytes())) {
            return null;
        }
        if (!in_array((new \finfo(FILEINFO_MIME_TYPE))->file($path), ['image/heic', 'image/heif'], true)) {
            return null;
        }
        $target = (string) tempnam(sys_get_temp_dir(), 'lumos-heic-');
        try {
            $photo = new \Imagick();
            $photo->readImage('heic:' . $path);
            $photo->setIteratorIndex(0);
            $photo->autoOrient();
            $photo->stripImage();
            $photo->setImageFormat('jpeg');
            $photo->setImageCompressionQuality(92);
            $photo->writeImage('jpeg:' . $target);
            $photo->clear();

            return $target;
        } catch (\ImagickException) {
            @unlink($target);

            return null;
        }
    }

    /** Whether this server can read HEIC photos: Imagick built with libheif. */
    public static function readsHeic(): bool
    {
        return class_exists(\Imagick::class) && \Imagick::queryFormats('HEIC') !== [];
    }

    private function makesCopies(): bool
    {
        return $this->copies && function_exists('imagecreatetruecolor');
    }

    /**
     * Makes the smaller copies of a JPEG, PNG or WebP (copy()), unless this request has spent COPY_SECONDS on copies:
     * then the image is left to makeMissingCopies().
     *
     * @param Item $item
     * @return bool false when the time was spent and nothing was done
     */
    private function makeCopies(array $item): bool
    {
        if (!in_array($item['mime'], self::COPIED, true) || !$this->makesCopies()) {
            return true;
        }
        if ($this->copyTime >= self::COPY_SECONDS) {
            return false;
        }
        $start = microtime(true);
        try {
            $this->copy($item);
        } finally {
            $this->copyTime += microtime(true) - $start;
        }

        return true;
    }

    /**
     * Makes the smaller copies of an image beside it, as photo-480w.jpg, in its own type, and records their widths. A
     * copy no lighter than the image is not kept. A JPEG that its EXIF turns gets upright copies, as GD drops the EXIF,
     * and its row gets the size it shows at. The largest copy is made from the picture, which is then freed, and the
     * smaller ones from that copy; memory_limit is raised for it when PHP allows (memoryFor()).
     *
     * @param Item $item
     */
    private function copy(array $item): void
    {
        // Recorded first, so a picture that stops PHP is not tried again.
        $this->db->update('media', ['sizes' => '[]'], ['id' => $item['id']]);
        $file = $this->uploadsRoot . '/' . $item['path'];
        $size = @getimagesize($file, $info);
        if ($size === false) {
            return;
        }
        [$width, $height] = $size; // as stored
        $orientation = $item['mime'] === 'image/jpeg' ? self::orientation($info['APP1'] ?? '') : 1;
        $quarter = $orientation >= 5; // turned a quarter: it shows its height as its width
        [$shownWidth, $shownHeight] = $quarter ? [$height, $width] : [$width, $height];
        $widths = array_values(array_filter(self::WIDTHS, static fn (int $copy): bool => $copy < $shownWidth));
        if ($widths === []) {
            return;
        }
        $heightAt = static fn (int $copyWidth): int => max(1, (int) round($shownHeight * $copyWidth / $shownWidth));
        $largest = $widths[count($widths) - 1];
        $limit = (string) ini_get('memory_limit');
        $memory = self::memoryFor($width * $height, $largest * $heightAt($largest), self::parseSize($limit), memory_get_usage(true));
        if ($memory === null || ($memory > 0 && @ini_set('memory_limit', (string) $memory) === false)) {
            $this->log?->warning('An image is too large for smaller copies', ['path' => $item['path'], 'pixels' => $width * $height]);

            return;
        }
        try {
            $image = match ($item['mime']) {
                'image/jpeg' => @imagecreatefromjpeg($file),
                'image/png' => @imagecreatefrompng($file),
                default => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
            };
            $top = $image === false ? null : self::resized(
                $image,
                $quarter ? $heightAt($largest) : $largest,
                $quarter ? $largest : $heightAt($largest),
            );
            unset($image); // the picture is the bulk of the memory
            $top = $top === null ? null : self::upright($top, $orientation);
            if ($top === null) {
                return;
            }
            // A WebP saved without loss, as a PNG becomes (webp()), keeps its copies so: a logo's edges stay sharp.
            $lossless = $item['mime'] === 'image/webp' && str_contains((string) file_get_contents($file, false, null, 0, 64), 'VP8L');
            $made = [];
            foreach ($widths as $copyWidth) {
                $target = $this->uploadsRoot . '/' . self::copyPath($item['path'], $copyWidth);
                if (file_exists($target)) {
                    continue; // the name of another file
                }
                $copy = $copyWidth === $largest ? $top : self::resized($top, $copyWidth, $heightAt($copyWidth));
                if ($copy === null) {
                    continue;
                }
                $saved = match ($item['mime']) {
                    'image/jpeg' => imagejpeg($copy, $target, 82),
                    'image/png' => imagepng($copy, $target),
                    default => imagewebp($copy, $target, $lossless ? IMG_WEBP_LOSSLESS : self::QUALITY),
                };
                if ($saved && filesize($target) < $item['size']) {
                    chmod($target, 0644);
                    $made[] = $copyWidth;
                } elseif (is_file($target)) {
                    unlink($target);
                }
            }
            $this->db->update(
                'media',
                ['sizes' => json_encode($made), 'width' => $shownWidth, 'height' => $shownHeight],
                ['id' => $item['id']],
            );
        } finally {
            unset($image, $top, $copy);
            if ($memory > 0) {
                @ini_set('memory_limit', $limit);
            }
        }
    }

    /** $image resampled to $width × $height, keeping its transparency; null when GD cannot make it. */
    private static function resized(\GdImage $image, int $width, int $height): ?\GdImage
    {
        $copy = imagecreatetruecolor(max(1, $width), max(1, $height));
        if ($copy === false) {
            return null;
        }
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        imagecopyresampled($copy, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $copy;
    }

    /** $image turned and mirrored as an EXIF orientation from 2 to 8 says, so it shows upright without the EXIF. */
    private static function upright(\GdImage $image, int $orientation): ?\GdImage
    {
        $angle = [3 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0; // anticlockwise
        $turned = $angle === 0 ? $image : imagerotate($image, $angle, 0);
        if ($turned === false) {
            return null;
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($turned, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        return $turned;
    }

    /** Where the copy of a stored file at a width is: 2026/12/photo.jpg at 480 is 2026/12/photo-480w.jpg. */
    private static function copyPath(string $path, int $width): string
    {
        return (string) preg_replace('/(\.[a-z0-9]+)$/', '-' . $width . 'w$1', $path);
    }

    /** @return list<int> the widths of the copies a row records; only those Lumos makes */
    private static function widths(mixed $sizes): array
    {
        $widths = is_string($sizes) ? json_decode($sizes, true) : null;

        return is_array($widths) ? array_values(array_intersect(self::WIDTHS, $widths)) : [];
    }

    /**
     * A JPEG's EXIF orientation, from its APP1 block: 1 when it shows as stored, up to 8. Read from the block itself,
     * as hosts may lack the exif extension.
     */
    private static function orientation(string $exif): int
    {
        if (!str_starts_with($exif, "Exif\0\0")) {
            return 1;
        }
        $tiff = substr($exif, 6);
        $little = str_starts_with($tiff, 'II');
        $read = static function (int $at, int $bytes) use ($tiff, $little): int {
            $format = $bytes === 2 ? ($little ? 'v' : 'n') : ($little ? 'V' : 'N');
            $value = strlen($tiff) >= $at + $bytes ? unpack($format, $tiff, $at) : false;

            return is_array($value) ? (int) $value[1] : 0;
        };
        $directory = $read(4, 4);
        for ($entry = 0, $count = min(200, $read($directory, 2)); $entry < $count; $entry++) {
            $at = $directory + 2 + $entry * 12;
            if ($read($at, 2) === 0x0112) {
                $orientation = $read($at + 8, 2);

                return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
            }
        }

        return 1;
    }

    /**
     * Takes a free name by inserting the row: the unique index on path decides
     * when two uploads race for the same one, and the loser tries the next suffix.
     *
     * @param array<string, mixed> $columns
     * @return array{0: int, 1: string} the id and the path
     */
    private function claim(string $directory, string $slug, string $extension, array $columns): array
    {
        $extension = $extension === 'jpeg' ? 'jpg' : $extension;
        for ($n = 1;; $n++) {
            $candidate = $directory . '/' . $slug . ($n > 1 ? '-' . $n : '') . '.' . $extension;
            if (file_exists($this->uploadsRoot . '/' . $candidate)) {
                continue; // a file without a row, left by something else
            }
            try {
                return [$this->db->insert('media', ['path' => $candidate] + $columns), $candidate];
            } catch (\PDOException $exception) {
                if (($exception->errorInfo[1] ?? 0) !== 1062) {
                    throw $exception;
                }
            }
        }
    }

    /** Lower-case a-z, 0-9 and single hyphens only; never empty. */
    public static function slug(string $name): string
    {
        $name = strtr(mb_strtolower($name), self::POLISH);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $name), '-');
        $slug = rtrim(substr($slug, 0, self::MAX_SLUG), '-');

        return $slug === '' ? 'file' : $slug;
    }

    /** The base name as sent, without directories or control characters. */
    private static function cleanName(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', mb_scrub($name));
        $name = basename(str_replace('\\', '/', $name));

        return mb_substr($name, -255);
    }

    /** A picture that is also a script: the server would not run it as a .gif, but it has no business being here. */
    private static function holdsPhpCode(string $path): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return true;
        }
        $tail = '';
        while (!feof($handle)) {
            $chunk = (string) fread($handle, 65536);
            if (preg_match('/<\?php/i', $tail . $chunk) === 1) {
                fclose($handle);

                return true;
            }
            $tail = substr($chunk, -5);
        }
        fclose($handle);

        return false;
    }

    /**
     * The size of a Lottie animation (Bodymovin JSON), or null when the text is not one: an object with a version,
     * a frame rate, a first and a last frame, a size and layers.
     *
     * @return array{int, int}|null
     */
    public static function lottieSize(string $json): ?array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !is_string($data['v'] ?? null) || !is_array($data['layers'] ?? null)) {
            return null;
        }
        foreach (['fr', 'ip', 'op', 'w', 'h'] as $key) {
            if (!is_int($data[$key] ?? null) && !is_float($data[$key] ?? null)) {
                return null;
            }
        }
        $width = (int) round($data['w']);
        $height = (int) round($data['h']);

        return $data['fr'] > 0 && $data['op'] > $data['ip'] && $width > 0 && $height > 0 && $width <= 20000 && $height <= 20000
            ? [$width, $height] : null;
    }

    /** Why a file with this extension is not taken: a phone photo in HEIC gets its own way out. */
    /** Whether the library takes a file by its extension: its types, and HEIC where the server can read it. */
    public static function takes(string $extension): bool
    {
        return isset(self::TYPES[$extension]) || (in_array($extension, ['heic', 'heif'], true) && self::readsHeic());
    }

    public static function refusal(string $extension): string
    {
        return in_array($extension, ['heic', 'heif'], true)
            ? 'HEIC photos do not show in most browsers. Save it as JPG and upload it.'
            : 'This type of file is not allowed. Use JPG, PNG, GIF, WebP, AVIF, SVG, PDF or Lottie JSON.';
    }

    private static function isStoredPath(string $path): bool
    {
        return preg_match('#^\d{4}/\d{2}/[a-z0-9-]+\.[a-z0-9]+$#', $path) === 1;
    }

    /**
     * @param array<string, mixed> $row
     * @return Item
     */
    private static function item(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'path' => (string) $row['path'],
            'filename' => (string) $row['filename'],
            'mime' => (string) $row['mime'],
            'size' => (int) $row['size'],
            'width' => $row['width'] === null ? null : (int) $row['width'],
            'height' => $row['height'] === null ? null : (int) $row['height'],
            'alt' => (string) $row['alt'],
            'uploaded_by' => $row['uploaded_by'] === null ? null : (int) $row['uploaded_by'],
            'created_at' => (string) $row['created_at'],
        ];
    }
}
