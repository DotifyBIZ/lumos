<?php

declare(strict_types=1);

namespace Dotify\Lumos\Http;

/** An HTTP response, built by a controller and sent once by the application. */
final class Response
{
    /** @var array<string, list<string>> CSP sources for this response only, such as the hash of its inline style */
    public array $csp = [];

    /**
     * @param array<string, string> $headers
     * @param string|null           $file    a file to stream instead of the body
     */
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = [],
        public ?string $file = null,
    ) {
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function text(string $text, int $status = 200, string $type = 'text/plain'): self
    {
        return new self($text, $status, ['Content-Type' => $type . '; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return new self($body, $status, ['Content-Type' => 'application/json; charset=utf-8']);
    }

    /**
     * The shared error envelope every Lumos API returns.
     *
     * @param array<string, mixed> $details
     */
    public static function jsonError(int $status, string $code, string $message, array $details = []): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return self::json(['error' => $error], $status);
    }

    public static function redirect(string $url, int $status = 302): self
    {
        return new self('', $status, ['Location' => $url]);
    }

    public static function file(string $path, string $mimeType, ?string $downloadName = null): self
    {
        $headers = [
            'Content-Type' => $mimeType,
            'Content-Length' => (string) filesize($path),
        ];
        if ($downloadName !== null) {
            $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) ?? 'download';
            $headers['Content-Disposition'] = 'attachment; filename="' . $safe . '"';
        }

        return new self('', 200, $headers, $path);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                // Header values are built by Lumos; a line break would split the header.
                header($name . ': ' . str_replace(["\r", "\n"], '', $value), true);
            }
        }

        if ($this->file !== null) {
            readfile($this->file);
            return;
        }
        echo $this->body;
    }
}
