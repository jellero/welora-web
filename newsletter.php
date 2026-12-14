<?php

declare(strict_types=1);

/**
 * /newsletter: iscrizione (modulo) e /newsletter/conferma?t=…: conferma con un pulsante (regole in .htaccess).
 * Il pulsante, e non il solo link, evita che i programmi che aprono i link delle email confermino al posto della
 * persona. Iscritti, consenso ed email stanno in admin (lib/newsletter.php).
 */

require __DIR__ . '/lib/newsletter.php';

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$view = (string) ($_GET['view'] ?? '');
$sorry = '<p>Puoi riprovare tra poco oppure scriverci a <a href="mailto:commerciale@welora.it">commerciale@welora.it</a>.</p>';

if ($view === 'conferma') {
    $token = weloraToken($_POST['t'] ?? $_GET['t'] ?? null);
    if ($token === '') {
        weloraPage('Link non valido', '<h1>Questo link non è valido.</h1><p>Controlla di aver aperto il link completo dell’email, oppure <a href="/newsletter">iscriviti di nuovo</a>.</p>', 404);
    }
    if ($method !== 'POST') {
        weloraPage('Conferma l’iscrizione', '<h1>Confermi l’iscrizione alla newsletter?</h1><p>Una email al mese con le novità di Welora e le guide pubblicate. Ti disiscrivi quando vuoi con un clic.</p>'
            . '<form method="post" action="/newsletter/conferma"><input type="hidden" name="t" value="' . weloraE($token) . '"><button class="button" type="submit">Confermo l’iscrizione</button></form>');
    }
    $result = weloraAdminPost('/internal/admin/v1/site/newsletter/confirm', ['token' => $token]);
    if ($result['status'] === 200 && ($result['body']['data']['done'] ?? false) === true) {
        weloraPage('Iscrizione confermata', '<h1>Fatto, sei iscritto.</h1><p>La prossima newsletter di Welora arriva nella tua casella. Intanto trovi le guide in <a href="/risorse">Guide e risorse</a>.</p>');
    }
    if ($result['status'] === 200) {
        weloraPage('Link scaduto', '<h1>Questo link è scaduto.</h1><p>Il link di conferma vale 7 giorni. <a href="/newsletter">Iscriviti di nuovo</a>: ti mandiamo un link nuovo.</p>', 410);
    }
    weloraPage('Conferma non riuscita', '<h1>Non siamo riusciti a confermare l’iscrizione.</h1>' . $sorry, 503);
}

if ($method === 'POST') {
    if (trim((string) ($_POST['website'] ?? '')) !== '') {
        header('Location: /newsletter?esito=ok', true, 303);
        exit;
    }
    $email = trim((string) ($_POST['email'] ?? ''));
    $name = trim((string) ($_POST['name'] ?? ''));
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254 || mb_strlen($name) > 160 || !isset($_POST['consent'])) {
        weloraPage('Iscrizione alla newsletter', '<h1>Controlla i dati.</h1><p>Servono un indirizzo email valido e la spunta sul consenso.</p>' . weloraNewsletterForm(), 422);
    }
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $rateFile = sys_get_temp_dir() . '/welora-newsletter-' . hash('sha256', $ip) . '.rate';
    $last = is_file($rateFile) ? (int) @file_get_contents($rateFile) : 0;
    if ($last > 0 && time() - $last < 30) {
        weloraPage('Iscrizione alla newsletter', '<h1>Un attimo.</h1><p>Attendi qualche secondo prima di riprovare.</p>', 429);
    }
    @file_put_contents($rateFile, (string) time(), LOCK_EX);
    $payload = ['email' => $email, 'name' => $name, 'consent' => true] + weloraSourceFields($_POST);
    $result = weloraAdminPost('/internal/admin/v1/site/newsletter/subscribe', $payload);
    if ($result['status'] === 0 || $result['status'] >= 500) {
        $result = weloraAdminPost('/internal/admin/v1/site/newsletter/subscribe', $payload);
    }
    if ($result['status'] === 200) {
        header('Location: /newsletter?esito=ok', true, 303);
        exit;
    }
    error_log('[Welora newsletter] admin ha risposto ' . $result['status'] . ' all\'iscrizione.');
    weloraPage('Iscrizione non riuscita', '<h1>L’iscrizione non è riuscita.</h1>' . $sorry, $result['status'] === 422 ? 422 : 503);
}

if (($_GET['esito'] ?? '') === 'ok') {
    weloraPage('Controlla la tua email', '<h1>Controlla la tua email.</h1><p>Ti abbiamo mandato un link per confermare l’iscrizione. Se non lo trovi, guarda anche nella posta indesiderata.</p>');
}

weloraPage('Newsletter di Welora', '<h1>La newsletter di Welora.</h1><p>Una email al mese con le guide nuove di welora.it e le novità di Welora. Niente pubblicità di altri, niente email ogni giorno.</p>' . weloraNewsletterForm());
