<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Auth\Users;
use Dotify\Lumos\Content\Drafts;
use Dotify\Lumos\Database\Database;

/**
 * What the site keeps about people, and for how long. A daily task (App::tasks) deletes form submissions and statistics after
 * privacy.submissions_months, and IP addresses after privacy.addresses_days: in the activity log, signed-in
 * browsers, sign-in attempts and the log files. Accounts never confirmed go after a week. One person's data is found,
 * exported and erased by their email address: their visitor account, comments and form submissions.
 */
final class Privacy
{
    public const SUBMISSIONS_MONTHS = 24;
    public const ADDRESSES_DAYS = 90;
    private const UNCONFIRMED_DAYS = 7;

    public function __construct(
        private readonly Database $db,
        private readonly Settings $settings,
        private readonly string $logs,
    ) {
    }

    public function submissionsMonths(): int
    {
        return max(1, $this->settings->int('privacy.submissions_months', self::SUBMISSIONS_MONTHS));
    }

    public function addressesDays(): int
    {
        return max(1, $this->settings->int('privacy.addresses_days', self::ADDRESSES_DAYS));
    }

    /** Deletes what is kept longer than allowed. */
    public function prune(int $now): void
    {
        $months = gmdate('Y-m-d H:i:s', (int) strtotime('-' . $this->submissionsMonths() . ' months', $now));
        $days = gmdate('Y-m-d H:i:s', $now - $this->addressesDays() * 86400);
        $this->db->run('DELETE FROM form_submissions WHERE created_at < ?', [$months]);
        // A record of consent is kept as long as what was sent with it.
        $this->db->run('DELETE FROM visits WHERE day < ?', [substr($months, 0, 10)]);
        $this->db->run('DELETE FROM consents WHERE created_at < ?', [$months]);
        $this->db->run("UPDATE audit_log SET ip = '' WHERE ip <> '' AND created_at < ?", [$days]);
        $this->db->run('DELETE FROM user_sessions WHERE last_seen_at < ?', [$days]);
        $this->db->run('DELETE FROM login_attempts WHERE created_at < ?', [$days]);
        $this->db->run('DELETE FROM content_drafts WHERE saved_at < ?', [gmdate('Y-m-d H:i:s', $now - Drafts::KEEP_FOR)]);
        $this->db->run(
            'DELETE FROM members WHERE confirmed_at IS NULL AND created_at < ?',
            [gmdate('Y-m-d H:i:s', $now - self::UNCONFIRMED_DAYS * 86400)],
        );
        foreach (glob($this->logs . '/lumos-*.log') ?: [] as $file) {
            if (preg_match('/lumos-(\d{4}-\d{2}-\d{2})\.log$/', $file, $day) === 1 && $day[1] . ' 23:59:59' < $days) {
                unlink($file);
            }
        }
    }

    /**
     * Everything kept about the person with this address.
     *
     * @return array{email: string, account: array<string, string|null>|null,
     *               comments: list<array{id: int, post: string, name: string, body: string, status: string, created_at: string}>,
     *               submissions: list<array{id: int, form: string, page: string, data: list<array{label: string, value: string}>,
     *                                       created_at: string}>}
     */
    public function find(string $email): array
    {
        $email = Users::normaliseEmail($email);
        $account = $this->db->one(
            'SELECT name, email, created_at, confirmed_at, last_login_at FROM members WHERE email = ?',
            [$email],
        );
        $comments = $this->db->all(
            'SELECT c.id, COALESCE(e.title, \'\') AS post, c.name, c.body, c.status, c.created_at
             FROM comments c LEFT JOIN content e ON e.id = c.content_id WHERE c.email = ? ORDER BY c.id',
            [$email],
        );
        $submissions = [];
        $like = '%' . addcslashes($email, '%_\\') . '%';
        $rows = $this->db->all('SELECT id, form, page, data, created_at FROM form_submissions WHERE data LIKE ? ORDER BY id', [$like]);
        foreach ($rows as $row) {
            $data = json_decode((string) $row['data'], true);
            $data = is_array($data) ? array_values(array_filter($data, is_array(...))) : [];
            // Theirs only when a value is the address itself, not text that mentions it.
            $values = array_map(static fn (array $answer): string => Users::normaliseEmail((string) ($answer['value'] ?? '')), $data);
            if (in_array($email, $values, true)) {
                $submissions[] = [
                    'id' => (int) $row['id'], 'form' => (string) $row['form'], 'page' => (string) $row['page'],
                    'data' => array_map(static fn (array $answer): array => [
                        'label' => (string) ($answer['label'] ?? ''), 'value' => (string) ($answer['value'] ?? ''),
                    ], $data),
                    'created_at' => (string) $row['created_at'],
                ];
            }
        }

        return [
            'email' => $email,
            'account' => $account === null
                ? null
                : array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $account),
            'comments' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'post' => (string) $row['post'], 'name' => (string) $row['name'],
                'body' => (string) $row['body'], 'status' => (string) $row['status'], 'created_at' => (string) $row['created_at'],
            ], $comments),
            'submissions' => $submissions,
        ];
    }

    /**
     * Deletes everything kept about the person with this address.
     *
     * @return array{account: int, comments: int, submissions: int} how much was deleted
     */
    public function erase(string $email): array
    {
        $found = $this->find($email);
        $ids = array_column($found['submissions'], 'id');

        return $this->db->transaction(function () use ($found, $ids): array {
            $account = $this->db->run('DELETE FROM members WHERE email = ?', [$found['email']])->rowCount();
            $comments = $this->db->run('DELETE FROM comments WHERE email = ?', [$found['email']])->rowCount();
            foreach ($ids as $id) {
                $this->db->run('DELETE FROM form_submissions WHERE id = ?', [$id]);
            }

            return ['account' => $account, 'comments' => $comments, 'submissions' => count($ids)];
        });
    }
}
