<?php

declare(strict_types=1);

/**
 * /disiscrizione?t=…: disiscrizione con un clic dalle email della demo e dalla newsletter (regola in .htaccess).
 * - GET: la pagina con il pulsante (i programmi che aprono i link da soli non disiscrivono nessuno);
 * - POST: il pulsante, oppure il «Annulla iscrizione» del programma di posta (List-Unsubscribe-Post, RFC 8058,
 *   corpo «List-Unsubscribe=One-Click» e token nell'indirizzo).
 * Admin segna la data e non manda più le email in coda (lib/newsletter.php).
 */

require __DIR__ . '/lib/newsletter.php';

$token = weloraToken($_POST['t'] ?? $_GET['t'] ?? null);
$oneClick = ($_POST['List-Unsubscribe'] ?? '') === 'One-Click';
if ($token === '') {
    weloraPage('Link non valido', '<h1>Questo link non è valido.</h1><p>Controlla di aver aperto il link completo dell’email, oppure scrivici a <a href="mailto:commerciale@welora.it">commerciale@welora.it</a> e ti togliamo noi.</p>', 404);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    weloraPage('Disiscrizione', '<h1>Non vuoi più ricevere le nostre email?</h1><p>Premi il pulsante: da subito non ti scriviamo più.</p>'
        . '<form method="post" action="/disiscrizione"><input type="hidden" name="t" value="' . weloraE($token) . '"><button class="button" type="submit">Non voglio più ricevere email</button></form>');
}

$result = weloraAdminPost('/internal/admin/v1/site/unsubscribe', ['token' => $token]);
if ($result['status'] === 0 || $result['status'] >= 500) {
    $result = weloraAdminPost('/internal/admin/v1/site/unsubscribe', ['token' => $token]);
}
$done = $result['status'] === 200 && ($result['body']['data']['done'] ?? false) === true;
if ($oneClick) {
    http_response_code($done ? 200 : ($result['status'] === 200 ? 404 : 503));
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $done ? 'ok' : 'non riuscito';
    exit;
}
if ($done) {
    weloraPage('Disiscrizione fatta', '<h1>Fatto: non ti scriviamo più.</h1><p>Se cambi idea trovi la newsletter in <a href="/newsletter">welora.it/newsletter</a>.</p>');
}
if ($result['status'] === 200) {
    weloraPage('Link non valido', '<h1>Questo link non è valido.</h1><p>Scrivici a <a href="mailto:commerciale@welora.it">commerciale@welora.it</a> e ti togliamo noi.</p>', 404);
}
error_log('[Welora disiscrizione] admin ha risposto ' . $result['status'] . '.');
weloraPage('Disiscrizione non riuscita', '<h1>Non siamo riusciti a completare la disiscrizione.</h1><p>Riprova tra poco oppure scrivici a <a href="mailto:commerciale@welora.it">commerciale@welora.it</a>: ti togliamo noi.</p>', 503);
