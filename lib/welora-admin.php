<?php

declare(strict_types=1);

/**
 * Il sito scrive le richieste dei moduli in admin.welora.it (docs/ADMIN_AUTOMATION.md di jellero/welora, tappa 2).
 * Chiamata firmata sulla rete interna del server (welora_edge): admin tiene i dati e fa partire le email
 * dalle caselle di Email Welora, dove sta la password SMTP. Il sito non ha password di posta.
 *
 * Firma: HMAC-SHA256 di metodo, percorso, ora, nonce, tenant 0 e SHA-256 del corpo, una riga ciascuno,
 * con la chiave SITE_SHARED_SECRET (la stessa scritta nell'ambiente di Welora).
 *
 * @param array<string, mixed> $payload
 * @return array{status:int, body:array<string, mixed>} status 0: admin non raggiungibile o sito non collegato
 */
function weloraAdminPost(string $path, array $payload): array
{
    $secret = (string) getenv('SITE_SHARED_SECRET');
    if (strlen($secret) < 32 || !str_starts_with($path, '/internal/admin/v1/')) {
        error_log('[Welora sito] collegamento ad admin non configurato (SITE_SHARED_SECRET).');

        return ['status' => 0, 'body' => []];
    }
    $base = rtrim((string) (getenv('ADMIN_INTERNAL_URL') ?: 'http://nginx:80'), '/');
    $host = (string) (getenv('ADMIN_HOST') ?: 'admin.welora.it');
    $service = (string) (getenv('SITE_SERVICE_NAME') ?: 'welora-web');
    $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $timestamp = (string) time();
    $nonce = 'site-' . bin2hex(random_bytes(16));
    $canonical = implode("\n", ['POST', $path, $timestamp, $nonce, '0', hash('sha256', $body)]);

    $curl = curl_init($base . $path);
    if ($curl === false) {
        return ['status' => 0, 'body' => []];
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => [
            'Host: ' . $host,
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Welora-Service: ' . $service,
            'X-Welora-Timestamp: ' . $timestamp,
            'X-Welora-Nonce: ' . $nonce,
            'X-Welora-Tenant-ID: 0',
            'X-Welora-Signature: ' . hash_hmac('sha256', $canonical, $secret),
            'Idempotency-Key: ' . $nonce,
        ],
    ]);
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if (!is_string($raw)) {
        error_log('[Welora sito] admin non raggiungibile: ' . $error);

        return ['status' => 0, 'body' => []];
    }
    $decoded = json_decode($raw, true);

    return ['status' => $status, 'body' => is_array($decoded) ? $decoded : []];
}

/**
 * Lettura firmata da admin (stessa firma di weloraAdminPost, corpo vuoto): il feed dei post di /risorse
 * (docs/MARKETING_WELORA.md di jellero/welora, «Pagina pubblica»). Con $saveTo il corpo va direttamente in quel
 * file (copertina e video), al massimo $maxBytes.
 *
 * @return array{status:int, body:string, type:string} status 0: admin non raggiungibile o sito non collegato
 */
function weloraAdminGet(string $path, ?string $saveTo = null, int $maxBytes = 20971520): array
{
    $secret = (string) getenv('SITE_SHARED_SECRET');
    if (strlen($secret) < 32 || !str_starts_with($path, '/internal/admin/v1/')) {
        error_log('[Welora sito] collegamento ad admin non configurato (SITE_SHARED_SECRET).');

        return ['status' => 0, 'body' => '', 'type' => ''];
    }
    $base = rtrim((string) (getenv('ADMIN_INTERNAL_URL') ?: 'http://nginx:80'), '/');
    $host = (string) (getenv('ADMIN_HOST') ?: 'admin.welora.it');
    $service = (string) (getenv('SITE_SERVICE_NAME') ?: 'welora-web');
    $timestamp = (string) time();
    $nonce = 'site-' . bin2hex(random_bytes(16));
    $canonical = implode("\n", ['GET', $path, $timestamp, $nonce, '0', hash('sha256', '')]);

    $curl = curl_init($base . $path);
    if ($curl === false) {
        return ['status' => 0, 'body' => '', 'type' => ''];
    }
    $file = null;
    $options = [
        CURLOPT_HTTPGET => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => $saveTo === null ? 8 : 60,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => [
            'Host: ' . $host,
            'Accept: ' . ($saveTo === null ? 'application/json' : '*/*'),
            'X-Welora-Service: ' . $service,
            'X-Welora-Timestamp: ' . $timestamp,
            'X-Welora-Nonce: ' . $nonce,
            'X-Welora-Tenant-ID: 0',
            'X-Welora-Signature: ' . hash_hmac('sha256', $canonical, $secret),
        ],
    ];
    if ($saveTo !== null) {
        $file = fopen($saveTo, 'wb');
        if ($file === false) {
            curl_close($curl);

            return ['status' => 0, 'body' => '', 'type' => ''];
        }
        $options[CURLOPT_FILE] = $file;
        $options[CURLOPT_NOPROGRESS] = false;
        $options[CURLOPT_PROGRESSFUNCTION] = static fn ($c, int $total, int $done): int => ($total > $maxBytes || $done > $maxBytes) ? 1 : 0;
    } else {
        $options[CURLOPT_RETURNTRANSFER] = true;
    }
    curl_setopt_array($curl, $options);
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($file !== null) {
        fclose($file);
    }
    if ($raw === false) {
        error_log('[Welora sito] admin non raggiungibile: ' . $error);

        return ['status' => 0, 'body' => '', 'type' => ''];
    }

    return ['status' => $status, 'body' => is_string($raw) ? $raw : '', 'type' => $type];
}
