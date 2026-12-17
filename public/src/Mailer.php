<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Exceptions\LumosException;

/**
 * Sends the site's mail, plain text in UTF-8, the way the admin chose (mail.transport): the host's mail(), an SMTP
 * server, or Microsoft 365 through Graph with an Entra app's client credentials. A message that cannot be sent
 * throws, with what the server answered.
 */
final class Mailer
{
    public const TRANSPORTS = ['mail', 'smtp', 'graph'];

    public const SECURITY = ['tls', 'ssl', 'none'];

    /** Seconds a connection or an answer may take. */
    private const TIMEOUT = 15;

    /**
     * Opens the connection to an SMTP server; tests answer for one.
     *
     * @var (\Closure(string $host, int $port, bool $ssl): resource)|null
     */
    public ?\Closure $connect = null;

    /**
     * Posts to Microsoft; tests answer for it.
     *
     * @var (\Closure(string $url, list<string> $headers, string $body): array{int, string})|null
     */
    public ?\Closure $post = null;

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * @throws LumosException when it was not sent, with what went wrong
     */
    public function send(string $to, string $subject, string $text, string $replyTo = ''): void
    {
        $from = $this->settings->string('mail.from');
        foreach (array_filter([$to, $from, $replyTo]) as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new LumosException('Not an email address: ' . $address);
            }
        }
        if ($from === '') {
            throw new LumosException('No sender address is set.');
        }
        $subject = self::line($subject);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        match ($this->settings->string('mail.transport', 'mail')) {
            'smtp' => $this->smtp($from, $to, $this->mime($from, $to, $subject, $text, $replyTo)),
            'graph' => $this->graph($from, $to, $subject, $text, $replyTo),
            default => $this->mail($from, $to, $subject, $text, $replyTo),
        };
    }

    /** The headers and body of a message, lines ending in CRLF. */
    private function mime(string $from, string $to, string $subject, string $text, string $replyTo): string
    {
        $name = self::line($this->settings->string('mail.from_name', $this->settings->string('site.name')));
        $headers = [
            'Date: ' . date('r'),
            'From: ' . ($name === '' ? '' : self::encode($name, true) . ' ') . '<' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . self::encode($subject),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr((string) strrchr($from, '@'), 1) . '>',
            ...($replyTo === '' ? [] : ['Reply-To: <' . $replyTo . '>']),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];

        return implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($text), 76, "\r\n")) . "\r\n";
    }

    private function mail(string $from, string $to, string $subject, string $text, string $replyTo): void
    {
        [$head, $body] = explode("\r\n\r\n", $this->mime($from, $to, $subject, $text, $replyTo), 2);
        // mail() writes To and Subject itself.
        $head = implode("\r\n", array_filter(
            explode("\r\n", $head),
            static fn (string $line): bool => !str_starts_with($line, 'To: ') && !str_starts_with($line, 'Subject: '),
        ));
        if (!mail($to, self::encode($subject), $body, $head)) {
            throw new LumosException('The host\'s mail() did not take the message.');
        }
    }

    private function smtp(string $from, string $to, string $message): void
    {
        $host = $this->settings->string('mail.smtp_host');
        $port = $this->settings->int('mail.smtp_port', 587);
        $security = $this->settings->string('mail.smtp_security', 'tls');
        $user = $this->settings->string('mail.smtp_user');
        if ($host === '') {
            throw new LumosException('No SMTP server is set.');
        }
        $connect = $this->connect ?? static function (string $host, int $port, bool $ssl) {
            $socket = @stream_socket_client(($ssl ? 'ssl://' : 'tcp://') . $host . ':' . $port, $code, $error, self::TIMEOUT);
            if ($socket === false) {
                throw new LumosException('The SMTP server could not be reached: ' . $error);
            }

            return $socket;
        };
        $socket = $connect($host, $port, $security === 'ssl');
        stream_set_timeout($socket, self::TIMEOUT);
        try {
            $this->expect($socket, null, 220);
            $me = gethostname() ?: 'localhost';
            $this->expect($socket, 'EHLO ' . $me, 250);
            if ($security === 'tls') {
                $this->expect($socket, 'STARTTLS', 220);
                $tls = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                if (stream_socket_enable_crypto($socket, true, $tls) !== true) {
                    throw new LumosException('The SMTP server\'s TLS could not be started.');
                }
                $this->expect($socket, 'EHLO ' . $me, 250);
            }
            if ($user !== '') {
                $this->expect($socket, 'AUTH LOGIN', 334);
                $this->expect($socket, base64_encode($user), 334);
                $this->expect($socket, base64_encode((string) $this->settings->secret('mail.smtp_password')), 235, 'AUTH ***');
            }
            $this->expect($socket, 'MAIL FROM:<' . $from . '>', 250);
            $this->expect($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
            $this->expect($socket, 'DATA', 354);
            // A line that starts with a dot gets one more (RFC 5321 4.5.2).
            $this->expect($socket, preg_replace('/^\./m', '..', $message) . '.', 250, 'the message');
            @fwrite($socket, "QUIT\r\n");
        } finally {
            fclose($socket);
        }
    }

    /**
     * Sends a command, or none for the greeting, and reads the answer, which must have one of the codes.
     *
     * @param resource      $socket
     * @param int|list<int> $codes
     */
    private function expect($socket, ?string $command, int|array $codes, ?string $shown = null): void
    {
        if ($command !== null && @fwrite($socket, $command . "\r\n") === false) {
            throw new LumosException('The SMTP server closed the connection.');
        }
        $what = $shown ?? ($command === null ? 'the connection' : (string) strtok($command, "\r\n"));
        $answer = '';
        do {
            $line = fgets($socket, 1024);
            if ($line === false) {
                throw new LumosException('The SMTP server stopped answering ' . $what . '.');
            }
            $answer .= $line;
        } while (($line[3] ?? ' ') === '-');
        if (!in_array((int) substr($line, 0, 3), (array) $codes, true)) {
            throw new LumosException('The SMTP server answered ' . $what . ' with: ' . trim($line));
        }
    }

    private function graph(string $from, string $to, string $subject, string $text, string $replyTo): void
    {
        $tenant = $this->settings->string('mail.graph_tenant');
        $client = $this->settings->string('mail.graph_client');
        $secret = (string) $this->settings->secret('mail.graph_secret');
        if ($tenant === '' || $client === '' || $secret === '') {
            throw new LumosException('The Entra app is not set.');
        }
        [$status, $body] = $this->postTo(
            'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/token',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query([
                'client_id' => $client, 'client_secret' => $secret, 'grant_type' => 'client_credentials',
                'scope' => 'https://graph.microsoft.com/.default',
            ]),
        );
        $token = json_decode($body, true);
        if ($status !== 200 || !is_array($token) || !is_string($token['access_token'] ?? null)) {
            throw new LumosException('Microsoft refused the Entra app: ' . self::graphError($token, $status));
        }
        $message = [
            'subject' => $subject,
            'body' => ['contentType' => 'Text', 'content' => $text],
            'toRecipients' => [['emailAddress' => ['address' => $to]]],
        ];
        if ($replyTo !== '') {
            $message['replyTo'] = [['emailAddress' => ['address' => $replyTo]]];
        }
        [$status, $body] = $this->postTo(
            'https://graph.microsoft.com/v1.0/users/' . rawurlencode($from) . '/sendMail',
            ['Content-Type: application/json', 'Authorization: Bearer ' . $token['access_token']],
            json_encode(['message' => $message, 'saveToSentItems' => false], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
        if ($status !== 202) {
            throw new LumosException('Microsoft did not send it: ' . self::graphError(json_decode($body, true), $status));
        }
    }

    /**
     * @param list<string> $headers
     * @return array{int, string}
     */
    private function postTo(string $url, array $headers, string $body): array
    {
        if ($this->post !== null) {
            return ($this->post)($url, $headers, $body);
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [...$headers, 'User-Agent: Lumos'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT * 2,
        ]);
        $answer = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if (!is_string($answer)) {
            throw new LumosException('Microsoft could not be reached: ' . $error);
        }

        return [$status, $answer];
    }

    private static function graphError(mixed $answer, int $status): string
    {
        $text = is_array($answer) ? ($answer['error_description'] ?? $answer['error']['message'] ?? null) : null;

        return is_string($text) ? strtok($text, "\r\n") ?: (string) $status : 'HTTP ' . $status;
    }

    /** One line of a header: no line breaks, so nothing can add a header of its own. */
    private static function line(string $text): string
    {
        return trim((string) preg_replace('/[\r\n\t]+/', ' ', $text));
    }

    /** A header's text, encoded when it is not plain ASCII (RFC 2047); a name in quotes, as it may hold a comma. */
    private static function encode(string $text, bool $name = false): string
    {
        if (preg_match('/^[\x20-\x7e]*$/', $text) !== 1) {
            return '=?UTF-8?B?' . base64_encode($text) . '?=';
        }

        return $name ? '"' . addcslashes($text, '"\\') . '"' : $text;
    }
}
