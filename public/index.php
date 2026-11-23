<?php

declare(strict_types=1);

/**
 * Microservice Email Standalone (/mail-service/)
 *
 * Endpoint:
 *   GET  /mail-service/          -> Health check
 *   POST /mail-service/          -> Kirim email (sync atau async + callback_url)
 */

define('MAIL_SERVICE_ENTRY', true);

require_once __DIR__ . '/SmtpClient.php';

header('Content-Type: application/json; charset=utf-8');

/**
 * Muat konfigurasi dari config.php (aman dari akses langsung di Nginx maupun Apache).
 */
function loadMailServiceConfig(): array
{
    $configFile = __DIR__ . '/config.php';
    if (is_file($configFile)) {
        $loaded = require $configFile;
        if (is_array($loaded)) {
            return $loaded;
        }
    }

    return [];
}

function respondJson(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Cek apakah IP pengirim cocok dengan daftar exact IP atau CIDR IPv4 di allowed_ips.
 */
function isIpAllowed(string $clientIp, array $allowedIps): bool
{
    if ($clientIp === '') {
        return false;
    }

    foreach ($allowedIps as $rule) {
        $rule = trim((string) $rule);
        if ($rule === '') {
            continue;
        }
        if ($clientIp === $rule) {
            return true;
        }
        if (strpos($rule, '/') !== false) {
            $parts = explode('/', $rule, 2);
            $net   = ip2long($parts[0]);
            $ip    = ip2long($clientIp);
            $bits  = (int) $parts[1];
            if ($net !== false && $ip !== false && $bits >= 0 && $bits <= 32) {
                $mask = $bits === 0 ? 0 : (~0 << (32 - $bits));
                if (($ip & $mask) === ($net & $mask)) {
                    return true;
                }
            }
        }
    }

    return false;
}

/**
 * Kirim HTTP POST JSON callback tanpa bergantung pada curl_exec().
 */
function sendCallback(string $url, array $payload, string $secret = ''): array
{
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return ['sent' => false, 'error' => 'callback_url tidak valid'];
    }

    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $headers = [
        'Content-Type: application/json',
        'User-Agent: SmtpBridge/1.0',
    ];

    if ($secret !== '') {
        $headers[] = 'X-Mail-Signature: sha256=' . hash_hmac('sha256', (string) $json, $secret);
    }

    $context = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => implode("\r\n", $headers),
            'content'       => $json,
            'timeout'       => 8,
            'ignore_errors' => true,
        ],
    ]);

    $result = @file_get_contents($url, false, $context);
    $status = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int) $m[1];
    }

    return [
        'sent'   => $result !== false && $status >= 200 && $status < 300,
        'status' => $status,
    ];
}

/**
 * Akhiri response HTTP lebih awal jika mode async dipakai, lalu lanjut proses di background.
 */
function finishResponseEarly(int $status, array $payload): void
{
    $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    ignore_user_abort(true);
    http_response_code($status);
    header('Content-Length: ' . strlen($json));
    header('Connection: close');
    echo $json;

    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } elseif (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        @ob_end_flush();
        flush();
    }
}

$config = loadMailServiceConfig();
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// 1. Health Check
if ($method === 'GET') {
    respondJson(200, [
        'ok'         => true,
        'service'    => 'smtp-bridge',
        'configured' => !empty($config['smtp_host']) && !empty($config['api_key']),
        'smtp_host'  => $config['smtp_host'] ?? null,
        'smtp_port'  => isset($config['smtp_port']) ? (int) $config['smtp_port'] : null,
        'time'       => gmdate('c'),
    ]);
}

if ($method !== 'POST') {
    respondJson(405, ['ok' => false, 'error' => 'Method tidak diizinkan. Gunakan GET atau POST.']);
}

// 2. Validasi IP Allowlist (opsional, jika allowed_ips diisi di config.php)
$allowedIps = is_array($config['allowed_ips'] ?? null) ? $config['allowed_ips'] : [];
if (!empty($allowedIps)) {
    $trustCf  = !empty($config['trust_cf_header']);
    $clientIp = ($trustCf && !empty($_SERVER['HTTP_CF_CONNECTING_IP']))
        ? trim((string) $_SERVER['HTTP_CF_CONNECTING_IP'])
        : trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

    if (!isIpAllowed($clientIp, $allowedIps)) {
        respondJson(403, ['ok' => false, 'error' => 'Forbidden: IP tidak diizinkan (' . $clientIp . ').']);
    }
}

// 3. Validasi API Key
$expectedKey = (string) ($config['api_key'] ?? '');
if ($expectedKey === '') {
    respondJson(500, ['ok' => false, 'error' => 'api_key belum diset di config.php']);
}

$providedKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
if ($providedKey === '' && !empty($_SERVER['HTTP_AUTHORIZATION'])) {
    if (preg_match('/Bearer\s+(.+)$/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
        $providedKey = trim($m[1]);
    }
}

if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
    respondJson(401, ['ok' => false, 'error' => 'Unauthorized: API key tidak valid.']);
}

// 3. Parse JSON Payload
$rawBody = file_get_contents('php://input');
$input   = json_decode((string) $rawBody, true);
if (!is_array($input)) {
    respondJson(400, ['ok' => false, 'error' => 'Body harus berupa JSON yang valid.']);
}

$to             = trim((string) ($input['to'] ?? ''));
$subject        = trim((string) ($input['subject'] ?? ''));
$body           = (string) ($input['body'] ?? '');
$isHtml         = (bool) ($input['is_html'] ?? false);
$fromEmail      = trim((string) ($input['from_email'] ?? ($config['from_email'] ?? ($config['smtp_user'] ?? ''))));
$fromName       = trim((string) ($input['from_name'] ?? ($config['from_name'] ?? 'SmtpBridge')));
$callbackUrl    = trim((string) ($input['callback_url'] ?? ''));
$callbackSecret = (string) ($input['callback_secret'] ?? ($config['callback_secret'] ?? ''));
$async          = (bool) ($input['async'] ?? false);
$meta           = is_array($input['meta'] ?? null) ? $input['meta'] : [];

if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    respondJson(422, ['ok' => false, 'error' => 'Field "to" harus berisi alamat email yang valid.']);
}
if ($subject === '' || $body === '') {
    respondJson(422, ['ok' => false, 'error' => 'Field "subject" dan "body" wajib diisi.']);
}

$jobId = bin2hex(random_bytes(8));

if ($async && $callbackUrl !== '') {
    finishResponseEarly(202, [
        'ok'     => true,
        'status' => 'queued',
        'job_id' => $jobId,
    ]);
}

// 4. Kirim Email via SmtpClient
$start  = microtime(true);
$client = new SmtpClient([
    'host'    => $config['smtp_host'] ?? 'smtp.gmail.com',
    'port'    => (int) ($config['smtp_port'] ?? 465),
    'crypto'  => $config['smtp_crypto'] ?? 'ssl',
    'user'    => $config['smtp_user'] ?? '',
    'pass'    => $config['smtp_pass'] ?? '',
    'timeout' => (int) ($config['smtp_timeout'] ?? 15),
]);

try {
    $messageId = $client->send([
        'from_email' => $fromEmail,
        'from_name'  => $fromName,
        'to'         => $to,
        'subject'    => $subject,
        'body'       => $body,
        'is_html'    => $isHtml,
    ]);

    $result = [
        'ok'         => true,
        'status'     => 'sent',
        'job_id'     => $jobId,
        'message_id' => $messageId,
        'to'         => $to,
        'elapsed_ms' => round((microtime(true) - $start) * 1000),
        'meta'       => $meta,
    ];

    if ($callbackUrl !== '') {
        $result['callback'] = sendCallback($callbackUrl, $result, $callbackSecret);
    }

    if (!$async || $callbackUrl === '') {
        respondJson(200, $result);
    }
} catch (Throwable $e) {
    $errorResult = [
        'ok'         => false,
        'status'     => 'failed',
        'job_id'     => $jobId,
        'to'         => $to,
        'error'      => $e->getMessage(),
        'elapsed_ms' => round((microtime(true) - $start) * 1000),
        'meta'       => $meta,
    ];

    if ($callbackUrl !== '') {
        $errorResult['callback'] = sendCallback($callbackUrl, $errorResult, $callbackSecret);
    }

    if (!$async || $callbackUrl === '') {
        respondJson(502, $errorResult);
    }
}
