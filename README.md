# SmtpBridge

Microservice **HTTP-to-SMTP Mail Relay** ringan berbasis pure PHP (`>= 7.2`) tanpa dependency eksternal (tanpa Composer, tanpa framework, tanpa database).

Cocok dipakai ketika aplikasi utama berada di shared hosting / server yang **memblokir port SMTP keluar (`25`, `465`, `587`)** atau **`curl_exec()`**, sehingga pengiriman email dialihkan lewat HTTP/HTTPS (`443`) ke server lain yang port SMTP-nya terbuka.

---

## Fitur

- **Pure PHP 7.2+** — cukup upload folder `public/`, langsung jalan di Apache, LiteSpeed, maupun Nginx.
- **Zero Dependencies** — SMTP client (`SmtpClient.php`) memakai `stream_socket_client` bawaan PHP (mendukung `ssl` port `465`, `STARTTLS` port `587`, plain port `25`, serta `AUTH LOGIN`).
- **Sync & Async + Callback** — bisa menunggu hasil kirim langsung (`200 OK`), atau langsung balas `202 Accepted` dan mengirim webhook `POST` ke `callback_url` setelah selesai.
- **Keamanan Berlapis**:
  - Autentikasi `X-API-Key` atau `Authorization: Bearer <token>` (`hash_equals`).
  - Opsional `allowed_ips` (exact IPv4/IPv6 maupun CIDR IPv4) + dukungan `HTTP_CF_CONNECTING_IP` untuk proxy Cloudflare.
  - Verifikasi callback menggunakan HMAC-SHA256 (`X-Mail-Signature: sha256=...`).
  - `config.php` dan `SmtpClient.php` otomatis mengembalikan `HTTP 403` jika diakses langsung via browser.

---

## Struktur Direktori

```text
SmtpBridge/
├── public/
│   ├── .htaccess            # Proteksi file internal (Apache/LiteSpeed)
│   ├── config.example.php   # Template konfigurasi
│   ├── config.php           # Konfigurasi aktif (di-ignore Git)
│   ├── index.php            # Entrypoint HTTP API (GET health & POST send)
│   └── SmtpClient.php       # SMTP client standalone
├── .gitignore
├── composer.json
├── LICENSE
└── README.md
```

---

## Cara Pasang

1. **Clone atau upload** isi folder `public/` ke document root domain/subdomain (misal `mail.domainkamu.com` -> `public_html/` atau subfolder `public_html/mail-service/`).
2. **Buat file konfigurasi** dengan menyalin `public/config.example.php` menjadi `public/config.php`:
   ```bash
   cp public/config.example.php public/config.php
   ```
3. **Edit `public/config.php`**:
   - Isi `api_key` dengan string acak yang panjang.
   - Isi `smtp_host`, `smtp_port`, `smtp_crypto` (`ssl` untuk `465`, `tls` untuk `587`), `smtp_user`, dan `smtp_pass` (jika pakai Gmail, gunakan **App Password** 16 digit).
   - *(Disarankan)* Isi `allowed_ips` dengan IP server aplikasi pemanggil, misal `['103.x.x.x']`. Jika `SmtpBridge` memakai proxy Cloudflare (awan oranye), set `'trust_cf_header' => true`.
4. **Cek health check** lewat browser atau `curl`:
   ```bash
   curl https://mail.domainkamu.com/
   ```
   Respons sukses:
   ```json
   {
     "ok": true,
     "service": "smtp-bridge",
     "configured": true,
     "smtp_host": "smtp.gmail.com",
     "smtp_port": 465,
     "time": "2026-11-23T03:00:00+00:00"
   }
   ```

---

## Cara Pakai (API)

### Endpoint `POST /`

**Header wajib:**
- `Content-Type: application/json`
- `X-API-Key: <api_key_kamu>` *(atau `Authorization: Bearer <api_key_kamu>`)*

**Payload JSON:**

| Field | Wajib | Default | Keterangan |
| :--- | :---: | :--- | :--- |
| `to` | Ya | - | Alamat email tujuan |
| `subject` | Ya | - | Subjek email |
| `body` | Ya | - | Isi email (plain text atau HTML) |
| `is_html` | Tidak | `false` | `true` untuk `text/html`, `false` untuk `text/plain` |
| `from_email` | Tidak | `config['from_email']` | Alamat pengirim |
| `from_name` | Tidak | `config['from_name']` | Nama pengirim |
| `async` | Tidak | `false` | Jika `true` dan `callback_url` diisi, langsung balas `202 Accepted` lalu kirim di background |
| `callback_url` | Tidak | - | URL webhook tujuan untuk laporan status (`sent` / `failed`) |
| `callback_secret` | Tidak | `config['callback_secret']` | Secret untuk signature `X-Mail-Signature` |
| `meta` | Tidak | `[]` | Object bebas yang akan dikembalikan ulang di response/callback |

---

### Contoh Penggunaan

#### 1. cURL
```bash
curl -X POST https://mail.domainkamu.com/ \
  -H "Content-Type: application/json" \
  -H "X-API-Key: <api_key_kamu>" \
  -d '{
    "to": "user@example.com",
    "subject": "Tes Email SmtpBridge",
    "body": "Halo! Ini email dari microservice SmtpBridge.",
    "is_html": false
  }'
```

#### 2. PHP (tanpa `curl_exec()`, aman untuk shared hosting)
```php
$payload = json_encode([
    'to'         => 'user@example.com',
    'subject'    => 'Reset Kata Sandi',
    'body'       => "Klik link berikut untuk reset kata sandi...",
    'is_html'    => false,
    'from_name'  => 'Aplikasi Saya',
]);

$context = stream_context_create([
    'http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\nX-API-Key: <api_key_kamu>",
        'content'       => $payload,
        'timeout'       => 15,
        'ignore_errors' => true,
    ],
]);

$response = file_get_contents('https://mail.domainkamu.com/', false, $context);
$result   = json_decode((string) $response, true);
```

#### 3. Node.js (`fetch`)
```js
const res = await fetch('https://mail.domainkamu.com/', {
  method: 'POST',
  headers: {
    'Content-Type': 'application/json',
    'X-API-Key': '<api_key_kamu>',
  },
  body: JSON.stringify({
    to: 'user@example.com',
    subject: 'Notifikasi Login',
    body: '<b>Ada login baru pada akun Anda.</b>',
    is_html: true,
  }),
});

const data = await res.json();
```

---

## Verifikasi Webhook Callback (Opsional)

Jika `callback_url` diisi, `SmtpBridge` akan mengirim `POST` JSON dengan header `X-Mail-Signature: sha256=<hmac>` jika `callback_secret` diset:

```php
$rawBody   = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_MAIL_SIGNATURE'] ?? '';
$expected  = 'sha256=' . hash_hmac('sha256', $rawBody, '<callback_secret_kamu>');

if (!hash_equals($expected, $signature)) {
    http_response_code(401);
    exit('Invalid signature');
}

$event = json_decode($rawBody, true);
// $event['status'] -> 'sent' atau 'failed'
// $event['job_id'], $event['to'], $event['message_id'], $event['error'], $event['meta']
```

---

## Author

- **IqyRily**

---

## Lisensi

[MIT](LICENSE)
