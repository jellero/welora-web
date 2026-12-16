<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/newsletter.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');


function wantsJson(): bool
{
    return isset($_SERVER['HTTP_X_REQUESTED_WITH'])
        && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
}

function finish(bool $ok, string $message, int $status = 200): never
{
    http_response_code($status);

    if (wantsJson()) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['ok' => $ok, 'message' => $message],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    } else {
        header('Location: contatti?form=' . ($ok ? 'success' : 'error') . '#contact-form', true, 303);
    }

    exit;
}

function validMailbox(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        && !preg_match('/[\r\n]/', $email);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    finish(false, 'Metodo non consentito.', 405);
}

if (trim((string) ($_POST['website'] ?? '')) !== '') {
    finish(true, 'Richiesta ricevuta.');
}

$name = trim((string) ($_POST['name'] ?? ''));
$email = trim((string) ($_POST['email'] ?? ''));
$phone = trim((string) ($_POST['phone'] ?? ''));
$reason = trim((string) ($_POST['reason'] ?? ''));
$businessType = trim((string) ($_POST['business_type'] ?? ''));
$message = trim((string) ($_POST['message'] ?? ''));
$privacy = isset($_POST['privacy']);

$reasons = [
    'demo' => ['label' => 'Demo e valutazione prodotto', 'route' => 'commercial', 'offer' => true],
    // Vecchio valore del form home: oggi è una richiesta di demo.
    'launch_discount' => ['label' => 'Demo e valutazione prodotto', 'route' => 'commercial', 'offer' => true],
    'product_pricing' => ['label' => 'Prodotto e prezzi', 'route' => 'commercial', 'offer' => false],
    'integrations' => ['label' => 'Integrazioni e canali', 'route' => 'commercial', 'offer' => false],
    'website' => ['label' => 'Realizzazione sito web', 'route' => 'commercial', 'offer' => false],
    'digital_receptionist' => ['label' => 'Digital Receptionist', 'route' => 'commercial', 'offer' => false],
    'partnership' => ['label' => 'Partnership o collaborazione', 'route' => 'commercial', 'offer' => false],
    'support' => ['label' => 'Supporto', 'route' => 'support', 'offer' => false],
    'privacy' => ['label' => 'Privacy o amministrazione', 'route' => 'support', 'offer' => false],
    'security' => ['label' => 'Segnalazione di sicurezza', 'route' => 'support', 'offer' => false],
    'other' => ['label' => 'Altro', 'route' => 'commercial', 'offer' => false],
];

if ($name === '' || strlen($name) > 320) {
    finish(false, 'Inserisci nome e cognome validi.', 422);
}
if (!validMailbox($email) || strlen($email) > 254) {
    finish(false, 'Inserisci un indirizzo email valido.', 422);
}
if (!isset($reasons[$reason])) {
    finish(false, 'Seleziona il motivo della richiesta.', 422);
}
if ($message === '' || strlen($message) > 8000) {
    finish(false, 'Inserisci un messaggio valido.', 422);
}
if (!$privacy) {
    finish(false, 'È necessario leggere l’informativa privacy e autorizzare il ricontatto richiesto.', 422);
}
// Richiesta demo dalla home: servono anche telefono e tipo di struttura.
if (($_POST['source'] ?? '') === 'demo-home' && ($phone === '' || $businessType === '')) {
    finish(false, 'Inserisci telefono e tipo di struttura.', 422);
}
if (strlen($phone) > 160 || strlen($businessType) > 320) {
    finish(false, 'Uno o più campi superano la lunghezza consentita.', 422);
}

$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$rateFile = sys_get_temp_dir() . '/welora-general-contact-' . hash('sha256', $ip) . '.rate';
$now = time();
$last = is_file($rateFile) ? (int) @file_get_contents($rateFile) : 0;
if ($last > 0 && ($now - $last) < 30) {
    finish(false, 'Attendi qualche secondo prima di inviare una nuova richiesta.', 429);
}
@file_put_contents($rateFile, (string) $now, LOCK_EX);

// Chi riceve la richiesta, i testi e l'invio delle email li decide admin (Richieste dal sito, Email Welora).
$source = (string) ($_POST['source'] ?? 'contatti');
$payload = [
    'request_key' => bin2hex(random_bytes(16)),
    'source' => $source === 'demo-home' ? 'demo-home' : 'contatti',
    'reason' => $reason,
    'name' => $name,
    'email' => $email,
    'phone' => $phone,
    'business_type' => $businessType,
    'message' => $message,
    'privacy' => true,
    // Casella delle email della demo (solo modulo della home): admin registra il consenso con le sue parole.
    'followups' => isset($_POST['followups']),
] + weloraSourceFields($_POST);
// Un secondo tentativo con la stessa chiave: admin la registra una volta sola anche se il primo era arrivato.
$result = weloraAdminPost('/internal/admin/v1/site/requests', $payload);
if ($result['status'] === 0 || $result['status'] >= 500) {
    $result = weloraAdminPost('/internal/admin/v1/site/requests', $payload);
}
if ($result['status'] >= 200 && $result['status'] < 300) {
    finish(true, 'Richiesta inviata. Ti mandiamo una conferma via email a breve.');
}
if ($result['status'] === 422) {
    finish(false, 'Controlla i dati inseriti e riprova.', 422);
}
error_log('[Welora contact] admin ha risposto ' . $result['status'] . ' alla richiesta dal sito.');
finish(false, 'Il server non è riuscito a registrare la richiesta. Puoi scriverci direttamente a commerciale@welora.it.', 500);
