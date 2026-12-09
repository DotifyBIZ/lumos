<?php

declare(strict_types=1);

namespace Dotify\Lumos\Media;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;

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
    /** Extension => the one MIME type its content must have. No SVG, HTML or script is ever allowed. */
    public const TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'pdf' => 'application/pdf',
    ];

    private const MAX_SLUG = 80;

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

    public function __construct(
        private readonly Database $db,
        private readonly string $uploadsRoot,
        private readonly int $maxBytes,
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

    /** @return Item|null */
    public function find(int $id): ?array
    {
        $row = $this->db->one('SELECT * FROM media WHERE id = ?', [$id]);

        return $row === null ? null : self::item($row);
    }

    /**
     * Newest first; the search matches the file name and the alt text.
     *
     * @return array{items: list<Item>, hasMore: bool}
     */
    public function list(string $search = '', int $page = 1, int $perPage = 24): array
    {
        $page = max(1, $page);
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

    public function updateAlt(int $id, string $alt): void
    {
        $this->db->update('media', ['alt' => mb_substr(trim($alt), 0, 500)], ['id' => $id]);
    }

    /** Removes the row and then the file. */
    public function delete(int $id): void
    {
        $item = $this->find($id);
        if ($item === null) {
            return;
        }
        $this->db->delete('media', ['id' => $id]);
        $file = $this->uploadsRoot . '/' . $item['path'];
        if (self::isStoredPath($item['path']) && is_file($file)) {
            unlink($file);
        }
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
        $mime = self::TYPES[$extension] ?? null;
        if ($mime === null) {
            throw new ValidationException(['file' => 'This type of file is not allowed. Use JPG, PNG, GIF, WebP, AVIF or PDF.']);
        }
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size === 0) {
            throw new ValidationException(['file' => 'The file is empty.']);
        }
        if ($size > $this->maxBytes) {
            throw new ValidationException(['file' => 'The file is larger than the upload limit.']);
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        if ($finfo->file($path) !== $mime) {
            throw new ValidationException(['file' => 'The content of the file does not match its type.']);
        }
        if (self::holdsPhpCode($path)) {
            throw new ValidationException(['file' => 'The file contains program code and was refused.']);
        }
        $width = null;
        $height = null;
        if ($mime !== 'application/pdf') {
            $info = getimagesize($path);
            if ($info === false || $info['mime'] !== $mime || $info[0] < 1 || $info[1] < 1) {
                throw new ValidationException(['file' => 'The file is not a valid image.']);
            }
            [$width, $height] = $info;
        }

        $directory = gmdate('Y/m');
        $target = $this->uniquePath($directory, self::slug(pathinfo($original, PATHINFO_FILENAME)), $extension);
        $full = $this->uploadsRoot . '/' . $target;
        if (!is_dir(dirname($full)) && !mkdir(dirname($full), 0755, true) && !is_dir(dirname($full))) {
            throw new ValidationException(['file' => 'The server could not save the file.']);
        }
        $placed = $uploaded ? move_uploaded_file($path, $full) : copy($path, $full);
        if (!$placed) {
            throw new ValidationException(['file' => 'The server could not save the file.']);
        }
        chmod($full, 0644);

        try {
            $id = $this->db->insert('media', [
                'path' => $target,
                'filename' => $original,
                'mime' => $mime,
                'size' => $size,
                'width' => $width,
                'height' => $height,
                'alt' => '',
                'uploaded_by' => $userId,
                'created_at' => Database::now(),
            ]);
        } catch (\Throwable $exception) {
            unlink($full);
            throw $exception;
        }

        return $this->find($id) ?? throw new \LogicException('The media row was just inserted.');
    }

    private function uniquePath(string $directory, string $slug, string $extension): string
    {
        $extension = $extension === 'jpeg' ? 'jpg' : $extension;
        for ($n = 1;; $n++) {
            $candidate = $directory . '/' . $slug . ($n > 1 ? '-' . $n : '') . '.' . $extension;
            $taken = file_exists($this->uploadsRoot . '/' . $candidate)
                || $this->db->value('SELECT id FROM media WHERE path = ?', [$candidate]) !== null;
            if (!$taken) {
                return $candidate;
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
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $name);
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
            if (preg_match('/<\?(php|=)/i', $tail . $chunk) === 1) {
                fclose($handle);

                return true;
            }
            $tail = substr($chunk, -5);
        }
        fclose($handle);

        return false;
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
