<?php

declare(strict_types=1);

if (!defined('MAIL_SERVICE_ENTRY')) {
    http_response_code(403);
    exit;
}

/**
 * Salin file ini menjadi config.php di folder yang sama (public/config.php).
 * Jangan pernah commit config.php ke repository Git.
 */
return [
    // Kunci rahasia untuk header X-API-Key atau Authorization: Bearer <key>
    'api_key'         => 'CHANGE_ME_GENERATE_RANDOM_SECRET_KEY',

    // Pengaturan SMTP (contoh: Gmail App Password, Mailgun, Brevo, Postfix lokal)
    'smtp_host'       => 'smtp.gmail.com',
    'smtp_port'       => 465,
    'smtp_crypto'     => 'ssl', // 'ssl' (port 465), 'tls' (STARTTLS port 587), atau 'none' (port 25)
    'smtp_user'       => 'your-email@gmail.com',
    'smtp_pass'       => 'CHANGE_ME_SMTP_OR_APP_PASSWORD',
    'smtp_timeout'    => 15,

    // Identitas pengirim default (bisa di-override per request lewat payload JSON)
    'from_email'      => 'your-email@gmail.com',
    'from_name'       => 'SmtpBridge',

    // Secret default untuk HMAC-SHA256 signature ke callback_url (header X-Mail-Signature)
    'callback_secret' => '',

    // Filter IP pengirim untuk request POST.
    // Kosongkan [] untuk nonaktifkan, atau isi IP server pemanggil (mendukung CIDR IPv4, mis. ['127.0.0.1', '::1', '103.x.x.x']).
    'allowed_ips'     => [],

    // Set true hanya jika server SmtpBridge berada di belakang proxy Cloudflare (awan oranye)
    'trust_cf_header' => false,
];
