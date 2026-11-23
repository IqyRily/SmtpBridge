<?php

declare(strict_types=1);

if (!defined('MAIL_SERVICE_ENTRY')) {
    http_response_code(403);
    exit;
}

/**
 * Lightweight standalone SMTP client (tanpa dependency eksternal).
 * Mendukung SSL/TLS (port 465), STARTTLS (port 587), dan plain (port 25).
 */
class SmtpClient
{
    /** @var string */
    private $host;
    /** @var int */
    private $port;
    /** @var string */
    private $crypto;
    /** @var string */
    private $user;
    /** @var string */
    private $pass;
    /** @var int */
    private $timeout;

    /** @var resource|null */
    private $socket = null;

    public function __construct(array $config)
    {
        $this->host    = (string) ($config['host'] ?? 'localhost');
        $this->port    = (int) ($config['port'] ?? 465);
        $this->crypto  = strtolower((string) ($config['crypto'] ?? 'ssl'));
        $this->user    = (string) ($config['user'] ?? '');
        $this->pass    = (string) ($config['pass'] ?? '');
        $this->timeout = max(3, (int) ($config['timeout'] ?? 15));
    }

    /**
     * Kirim satu email via SMTP dan kembalikan Message-ID.
     *
     * @throws RuntimeException jika koneksi, autentikasi, atau pengiriman gagal.
     */
    public function send(array $mail): string
    {
        $fromEmail = (string) ($mail['from_email'] ?? '');
        $fromName  = (string) ($mail['from_name'] ?? '');
        $to        = (string) ($mail['to'] ?? '');
        $subject   = (string) ($mail['subject'] ?? '');
        $body      = (string) ($mail['body'] ?? '');
        $isHtml    = (bool) ($mail['is_html'] ?? false);

        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('from_email tidak valid.');
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Email tujuan (to) tidak valid.');
        }

        $this->connect();

        try {
            $heloHost = gethostname() ?: 'localhost';
            $this->command("EHLO {$heloHost}", 250);

            if ($this->crypto === 'tls') {
                $this->command('STARTTLS', 220);
                $tlsFlags = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                    $tlsFlags |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                }
                $cryptoOk = @stream_socket_enable_crypto($this->socket, true, $tlsFlags);
                if (!$cryptoOk) {
                    throw new RuntimeException('Gagal mengaktifkan enkripsi STARTTLS.');
                }
                $this->command("EHLO {$heloHost}", 250);
            }

            if ($this->user !== '') {
                $this->authenticate();
            }

            $messageId = sprintf('<%s.%s@%s>', bin2hex(random_bytes(8)), time(), $heloHost);

            $this->command("MAIL FROM:<{$fromEmail}>", 250);
            $this->command("RCPT TO:<{$to}>", [250, 251]);
            $this->command('DATA', 354);

            $rawMessage = $this->buildMessage($fromEmail, $fromName, $to, $subject, $body, $isHtml, $messageId);
            $this->write($rawMessage . "\r\n.\r\n");
            $this->expect(250);

            $this->command('QUIT', 221);

            return $messageId;
        } finally {
            $this->disconnect();
        }
    }

    private function connect(): void
    {
        $transport = $this->crypto === 'ssl' ? 'ssl://' : 'tcp://';
        $errno     = 0;
        $errstr    = '';

        $context = stream_context_create([
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);

        $socket = @stream_socket_client(
            "{$transport}{$this->host}:{$this->port}",
            $errno,
            $errstr,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!$socket) {
            throw new RuntimeException("Gagal koneksi ke {$this->host}:{$this->port} [{$errno}] {$errstr}");
        }

        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;
        $this->expect(220);
    }

    private function disconnect(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    private function authenticate(): void
    {
        $this->command('AUTH LOGIN', 334);
        $this->command(base64_encode($this->user), 334);
        $this->command(base64_encode($this->pass), 235);
    }

    /**
     * @param int|int[] $expectedCodes
     */
    private function command(string $cmd, $expectedCodes): string
    {
        $this->write($cmd . "\r\n");
        return $this->expect($expectedCodes);
    }

    private function write(string $data): void
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('Socket SMTP tidak aktif.');
        }
        $written = @fwrite($this->socket, $data);
        if ($written === false) {
            throw new RuntimeException('Gagal menulis data ke socket SMTP.');
        }
    }

    /**
     * @param int|int[] $expectedCodes
     */
    private function expect($expectedCodes): string
    {
        $codes    = (array) $expectedCodes;
        $response = '';

        while (($line = @fgets($this->socket, 515)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }

        if ($response === '') {
            throw new RuntimeException('Tidak ada respons dari server SMTP (timeout atau koneksi putus).');
        }

        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new RuntimeException('SMTP error: ' . trim($response));
        }

        return $response;
    }

    private function buildMessage(
        string $fromEmail,
        string $fromName,
        string $to,
        string $subject,
        string $body,
        bool $isHtml,
        string $messageId
    ): string {
        $encodedFrom = $fromName !== ''
            ? sprintf('=?UTF-8?B?%s?= <%s>', base64_encode($fromName), $fromEmail)
            : $fromEmail;
        $encodedSubject = sprintf('=?UTF-8?B?%s?=', base64_encode($subject));
        $contentType    = $isHtml ? 'text/html; charset=UTF-8' : 'text/plain; charset=UTF-8';

        // Normalisasi newline ke CRLF dan dot-stuffing sesuai RFC 5321
        $normalizedBody = str_replace(["\r\n", "\r"], "\n", $body);
        $normalizedBody = str_replace("\n", "\r\n", $normalizedBody);
        $normalizedBody = preg_replace('/^\./m', '..', $normalizedBody) ?? $normalizedBody;

        $headers = [
            'Date: ' . date(DATE_RFC2822),
            "From: {$encodedFrom}",
            "To: <{$to}>",
            "Subject: {$encodedSubject}",
            "Message-ID: {$messageId}",
            'MIME-Version: 1.0',
            "Content-Type: {$contentType}",
            'Content-Transfer-Encoding: base64',
        ];

        $encodedBody = rtrim(chunk_split(base64_encode($normalizedBody), 76, "\r\n"));

        return implode("\r\n", $headers) . "\r\n\r\n" . $encodedBody;
    }
}
