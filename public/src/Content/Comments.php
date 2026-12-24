<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Comments on posts. A new one waits for approval (content.publish); visitors see only approved ones. Whether a
 * post takes them is the site's choice (comments.enabled), then the post's own (Entry::$comments). Who may write
 * them is the site's too (comments.who): anyone giving a name and an email address, or only people signed in.
 *
 * @phpstan-type Comment array{id: int, content_id: int, name: string, email: string, body: string, status: string,
 *                             created_at: string, title: string}
 */
final class Comments
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const PER_PAGE = 50;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Keeps a comment, waiting for approval. A signed-in writer's name comes from their account and no email is kept.
     *
     * @throws ValidationException
     */
    public function add(int $contentId, string $name, string $email, string $body, ?int $userId): int
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $email = trim($email);
        $body = trim(str_replace("\r\n", "\n", $body));
        $errors = [];
        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Enter your name, at most 100 characters.';
        }
        if ($userId === null && (mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $errors['email'] = 'Enter a valid email address.';
        }
        if ($body === '' || mb_strlen($body) > 5000) {
            $errors['body'] = 'Write a comment of at most 5000 characters.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $this->db->insert('comments', [
            'content_id' => $contentId,
            'user_id' => $userId,
            'name' => $name,
            'email' => $userId === null ? $email : '',
            'body' => $body,
            'status' => self::PENDING,
            'created_at' => Database::now(),
        ]);
    }

    /**
     * An imported comment as plain text, which is how comments are shown: its tags dropped, its entities decoded.
     *
     * @return array{string, string} the name and the text
     * @throws ValidationException
     */
    public static function clean(string $name, string $body): array
    {
        $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($name)))), 0, 100);
        $body = (string) preg_replace('~<(br\s*/?|/p)>~i', "\n", str_replace("\r\n", "\n", $body));
        $body = mb_substr(trim(html_entity_decode(strip_tags($body))), 0, 5000);
        if ($name === '' || $body === '') {
            throw new ValidationException(['body' => 'It has no name or no text.']);
        }

        return [$name, $body];
    }

    /**
     * Brings in a comment of another site as approved, dated as it was written; or updates the one it made before.
     *
     * @throws ValidationException
     */
    public function import(?int $id, int $contentId, string $name, string $body, string $createdAt): int
    {
        [$name, $body] = self::clean($name, $body);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $createdAt);
        $row = ['name' => $name, 'body' => $body, 'created_at' => $date === false ? Database::now() : $date->format('Y-m-d H:i:s')];
        if ($id !== null) {
            $this->db->update('comments', $row, ['id' => $id]);

            return $id;
        }

        return $this->db->insert('comments', $row + [
            'content_id' => $contentId,
            'user_id' => null,
            'email' => '',
            'status' => self::APPROVED,
        ]);
    }

    /**
     * An entry's approved comments, oldest first, as visitors see them.
     *
     * @return list<array{id: int, name: string, body: string, created_at: string}>
     */
    public function shown(int $contentId): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'body' => (string) $row['body'],
            'created_at' => (string) $row['created_at'],
        ], $this->db->all(
            'SELECT id, name, body, created_at FROM comments WHERE content_id = ? AND status = ? ORDER BY id',
            [$contentId, self::APPROVED],
        ));
    }

    /**
     * Comments with a status, newest first, a page at a time, with the title of the entry each is on.
     *
     * @return array{items: list<Comment>, more: bool}
     */
    public function listing(string $status, int $page): array
    {
        $rows = $this->db->all(
            'SELECT c.id, c.content_id, c.name, c.email, c.body, c.status, c.created_at, e.title
             FROM comments c JOIN content e ON e.id = c.content_id WHERE c.status = ? ORDER BY c.id DESC
             LIMIT ' . (self::PER_PAGE + 1) . ' OFFSET ' . ((max(1, $page) - 1) * self::PER_PAGE),
            [$status],
        );

        return [
            'items' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'content_id' => (int) $row['content_id'],
                'name' => (string) $row['name'],
                'email' => (string) $row['email'],
                'body' => (string) $row['body'],
                'status' => (string) $row['status'],
                'created_at' => (string) $row['created_at'],
                'title' => (string) $row['title'],
            ], array_slice($rows, 0, self::PER_PAGE)),
            'more' => count($rows) > self::PER_PAGE,
        ];
    }

    public function waiting(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM comments WHERE status = ?', [self::PENDING]);
    }

    public function approve(int $id): void
    {
        $this->db->update('comments', ['status' => self::APPROVED], ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->delete('comments', ['id' => $id]);
    }
}
