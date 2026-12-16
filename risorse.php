<?php

declare(strict_types=1);

/**
 * /risorse, /risorse/{post}, /risorse/{post}/copertina[-verticale|-larga].jpg|png, video[-orizzontale].mp4, /sitemap.xml (regole in .htaccess).
 * I post arrivano da admin (lib/risorse.php). Finché i post non sono accesi (risorse_enabled) /risorse resta la
 * pagina fissa di oggi e gli indirizzi dei post rispondono 404.
 */

require __DIR__ . '/lib/risorse.php';
require __DIR__ . '/lib/newsletter.php';

header('X-Content-Type-Options: nosniff');
$root = __DIR__;
$view = (string) ($_GET['view'] ?? 'list');
$slug = (string) ($_GET['slug'] ?? '');
$file = (string) ($_GET['file'] ?? '');
$enabled = risorse_enabled();

if ($view === 'sitemap') {
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    $xml = (string) file_get_contents($root . '/sitemap.xml');
    echo $enabled ? str_replace('</urlset>', risorse_sitemap_rows(risorse_posts()) . '</urlset>', $xml) : $xml;
    exit;
}

// Il riquadro della newsletter va in fondo a /risorse e a ogni post (lib/newsletter.php).
$base = str_replace('</main>', weloraNewsletterBox() . '</main>', (string) file_get_contents($root . '/risorse.html'));
$notFound = static function () use ($base): never {
    http_response_code(404);
    header('X-Robots-Tag: noindex');
    header('Cache-Control: no-store');
    [$header] = explode('<main id="main">', $base, 2);
    $footer = explode('</main>', $base, 2)[1] ?? '</body></html>';
    $header = (string) preg_replace('~<title>.*?</title>~s', '<title>Pagina non trovata — Welora</title>', $header, 1);
    echo $header . '<main id="main"><section class="page-hero editorial-hero"><div class="container"><h1>Questa pagina non c’è.</h1><p>Il post potrebbe non essere ancora uscito o essere stato ritirato.</p><div class="hero-links"><a class="button" href="/risorse">Tutte le guide e risorse</a></div></div></section></main>' . $footer;
    exit;
};

if ($slug === '') {
    header('Cache-Control: no-cache');
    $posts = $enabled ? risorse_posts() : [];
    if ($posts === []) {
        echo $base;
        exit;
    }
    $topic = is_string($_GET['tema'] ?? null) ? mb_substr(trim($_GET['tema']), 0, 80) : '';
    $sections = risorse_list_sections($posts, $topic);
    // I post vanno dopo la testata della pagina, prima dei tre percorsi (manuale, Academy, guide).
    $html = (string) preg_replace('~(<section class="page-hero editorial-hero">.*?</section>)~s', '$1' . str_replace(['\\', '$'], ['\\\\', '\\$'], $sections), $base, 1);
    if ($topic !== '') {
        $html = str_replace('</head>', '  <meta name="robots" content="noindex, follow">' . "\n</head>", $html);
    }
    echo $html;
    exit;
}

if (!$enabled || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) !== 1) {
    $notFound();
}
$posts = risorse_posts();
$post = risorse_find($posts, $slug);
if ($post === null) {
    $notFound();
}

if ($file !== '') {
    $media = risorse_media_file($post, $file);
    if ($media === null) {
        $notFound();
    }
    risorse_send_file($media);
    exit;
}

header('Cache-Control: no-cache');
[$header, $rest] = explode('<main id="main">', $base, 2);
$footer = explode('</main>', $rest, 2)[1] ?? '</body></html>';
echo risorse_head($header, $post) . '<main id="main">' . risorse_post_main($post, $posts, $root) . weloraNewsletterBox() . '</main>' . $footer;
