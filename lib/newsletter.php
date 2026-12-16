<?php

declare(strict_types=1);

/**
 * Newsletter e disiscrizione (docs/MARKETING_WELORA.md di jellero/welora, «Newsletter»): il sito non tiene iscritti né
 * email. Manda tutto ad admin con la sua chiave (lib/welora-admin.php); admin registra il consenso, manda la conferma
 * (doppia conferma) e la newsletter approvata dal Megamaster, e gestisce la disiscrizione con un clic.
 */

require_once __DIR__ . '/welora-admin.php';

/** Le stesse parole di NewsletterMail::CONSENT in admin: admin le registra come consenso dato. */
const WELORA_NEWSLETTER_CONSENT = 'Iscrivimi alla newsletter di Welora: una email al mese con le novità e le guide pubblicate. Posso disiscrivermi con un clic.';

/** Campi della fonte che consent.js aggiunge ai moduli (docs/ADMIN_AUTOMATION.md, «Fonte della richiesta»). */
const WELORA_SOURCE_FIELDS = ['landing_page', 'form_page', 'referrer_host', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

function weloraE(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * I campi della fonte dal modulo, come stringhe corte: admin poi scarta quelli che non sembrano giusti.
 *
 * @param array<string, mixed> $post
 * @return array<string, string>
 */
function weloraSourceFields(array $post): array
{
    $fields = [];
    foreach (WELORA_SOURCE_FIELDS as $name) {
        $value = $post[$name] ?? '';
        $fields[$name] = is_string($value) ? mb_substr(trim($value), 0, 300) : '';
    }

    return $fields;
}

/** Un token dei link delle email: 48 caratteri esadecimali, altrimenti ''. */
function weloraToken(mixed $value): string
{
    return is_string($value) && preg_match('/\A[a-f0-9]{48}\z/', $value) === 1 ? $value : '';
}

/** Una pagina del sito con testata e piede di /risorse, fuori da Google. */
function weloraPage(string $title, string $main, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    $base = (string) file_get_contents(dirname(__DIR__) . '/risorse.html');
    [$header, $rest] = explode('<main id="main">', $base, 2) + [1 => ''];
    $footer = explode('</main>', $rest, 2)[1] ?? '</body></html>';
    $header = (string) preg_replace('~\s*<script type="application/ld\+json">.*?</script>~s', '', $header);
    $header = (string) preg_replace('~\s*<link rel="canonical" href="[^"]*">~', '', $header);
    $header = (string) preg_replace_callback('~<title>.*?</title>~s', static fn (): string => '<title>' . weloraE($title) . ' — Welora</title>', $header, 1);
    $header = str_replace('</head>', '  <meta name="robots" content="noindex, follow">' . "\n</head>", $header);
    echo $header . '<main id="main"><section class="page-hero editorial-hero"><div class="container">' . $main . '</div></section></main>' . $footer;
    exit;
}

/** Il modulo di iscrizione, sulla pagina /newsletter e in fondo a /risorse. */
function weloraNewsletterForm(): string
{
    return '<form class="lead-form newsletter-form" action="/newsletter" method="post" data-newsletter-form>'
        . '<input type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true" class="sr-only">'
        . '<div class="form-grid-two"><label>Email<input name="email" type="email" autocomplete="email" required maxlength="254"></label>'
        . '<label>Nome (facoltativo)<input name="name" autocomplete="given-name" maxlength="160"></label></div>'
        . '<label class="consent"><input type="checkbox" name="consent" value="1" required><span>' . weloraE(WELORA_NEWSLETTER_CONSENT) . ' Ho letto l’<a href="/privacy" target="_blank" rel="noopener">informativa privacy</a>.</span></label>'
        . '<div class="form-footer"><button class="button" type="submit">Iscriviti</button></div>'
        . '</form>';
}

/** Il riquadro della newsletter in fondo alle pagine di /risorse. */
function weloraNewsletterBox(): string
{
    return '<section class="section newsletter-box"><div class="container"><h2>Una email al mese, solo cose utili.</h2>'
        . '<p>Le guide nuove di welora.it e le novità di Welora. Ti chiediamo di confermare l’iscrizione via email, e ti disiscrivi con un clic.</p>'
        . weloraNewsletterForm() . '</div></section>';
}
