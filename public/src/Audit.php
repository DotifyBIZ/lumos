<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Database\Database;

/**
 * The activity log: who changed what, and from where. Actions are dotted
 * names such as "user.created"; the subject names the thing changed, such as
 * "user:5". Details never hold a secret or a password.
 */
final class Audit
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, scalar|null> $details */
    public function record(?int $userId, string $action, string $subject, string $ip, array $details = []): void
    {
        $this->db->insert('audit_log', [
            'user_id' => $userId,
            'action' => substr($action, 0, 100),
            'subject' => mb_substr($subject, 0, 190),
            'details' => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'ip' => substr($ip, 0, 45),
            'created_at' => Database::now(),
        ]);
    }

    /** @return list<array{id: int, created_at: string, action: string, subject: string, ip: string, user: string|null, details: array<string, mixed>}> */
    public function recent(int $limit = 50, int $offset = 0, string $action = ''): array
    {
        $where = $action === '' ? '' : 'WHERE a.action LIKE ?';
        $params = $action === '' ? [] : [str_replace(['%', '_'], ['\\%', '\\_'], $action) . '%'];
        $rows = $this->db->all(
            "SELECT a.*, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
             $where ORDER BY a.id DESC LIMIT " . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset),
            $params,
        );

        return array_map(static function (array $row): array {
            $details = json_decode((string) ($row['details'] ?? ''), true);

            return [
                'id' => (int) $row['id'],
                'created_at' => (string) $row['created_at'],
                'action' => (string) $row['action'],
                'subject' => (string) $row['subject'],
                'ip' => (string) $row['ip'],
                'user' => isset($row['user_name']) ? (string) $row['user_name'] : null,
                'details' => is_array($details) ? $details : [],
            ];
        }, $rows);
    }
}
