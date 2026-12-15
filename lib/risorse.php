<?php

declare(strict_types=1);

/**
 * /risorse: i post di Marketing Welora usciti (docs/MARKETING_WELORA.md di jellero/welora, «Pagina pubblica»).
 * Il sito non ha un archivio suo: legge il feed firmato di admin e lo tiene in cache fino al prossimo post
 * (al massimo 5 minuti). Copertina e video si scaricano una volta e si servono dal sito.
 */

require_once __DIR__ . '/welora-admin.php';

const RISORSE_SITE = 'https://www.welora.it';
const RISORSE_FEED_PATH = '/internal/admin/v1/site/posts';
const RISORSE_MAX_TTL = 300;
const RISORSE_RETRY_TTL = 60;
const RISORSE_MAX_MEDIA = 20971520;

/**
 * I post si vedono su anteprima.welora.it (Caddy manda X-Forwarded-Host e lo sovrascrive sempre) e su www solo
 * quando il super admin scrive WEB_POSTS_ON_WWW=1 in /opt/welora/config/web-admin.env.
 */
function risorse_enabled(): bool
{
    if (getenv('WEB_POSTS_ON_WWW') === '1') {
        return true;
    }
    $forwarded = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''))[0]));

    return $forwarded === 'anteprima.welora.it';
}

function risorse_cache_dir(): string
{
    foreach ([(string) (getenv('WEB_CACHE_DIR') ?: '/var/cache/welora-web'), sys_get_temp_dir() . '/welora-web-cache'] as $dir) {
        if ((is_dir($dir) || @mkdir($dir, 0700, true)) && is_writable($dir)) {
            return $dir;
        }
    }

    return sys_get_temp_dir();
}

/**
 * Il feed, dalla cache o da admin. Se admin non risponde resta la copia di prima (se c'è) e si riprova dopo un minuto.
 *
 * @param null|callable(): array{status:int, body:string} $fetch per i test
 * @return list<array<string,mixed>> post usciti, più nuovi prima
 */
function risorse_posts(?callable $fetch = null, ?int $now = null): array
{
    $now ??= time();
    $file = risorse_cache_dir() . '/feed.json';
    $cached = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    $cached = is_array($cached) && isset($cached['expires'], $cached['posts']) && is_array($cached['posts']) ? $cached : null;
    if ($cached === null || (int) $cached['expires'] <= $now) {
        $lock = fopen($file . '.lock', 'c');
        if ($lock !== false && flock($lock, LOCK_EX | LOCK_NB)) {
            $cached = risorse_refresh($file, $cached, $fetch ?? static fn (): array => weloraAdminGet(RISORSE_FEED_PATH), $now);
            flock($lock, LOCK_UN);
        }
        if ($lock !== false) {
            fclose($lock);
        }
    }
    $posts = [];
    foreach ($cached['posts'] ?? [] as $post) {
        // Un post ritirato sparisce al prossimo giro; uno non ancora uscito non si mostra mai, nemmeno da una copia vecchia.
        if (is_array($post) && risorse_valid($post) && strtotime((string) $post['published_at']) <= $now) {
            $posts[] = $post;
        }
    }

    return $posts;
}

/**
 * @param array<string,mixed>|null $cached
 * @param callable(): array{status:int, body:string} $fetch
 * @return array<string,mixed>|null
 */
function risorse_refresh(string $file, ?array $cached, callable $fetch, int $now): ?array
{
    $result = $fetch();
    $data = $result['status'] === 200 ? (json_decode($result['body'], true)['data'] ?? null) : null;
    if (!is_array($data) || !isset($data['posts']) || !is_array($data['posts'])) {
        if ($result['status'] !== 0) {
            error_log('[Welora sito] feed di /risorse non valido, risposta ' . $result['status']);
        }
        if ($cached === null) {
            return null;
        }
        $cached['expires'] = $now + RISORSE_RETRY_TTL;
    } else {
        $ttl = RISORSE_MAX_TTL;
        $next = isset($data['next_release_at']) && is_string($data['next_release_at']) ? strtotime($data['next_release_at']) : false;
        if ($next !== false) {
            $ttl = max(5, min($ttl, $next - $now));
        }
        $cached = ['expires' => $now + $ttl, 'posts' => array_values($data['posts'])];
    }
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, json_encode($cached, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        rename($tmp, $file);
    }

    return $cached;
}

/** @param array<string,mixed> $post */
function risorse_valid(array $post): bool
{
    return isset($post['id'], $post['slug'], $post['title'], $post['published_at'])
        && is_string($post['slug']) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $post['slug']) === 1
        && is_string($post['published_at']) && strtotime($post['published_at']) !== false;
}

/**
 * @param list<array<string,mixed>> $posts
 * @return array<string,mixed>|null
 */
function risorse_find(array $posts, string $slug): ?array
{
    foreach ($posts as $post) {
        if ($post['slug'] === $slug) {
            return $post;
        }
    }

    return null;
}

function risorse_e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function risorse_url(array $post): string
{
    return RISORSE_SITE . '/risorse/' . $post['slug'];
}

/**
 * Copertine e video del post: [kind => [nome nel sito, tipo, byte, secondi]] solo per quelli approvati.
 * kind: cover (1200×630), video (9:16), video_wide (16:9), cover_reel (1080×1920), cover_youtube (1280×720).
 *
 * @param array<string,mixed> $post
 * @return array<string,array{name:string,type:string,bytes:int,seconds:int,version:int}>
 */
function risorse_media(array $post): array
{
    $media = is_array($post['media'] ?? null) ? $post['media'] : [];
    $out = [];
    // cover_feed (1080×1350) serve solo ai social: il sito non lo mostra. Un feed vecchio senza le chiavi nuove va bene.
    $names = [
        'cover' => ['image/jpeg' => 'copertina.jpg', 'image/png' => 'copertina.png'],
        'video' => ['video/mp4' => 'video.mp4'],
        'video_wide' => ['video/mp4' => 'video-orizzontale.mp4'],
        'cover_reel' => ['image/jpeg' => 'copertina-verticale.jpg', 'image/png' => 'copertina-verticale.png'],
        'cover_youtube' => ['image/jpeg' => 'copertina-larga.jpg', 'image/png' => 'copertina-larga.png'],
    ];
    foreach ($names as $kind => $types) {
        $item = $media[$kind] ?? null;
        if (is_array($item) && isset($types[(string) ($item['type'] ?? '')]) && (int) ($item['bytes'] ?? 0) > 0 && (int) ($item['bytes'] ?? 0) <= RISORSE_MAX_MEDIA) {
            $out[$kind] = [
                'name' => $types[(string) $item['type']],
                'type' => (string) $item['type'],
                'bytes' => (int) $item['bytes'],
                'seconds' => (int) ($item['seconds'] ?? 0),
                'version' => (int) ($media['version'] ?? 0),
            ];
        }
    }

    return $out;
}

/** Durata ISO 8601 per schema.org (PT1M5S). */
function risorse_duration(int $seconds): string
{
    $minutes = intdiv($seconds, 60);

    return 'PT' . ($minutes > 0 ? $minutes . 'M' : '') . ($seconds % 60) . 'S';
}

function risorse_reading_minutes(string $body): int
{
    return max(1, (int) round(str_word_count(strip_tags($body), 0, 'àèéìòùÀÈÉÌÒÙ’\'') / 200));
}

function risorse_date(string $iso): string
{
    $months = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
    $date = new DateTimeImmutable($iso);
    $date = $date->setTimezone(new DateTimeZone('Europe/Rome'));

    return $date->format('j') . ' ' . $months[(int) $date->format('n') - 1] . ' ' . $date->format('Y');
}

/** Testo semplice del post in HTML: righe vuote = paragrafi, «## » = sottotitolo, «- » = elenco, link https. */
function risorse_body(string $body): string
{
    $html = '';
    foreach (preg_split('/\R{2,}/', trim(str_replace("\r\n", "\n", $body))) ?: [] as $block) {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $block)), static fn (string $l): bool => $l !== ''));
        $paragraph = [];
        $list = [];
        $flush = static function () use (&$html, &$paragraph, &$list): void {
            if ($paragraph !== []) {
                $html .= '<p>' . implode('<br>', $paragraph) . "</p>\n";
                $paragraph = [];
            }
            if ($list !== []) {
                $html .= '<ul><li>' . implode('</li><li>', $list) . "</li></ul>\n";
                $list = [];
            }
        };
        foreach ($lines as $line) {
            if (str_starts_with($line, '## ')) {
                $flush();
                $html .= '<h2>' . risorse_inline(substr($line, 3)) . "</h2>\n";
            } elseif (str_starts_with($line, '- ')) {
                if ($paragraph !== []) {
                    $flush();
                }
                $list[] = risorse_inline(substr($line, 2));
            } else {
                if ($list !== []) {
                    $flush();
                }
                $paragraph[] = risorse_inline($line);
            }
        }
        $flush();
    }

    return $html;
}

function risorse_inline(string $text): string
{
    $escaped = risorse_e($text);

    return (string) preg_replace_callback(
        '~https://[^\s<>"&]+(?:&amp;[^\s<>"&]+)*~',
        static function (array $m): string {
            $url = rtrim($m[0], '.,;:)');
            $rest = substr($m[0], strlen($url));

            return '<a href="' . $url . '" rel="noopener nofollow" target="_blank">' . $url . '</a>' . $rest;
        },
        $escaped,
    );
}

/** Link alla voce del manuale: all'ancora se /manuale/ la contiene, altrimenti all'indice. */
function risorse_manual_link(?string $topic, string $root): ?string
{
    if ($topic === null || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $topic) !== 1) {
        return null;
    }
    $manual = (string) @file_get_contents($root . '/manuale/index.html');

    return str_contains($manual, 'id="' . $topic . '"') ? '/manuale/#' . $topic : '/manuale/';
}

/**
 * Le intestazioni della pagina del post: title, description, canonical, og, Twitter e schema.org.
 *
 * @param array<string,mixed> $post
 */
function risorse_head(string $header, array $post): string
{
    $url = risorse_url($post);
    $title = (string) $post['title'] . ' — Welora';
    $summary = (string) ($post['summary'] ?? '');
    $media = risorse_media($post);
    $set = static function (string $html, string $pattern, string $replacement): string {
        return (string) preg_replace_callback($pattern, static fn (): string => $replacement, $html, 1);
    };
    $header = $set($header, '~<title>.*?</title>~s', '<title>' . risorse_e($title) . '</title>');
    $header = $set($header, '~<meta name="description" content="[^"]*">~', '<meta name="description" content="' . risorse_e($summary) . '">');
    $header = $set($header, '~<link rel="canonical" href="[^"]*">~', '<link rel="canonical" href="' . risorse_e($url) . '">');
    $header = (string) preg_replace('~\s*<meta (?:property="(?:og|article):[^"]*"|name="twitter:[^"]*") content="[^"]*">~', '', $header);
    $header = (string) preg_replace('~\s*<script type="application/ld\+json">.*?</script>~s', '', $header);

    $published = (new DateTimeImmutable((string) $post['published_at']))->format(DATE_ATOM);
    $modified = isset($post['updated_at']) && is_string($post['updated_at']) && strtotime($post['updated_at']) !== false
        ? max($published, (new DateTimeImmutable($post['updated_at']))->format(DATE_ATOM))
        : $published;
    $meta = [
        ['property', 'og:type', 'article'],
        ['property', 'og:locale', 'it_IT'],
        ['property', 'og:site_name', 'Welora'],
        ['property', 'og:url', $url],
        ['property', 'og:title', $title],
        ['property', 'og:description', $summary],
        ['property', 'article:published_time', $published],
        ['property', 'article:modified_time', $modified],
    ];
    if ((string) ($post['topic'] ?? '') !== '') {
        $meta[] = ['property', 'article:section', (string) $post['topic']];
    }
    $image = null;
    if (isset($media['cover'])) {
        $image = $url . '/' . $media['cover']['name'];
        array_push($meta, ['property', 'og:image', $image], ['property', 'og:image:type', $media['cover']['type']], ['property', 'og:image:width', '1200'], ['property', 'og:image:height', '630'], ['property', 'og:image:alt', (string) $post['title']]);
    }
    if (isset($media['video'])) {
        array_push($meta, ['property', 'og:video', $url . '/video.mp4'], ['property', 'og:video:type', 'video/mp4'], ['property', 'og:video:width', '1080'], ['property', 'og:video:height', '1920']);
    }
    $meta[] = ['name', 'twitter:card', $image !== null ? 'summary_large_image' : 'summary'];
    $tags = '';
    foreach ($meta as [$attribute, $name, $content]) {
        $tags .= "\n  <meta " . $attribute . '="' . $name . '" content="' . risorse_e($content) . '">';
    }

    $article = [
        '@context' => 'https://schema.org',
        '@type' => 'Article',
        'headline' => mb_substr((string) $post['title'], 0, 110),
        'description' => $summary,
        'url' => $url,
        'mainEntityOfPage' => $url,
        'datePublished' => $published,
        'dateModified' => $modified,
        'inLanguage' => 'it-IT',
        'author' => ['@type' => 'Organization', 'name' => 'Welora', 'url' => RISORSE_SITE . '/'],
        'publisher' => ['@type' => 'Organization', 'name' => 'Welora', 'logo' => ['@type' => 'ImageObject', 'url' => RISORSE_SITE . '/favicon.svg']],
    ];
    if ((string) ($post['topic'] ?? '') !== '') {
        $article['articleSection'] = (string) $post['topic'];
    }
    if ($image !== null) {
        $article['image'] = [$image];
    }
    if (isset($media['video'])) {
        $video = [
            '@type' => 'VideoObject',
            'name' => (string) $post['title'],
            'description' => $summary !== '' ? $summary : (string) $post['title'],
            'uploadDate' => $published,
            'contentUrl' => $url . '/video.mp4',
            'embedUrl' => $url,
            'inLanguage' => 'it-IT',
        ];
        if ($image !== null) {
            $video['thumbnailUrl'] = [$image];
        }
        if ($media['video']['seconds'] > 0) {
            $video['duration'] = risorse_duration($media['video']['seconds']);
        }
        $article['video'] = $video;
    }
    $breadcrumb = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => RISORSE_SITE . '/'],
        ['@type' => 'ListItem', 'position' => 2, 'name' => 'Guide e risorse', 'item' => RISORSE_SITE . '/risorse'],
        ['@type' => 'ListItem', 'position' => 3, 'name' => (string) $post['title'], 'item' => $url],
    ]];
    $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $tags .= "\n  <script type=\"application/ld+json\">" . json_encode($breadcrumb, $flags) . '</script>';
    $tags .= "\n  <script type=\"application/ld+json\">" . json_encode($article, $flags) . "</script>\n";

    return str_replace('</head>', $tags . '</head>', $header);
}

/**
 * La scheda di un post nell'elenco.
 *
 * @param array<string,mixed> $post
 */
function risorse_card(array $post, bool $big = false): string
{
    $media = risorse_media($post);
    $href = '/risorse/' . $post['slug'];
    $cover = isset($media['cover'])
        ? '<img src="' . risorse_e($href . '/' . $media['cover']['name'] . '?v=' . $media['cover']['version']) . '" alt="" width="1200" height="630" loading="lazy" decoding="async">'
        : '';

    return '<article class="card editorial-card risorse-card' . ($big ? ' risorse-card-big' : '') . '">' . $cover
        . '<div class="risorse-card-text">'
        . ((string) ($post['topic'] ?? '') !== '' ? '<span class="kicker">' . risorse_e($post['topic']) . '</span>' : '')
        . '<h3><a href="' . risorse_e($href) . '">' . risorse_e($post['title']) . '</a></h3>'
        . ($big && (string) ($post['summary'] ?? '') !== '' ? '<p>' . risorse_e($post['summary']) . '</p>' : '')
        . '<p class="risorse-meta"><time datetime="' . risorse_e($post['published_at']) . '">' . risorse_e(risorse_date((string) $post['published_at'])) . '</time>'
        . ' · ' . risorse_reading_minutes((string) ($post['body'] ?? '')) . ' min di lettura' . (isset($media['video']) ? ' · Video' : '') . '</p>'
        . '</div></article>';
}

/**
 * Le sezioni dei post in /risorse: l'ultima uscita in grande, poi l'archivio con il filtro per tema (link, senza script).
 *
 * @param list<array<string,mixed>> $posts
 */
function risorse_list_sections(array $posts, string $topic): string
{
    if ($posts === []) {
        return '';
    }
    $topics = [];
    foreach ($posts as $post) {
        $name = (string) ($post['topic'] ?? '');
        if ($name !== '') {
            $topics[$name] = ($topics[$name] ?? 0) + 1;
        }
    }
    $filtered = $topic === '' ? $posts : array_values(array_filter($posts, static fn (array $p): bool => (string) ($p['topic'] ?? '') === $topic));
    $html = '<section class="page-section editorial-section risorse-latest"><div class="container"><div class="section-intro"><h2>Ultime uscite</h2><p>Un tema alla volta: come si fa con Welora e cosa chiede la legge, con le fonti e la data della verifica.</p></div><div class="risorse-latest-grid">'
        . risorse_card($posts[0], true)
        . '<div class="risorse-latest-side">' . implode('', array_map(static fn (array $p): string => risorse_card($p), array_slice($posts, 1, 3))) . '</div></div></div></section>';
    $html .= '<section class="page-section soft editorial-section" id="archivio"><div class="container"><div class="section-intro"><h2>Tutti i post</h2></div>';
    if (count($topics) > 1) {
        $html .= '<nav class="risorse-topics" aria-label="Filtra per tema"><a href="/risorse#archivio"' . ($topic === '' ? ' aria-current="page"' : '') . '>Tutti (' . count($posts) . ')</a>';
        foreach ($topics as $name => $count) {
            $html .= '<a href="/risorse?tema=' . risorse_e(rawurlencode($name)) . '#archivio"' . ($topic === $name ? ' aria-current="page"' : '') . '>' . risorse_e($name) . ' (' . $count . ')</a>';
        }
        $html .= '</nav>';
    }
    $html .= '<div class="card-grid risorse-grid">' . ($filtered === [] ? '<p>Nessun post per questo tema.</p>' : implode('', array_map(static fn (array $p): string => risorse_card($p), $filtered))) . '</div></div></section>';

    return $html;
}

/**
 * Il contenuto della pagina di un post (dentro <main>).
 *
 * @param array<string,mixed> $post
 * @param list<array<string,mixed>> $posts
 */
function risorse_post_main(array $post, array $posts, string $root): string
{
    $url = risorse_url($post);
    $href = '/risorse/' . $post['slug'];
    $media = risorse_media($post);
    $title = risorse_e($post['title']);
    $html = '<nav class="container editorial-breadcrumb" aria-label="Percorso di navigazione"><a href="/">Home</a><span aria-hidden="true">/</span><a href="/risorse">Guide e risorse</a><span aria-hidden="true">/</span><span aria-current="page">' . $title . '</span></nav>';
    $html .= '<section class="page-hero editorial-hero"><div class="container">'
        . ((string) ($post['topic'] ?? '') !== '' ? '<div class="eyebrow">' . risorse_e($post['topic']) . '</div>' : '')
        . '<h1>' . $title . '</h1>'
        . ((string) ($post['summary'] ?? '') !== '' ? '<p>' . risorse_e($post['summary']) . '</p>' : '')
        . '<p class="risorse-meta">A cura di Welora · <time datetime="' . risorse_e($post['published_at']) . '">' . risorse_e(risorse_date((string) $post['published_at'])) . '</time> · '
        . risorse_reading_minutes((string) ($post['body'] ?? '')) . ' min di lettura</p></div></section>';

    $html .= '<section class="page-section editorial-section"><div class="container editorial-article-layout"><article class="editorial-article risorse-article">';
    if (isset($media['cover']) || isset($media['video'])) {
        $html .= '<div class="risorse-media' . (isset($media['video'], $media['video_wide']) ? ' risorse-media-two' : '') . '">';
        if (isset($media['cover'])) {
            $html .= '<img class="risorse-cover" src="' . risorse_e($href . '/' . $media['cover']['name'] . '?v=' . $media['cover']['version']) . '" alt="' . $title . '" width="1200" height="630">';
        }
        if (isset($media['video'])) {
            // Con il video orizzontale: il verticale sul telefono, l'orizzontale sullo schermo largo (editorial.css).
            // preload="none" su tutti e due, così il telefono non scarica il video che non vede.
            $wide = isset($media['video_wide']);
            $poster = static function (string $kind) use ($media, $href): string {
                $item = $media[$kind] ?? $media['cover'] ?? null;

                return $item !== null ? ' poster="' . risorse_e($href . '/' . $item['name'] . '?v=' . $item['version']) . '"' : '';
            };
            $html .= '<video class="risorse-video' . ($wide ? ' risorse-video-tall' : '') . '" controls playsinline preload="' . ($wide ? 'none' : 'metadata') . '" width="1080" height="1920"' . $poster('cover_reel') . ' aria-label="Video: ' . $title . '">'
                . '<source src="' . risorse_e($href . '/video.mp4?v=' . $media['video']['version']) . '" type="video/mp4">'
                . '<a href="' . risorse_e($href . '/video.mp4') . '">Scarica il video</a></video>';
            if ($wide) {
                $html .= '<video class="risorse-video risorse-video-wide" controls playsinline preload="none" width="1920" height="1080"' . $poster('cover_youtube') . ' aria-label="Video: ' . $title . '">'
                    . '<source src="' . risorse_e($href . '/video-orizzontale.mp4?v=' . $media['video_wide']['version']) . '" type="video/mp4">'
                    . '<a href="' . risorse_e($href . '/video-orizzontale.mp4') . '">Scarica il video</a></video>';
            }
        }
        $html .= '</div>';
    }
    $html .= risorse_body((string) ($post['body'] ?? ''));
    // Sul sito solo le fonti esterne con il link: una riga senza link è una nota interna e resta in admin.
    $sources = array_values(array_filter(
        is_array($post['sources'] ?? null) ? $post['sources'] : [],
        static fn ($source): bool => is_array($source) && is_string($source['url'] ?? null) && str_starts_with($source['url'], 'https://'),
    ));
    if ($sources !== []) {
        $html .= '<h2>Fonti</h2><ul class="risorse-sources">';
        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }
            $label = risorse_e($source['label'] ?? '');
            $link = is_string($source['url'] ?? null) && str_starts_with($source['url'], 'https://') ? $source['url'] : null;
            $html .= '<li>' . ($link !== null ? '<a href="' . risorse_e($link) . '" rel="noopener nofollow" target="_blank">' . $label . '</a>' : $label) . '</li>';
        }
        $html .= '</ul>';
    }
    if ($sources !== [] && is_string($post['sources_checked_on'] ?? null) && strtotime($post['sources_checked_on']) !== false) {
        $html .= '<p class="risorse-meta">Fonti verificate il ' . risorse_e(risorse_date($post['sources_checked_on'] . 'T12:00:00+01:00')) . '.</p>';
    }
    $html .= '</article><aside class="card editorial-aside risorse-aside">';
    $manual = risorse_manual_link(is_string($post['manual_topic'] ?? null) ? $post['manual_topic'] : null, $root);
    if ($manual !== null) {
        $html .= '<h2>Nel manuale</h2><p>La funzione passo per passo.</p><a href="' . risorse_e($manual) . '">Apri la voce del manuale →</a><hr>';
    }
    $u = rawurlencode($url);
    $t = rawurlencode((string) $post['title']);
    $html .= '<h2>Condividi</h2><nav class="risorse-share" aria-label="Condividi">'
        . '<a class="risorse-share-fb" href="https://www.facebook.com/sharer/sharer.php?u=' . $u . '" rel="noopener noreferrer" target="_blank" aria-label="Condividi su Facebook" title="Condividi su Facebook"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M13.5 21v-7.5h2.5l.4-3h-2.9V8.6c0-.9.3-1.5 1.5-1.5h1.5V4.4c-.3 0-1.2-.1-2.2-.1-2.2 0-3.7 1.3-3.7 3.8v2.4H8v3h2.6V21h2.9z"/></svg></a>'
        . '<a class="risorse-share-wa" href="https://wa.me/?text=' . $t . '%20' . $u . '" rel="noopener noreferrer" target="_blank" aria-label="Condividi su WhatsApp" title="Condividi su WhatsApp"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2c-1.5 0-3-.4-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1-.7-.3-1.4-.7-2-1.3-.5-.5-1-1.1-1.3-1.7-.1-.2 0-.4.1-.5l.4-.5.2-.4v-.4l-.8-1.9c-.2-.5-.4-.4-.6-.4h-.5c-.2 0-.5.1-.7.3-.2.3-.9.9-.9 2.2s1 2.6 1.1 2.7c.1.2 1.9 2.9 4.6 4 1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.1-1.2l-.4-.4z"/></svg></a>'
        . '<a class="risorse-share-li" href="https://www.linkedin.com/sharing/share-offsite/?url=' . $u . '" rel="noopener noreferrer" target="_blank" aria-label="Condividi su LinkedIn" title="Condividi su LinkedIn"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M4.98 3.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zM3 9.5h4V21H3V9.5zm6.5 0h3.8v1.6h.1c.5-1 1.8-2 3.8-2 4 0 4.8 2.6 4.8 6V21h-4v-5.2c0-1.2 0-2.8-1.7-2.8s-2 1.3-2 2.7V21h-4V9.5z"/></svg></a>'
        . '<a class="risorse-share-x" href="https://x.com/intent/post?url=' . $u . '&amp;text=' . $t . '" rel="noopener noreferrer" target="_blank" aria-label="Condividi su X" title="Condividi su X"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M17.8 3h3.1l-6.8 7.7L22 21h-6.2l-4.9-6.4L5.3 21H2.2l7.2-8.3L2 3h6.4l4.4 5.8L17.8 3zm-1.1 16.2h1.7L7.4 4.7H5.6l11.1 14.5z"/></svg></a>'
        . '</nav>';
    if (is_string($post['youtube_url'] ?? null) && preg_match('~^https://www\.youtube\.com/watch\?v=[A-Za-z0-9_-]+$~', $post['youtube_url']) === 1) {
        $html .= '<hr><a class="risorse-youtube" href="' . risorse_e($post['youtube_url']) . '" rel="noopener noreferrer" target="_blank"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M21.6 7.2a2.5 2.5 0 0 0-1.8-1.8C18.2 5 12 5 12 5s-6.2 0-7.8.4A2.5 2.5 0 0 0 2.4 7.2 26 26 0 0 0 2 12a26 26 0 0 0 .4 4.8 2.5 2.5 0 0 0 1.8 1.8C5.8 19 12 19 12 19s6.2 0 7.8-.4a2.5 2.5 0 0 0 1.8-1.8A26 26 0 0 0 22 12a26 26 0 0 0-.4-4.8zM10 15V9l5.2 3L10 15z"/></svg>Guarda su YouTube</a>';
    }
    $related = array_slice(array_values(array_filter($posts, static fn (array $p): bool => $p['slug'] !== $post['slug'] && (string) ($p['topic'] ?? '') === (string) ($post['topic'] ?? ''))), 0, 3);
    if ($related !== []) {
        $html .= '<hr><h2>Sullo stesso tema</h2><nav>' . implode('', array_map(static fn (array $p): string => '<a href="/risorse/' . risorse_e($p['slug']) . '">' . risorse_e($p['title']) . '</a>', $related)) . '</nav>';
    }
    $html .= '<hr><a href="/risorse">Tutti i post</a></aside></div></section>';

    return $html;
}

/** @param list<array<string,mixed>> $posts */
function risorse_sitemap_rows(array $posts): string
{
    $rows = '';
    foreach ($posts as $post) {
        $modified = is_string($post['updated_at'] ?? null) && strtotime($post['updated_at']) !== false ? max((string) $post['published_at'], $post['updated_at']) : (string) $post['published_at'];
        $rows .= '  <url><loc>' . htmlspecialchars(risorse_url($post), ENT_XML1, 'UTF-8') . '</loc><lastmod>' . substr((new DateTimeImmutable($modified))->format(DATE_ATOM), 0, 10) . "</lastmod><priority>0.6</priority></url>\n";
    }

    return $rows;
}

/**
 * Il file del post (copertina o video) dalla cache del sito; la prima volta lo scarica da admin.
 *
 * @param array<string,mixed> $post
 * @return array{path:string,type:string,bytes:int}|null
 */
function risorse_media_file(array $post, string $name): ?array
{
    foreach (risorse_media($post) as $kind => $item) {
        if ($item['name'] !== $name) {
            continue;
        }
        $dir = risorse_cache_dir() . '/media';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        $path = $dir . '/' . (int) $post['id'] . '-' . $item['version'] . '-' . $name;
        if (!is_file($path) || filesize($path) !== $item['bytes']) {
            $tmp = $path . '.' . bin2hex(random_bytes(4));
            $result = weloraAdminGet('/internal/admin/v1/site/posts/' . (int) $post['id'] . '/' . $kind, $tmp, RISORSE_MAX_MEDIA);
            clearstatcache(true, $tmp);
            if ($result['status'] !== 200 || !is_file($tmp) || filesize($tmp) !== $item['bytes']) {
                @unlink($tmp);
                error_log('[Welora sito] ' . $name . ' del post ' . (int) $post['id'] . ' non scaricato da admin (' . $result['status'] . ')');

                return null;
            }
            rename($tmp, $path);
            foreach (glob($dir . '/' . (int) $post['id'] . '-*-' . $name) ?: [] as $old) {
                if ($old !== $path) {
                    @unlink($old);
                }
            }
            risorse_prune_media($dir, risorse_media_cap(), $path);
        } elseif (filemtime($path) < time() - 3600) {
            @touch($path); // usato di recente: è l'ultimo a uscire dalla cache
        }

        return ['path' => $path, 'type' => $item['type'], 'bytes' => $item['bytes']];
    }

    return null;
}

/**
 * Manda un file con il supporto di Range (serve ai video su Safari e iPhone).
 *
 * @param array{path:string,type:string,bytes:int} $file
 */
function risorse_send_file(array $file): void
{
    $size = $file['bytes'];
    $start = 0;
    $end = $size - 1;
    header('Content-Type: ' . $file['type']);
    header('Accept-Ranges: bytes');
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    if ($range !== '') {
        if (preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);

            return;
        }
        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]);
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $end : min($end, (int) $m[2]);
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);

            return;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    header('Content-Length: ' . ($end - $start + 1));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        return;
    }
    $handle = fopen($file['path'], 'rb');
    if ($handle === false) {
        return;
    }
    fseek($handle, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($handle)) {
        $chunk = fread($handle, min(65536, $left));
        if ($chunk === false) {
            break;
        }
        echo $chunk;
        $left -= strlen($chunk);
    }
    fclose($handle);
}

/** Tetto della cache di copertine e video: WEB_CACHE_MAX_MB, di base 500 MB (il disco di produzione è all'80%). */
function risorse_media_cap(): int
{
    $mb = (int) (getenv('WEB_CACHE_MAX_MB') ?: 500);

    return max(50, $mb) * 1048576;
}

/**
 * Tiene la cartella dei media sotto $maxBytes togliendo prima i file usati meno di recente; $keep (appena scaricato)
 * resta sempre. Un file tolto si riscarica da admin alla prossima visita.
 */
function risorse_prune_media(string $dir, int $maxBytes, ?string $keep = null): void
{
    $files = [];
    $total = 0;
    foreach (glob($dir . '/*') ?: [] as $file) {
        if (!is_file($file)) {
            continue;
        }
        $size = (int) filesize($file);
        $total += $size;
        $files[] = ['path' => $file, 'size' => $size, 'time' => (int) filemtime($file)];
    }
    usort($files, static fn (array $a, array $b): int => $a['time'] <=> $b['time']);
    foreach ($files as $file) {
        if ($total <= $maxBytes) {
            break;
        }
        if ($file['path'] !== $keep && @unlink($file['path'])) {
            $total -= $file['size'];
        }
    }
}
