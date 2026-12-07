<?php

declare(strict_types=1);

namespace Dotify\Lumos;

/**
 * Structured log: one JSON object per line in storage/logs/lumos-YYYY-MM-DD.log,
 * each carrying the request id so one request's lines can be found together.
 * Never pass passwords, tokens or personal data in the context.
 */
final class Logger
{
    public function __construct(
        private readonly string $directory,
        private readonly string $requestId,
    ) {
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    /**
     * Lines of today's and earlier files, newest first, for the admin log view
     * and the error counts that monitoring reads.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 200, ?int $sinceTimestamp = null): array
    {
        $files = glob($this->directory . '/lumos-*.log') ?: [];
        rsort($files, SORT_STRING);
        $entries = [];
        foreach ($files as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach (array_reverse($lines) as $line) {
                $entry = json_decode($line, true);
                if (!is_array($entry)) {
                    continue;
                }
                $time = strtotime((string) ($entry['time'] ?? '')) ?: 0;
                if ($sinceTimestamp !== null && $time < $sinceTimestamp) {
                    return $entries;
                }
                /** @var array<string, mixed> $entry */
                $entries[] = $entry;
                if (count($entries) >= $limit) {
                    return $entries;
                }
            }
        }

        return $entries;
    }

    /** @param array<string, mixed> $context */
    private function write(string $level, string $message, array $context): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            error_log('Lumos: cannot create the log folder ' . $this->directory);
            error_log('Lumos ' . $level . ': ' . $message);
            return;
        }
        $line = json_encode([
            'time' => gmdate('c'),
            'level' => $level,
            'message' => $message,
            'request' => $this->requestId,
            'context' => $context,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        $file = $this->directory . '/lumos-' . gmdate('Y-m-d') . '.log';
        if (file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            error_log('Lumos ' . $level . ': ' . $message);
        }
    }
}
