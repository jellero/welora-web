<?php

declare(strict_types=1);

// Prova lib/risorse.php con un feed finto, senza admin e senza rete.
// Uso: php tests/risorse-check.php  (dalla cartella del sito)

$cache = sys_get_temp_dir() . '/risorse-check-' . bin2hex(random_bytes(4));
putenv('WEB_CACHE_DIR=' . $cache);
putenv('WEB_POSTS_ON_WWW');
require dirname(__DIR__) . '/lib/risorse.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'NO   ') . $what . "\n";
    $fail |= $ok ? 0 : 1;
};

$now = strtotime('2027-01-13T10:00:00+01:00');
$post = static fn (int $id, string $slug, string $at, array $extra = []): array => $extra + [
    'id' => $id, 'slug' => $slug, 'title' => 'Titolo ' . $id, 'topic' => 'Software', 'summary' => 'Descrizione ' . $id,
    'body' => "Primo paragrafo.\n\n## Sottotitolo\n- uno\n- due", 'sources' => [], 'sources_checked_on' => null,
    'manual_topic' => null, 'published_at' => $at, 'updated_at' => $at, 'youtube_url' => null, 'media' => null,
];
$cin = $post(7, 'il-cin-cos-e', '2027-01-12T09:00:00+01:00', [
    'title' => 'Il CIN: cos’è <e> dove va',
    'topic' => 'Adempimenti',
    'summary' => 'Cosa chiede la legge & cosa fanno i portali.',
    'body' => "Il codice va esposto.\nAnche negli annunci: https://bdsr.ministeroturismo.gov.it.\n\n## Dove\n- All'esterno\n- Negli annunci\n\n<script>alert(1)</script>",
    'sources' => [['label' => 'Ministero del Turismo', 'url' => 'https://bdsr.ministeroturismo.gov.it'], ['label' => 'D.L. 145/2023', 'url' => null], ['label' => 'Link finto', 'url' => 'javascript:alert(1)']],
    'sources_checked_on' => '2027-01-10',
    'manual_topic' => 'tariffe',
    'youtube_url' => 'https://www.youtube.com/watch?v=abcDEF12345',
    'media' => ['version' => 42, 'cover' => ['path' => '/x', 'type' => 'image/jpeg', 'bytes' => 1000], 'video' => ['path' => '/y', 'type' => 'video/mp4', 'bytes' => 5000, 'seconds' => 65]],
]);
$feed = ['posts' => [
    $post(9, 'domani', '2027-01-14T09:00:00+01:00'),
    $cin,
    $post(5, 'tariffe', '2027-01-11T09:00:00+01:00'),
    $post(4, 'Indirizzo Non Valido', '2027-01-10T09:00:00+01:00'),
], 'next_release_at' => '2027-01-13T10:02:00+01:00', 'generated_at' => '2027-01-13T10:00:00+01:00'];

// Feed e cache.
$calls = 0;
$fetch = static function () use (&$calls, &$feed): array {
    $calls++;

    return ['status' => 200, 'body' => json_encode(['data' => $feed])];
};
$posts = risorse_posts($fetch, $now);
$check('solo i post usciti e con indirizzo valido', array_column($posts, 'slug') === ['il-cin-cos-e', 'tariffe']);
risorse_posts($fetch, $now + 60);
$check('la cache evita una seconda chiamata', $calls === 1);
risorse_posts($fetch, $now + 121);
$check('la cache finisce all’uscita del post successivo', $calls === 2);
$down = static fn (): array => ['status' => 0, 'body' => ''];
$check('admin giù: resta la copia di prima', count(risorse_posts($down, $now + 500)) === 2);
$check('una copia vecchia non mostra post futuri', !in_array('domani', array_column(risorse_posts($down, $now + 500), 'slug'), true));
$check('una copia vecchia mostra il post quando arriva la sua ora', in_array('domani', array_column(risorse_posts($down, strtotime('2027-01-14T09:00:01+01:00')), 'slug'), true));
array_map('unlink', glob($cache . '/feed.json*') ?: []);
$check('admin giù senza copia: nessun post', risorse_posts($down, $now) === []);

// Accensione: anteprima sì, www solo con la variabile.
$_SERVER['HTTP_X_FORWARDED_HOST'] = 'www.welora.it';
$check('www spento di base', !risorse_enabled());
$_SERVER['HTTP_X_FORWARDED_HOST'] = 'anteprima.welora.it';
$check('anteprima acceso', risorse_enabled());
unset($_SERVER['HTTP_X_FORWARDED_HOST']);
putenv('WEB_POSTS_ON_WWW=1');
$check('www acceso con WEB_POSTS_ON_WWW=1', risorse_enabled());
putenv('WEB_POSTS_ON_WWW');

// Testo, fonti, media.
$body = risorse_body($cin['body']);
$check('il testo è escapato', !str_contains($body, '<script>') && str_contains($body, '&lt;script&gt;'));
$check('sottotitoli ed elenchi', str_contains($body, '<h2>Dove</h2>') && str_contains($body, '<ul><li>All&#039;esterno</li><li>Negli annunci</li></ul>'));
$check('link https nel testo', str_contains($body, '<a href="https://bdsr.ministeroturismo.gov.it" rel="noopener nofollow" target="_blank">https://bdsr.ministeroturismo.gov.it</a>.'));
$media = risorse_media($cin);
$check('copertina e video', ($media['cover']['name'] ?? '') === 'copertina.jpg' && ($media['video']['seconds'] ?? 0) === 65);
$check('media assenti senza approvazione', risorse_media($post(1, 'x', '2027-01-01T00:00:00Z')) === []);
$check('durata ISO', risorse_duration(65) === 'PT1M5S' && risorse_duration(42) === 'PT42S');

// Pagina del post.
$base = (string) file_get_contents(dirname(__DIR__) . '/risorse.html');
[$header] = explode('<main id="main">', $base, 2);
$head = risorse_head($header, $cin);
$check('title', str_contains($head, '<title>Il CIN: cos’è &lt;e&gt; dove va — Welora</title>'));
$check('canonical', str_contains($head, '<link rel="canonical" href="https://www.welora.it/risorse/il-cin-cos-e">'));
$check('og:type article e og:image', str_contains($head, '<meta property="og:type" content="article">') && str_contains($head, '<meta property="og:image" content="https://www.welora.it/risorse/il-cin-cos-e/copertina.jpg">'));
$check('un solo og:url', substr_count($head, 'property="og:url"') === 1 && substr_count($head, 'og:title') === 1);
$check('twitter summary_large_image', str_contains($head, 'content="summary_large_image"'));
preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $head, $json);
$schemas = array_map(static fn (string $j): mixed => json_decode($j, true), $json[1]);
$article = array_values(array_filter($schemas, static fn ($s): bool => is_array($s) && ($s['@type'] ?? '') === 'Article'))[0] ?? [];
$check('Article con immagine', ($article['image'][0] ?? '') === 'https://www.welora.it/risorse/il-cin-cos-e/copertina.jpg' && ($article['datePublished'] ?? '') === '2027-01-12T09:00:00+01:00');
$check('VideoObject', ($article['video']['@type'] ?? '') === 'VideoObject' && ($article['video']['duration'] ?? '') === 'PT1M5S' && ($article['video']['contentUrl'] ?? '') === 'https://www.welora.it/risorse/il-cin-cos-e/video.mp4');
$check('BreadcrumbList e niente JSON-LD della pagina elenco', count($schemas) === 2 && !str_contains($head, 'CollectionPage'));
$check('JSON-LD senza «<» grezzi', !preg_match('~ld\+json">[^<]*<[^/]~', $head));

$main = risorse_post_main($cin, [$cin, $post(8, 'altro-cin', '2027-01-11T09:00:00+01:00', ['topic' => 'Adempimenti', 'title' => 'Altro sul CIN'])], dirname(__DIR__));
$check('titolo escapato', str_contains($main, '<h1>Il CIN: cos’è &lt;e&gt; dove va</h1>'));
$check('video del sito con poster', str_contains($main, '<video class="risorse-video"') && str_contains($main, 'src="/risorse/il-cin-cos-e/video.mp4?v=42"') && str_contains($main, 'poster="/risorse/il-cin-cos-e/copertina.jpg?v=42"'));
$check('nessun iframe dei social', !str_contains($main, '<iframe'));
$check('fonti con link solo https', str_contains($main, '<a href="https://bdsr.ministeroturismo.gov.it" rel="noopener nofollow" target="_blank">Ministero del Turismo</a>') && str_contains($main, '<li>D.L. 145/2023</li>') && !str_contains($main, 'javascript:'));
$check('data della verifica', str_contains($main, 'Fonti verificate il 10 gennaio 2027.'));
$check('link alla voce del manuale', str_contains($main, 'href="/manuale/#tariffe"'));
$check('voce del manuale che non c’è: indice', risorse_manual_link('voce-inesistente', dirname(__DIR__)) === '/manuale/');
$check('condividi', str_contains($main, 'https://wa.me/?text=') && str_contains($main, 'linkedin.com/sharing'));
$check('YouTube', str_contains($main, 'href="https://www.youtube.com/watch?v=abcDEF12345"'));
$check('post sullo stesso tema', str_contains($main, 'href="/risorse/altro-cin"'));

// Elenco e sitemap.
$list = risorse_list_sections([$cin, $post(5, 'tariffe', '2027-01-11T09:00:00+01:00')], '');
$check('elenco con ultima uscita e filtro per tema', str_contains($list, 'Ultime uscite') && str_contains($list, 'href="/risorse?tema=Adempimenti#archivio"') && str_contains($list, 'href="/risorse/tariffe"'));
$filtered = risorse_list_sections([$cin, $post(5, 'tariffe', '2027-01-11T09:00:00+01:00')], 'Software');
$check('filtro per tema', substr_count(explode('id="archivio"', $filtered)[1], '<article') === 1);
$check('sitemap', risorse_sitemap_rows([$cin]) === "  <url><loc>https://www.welora.it/risorse/il-cin-cos-e</loc><lastmod>2027-01-12</lastmod><priority>0.6</priority></url>\n");

// Tetto della cache dei media: escono prima i file usati meno di recente, mai quello appena scaricato.
$mediaDir = $cache . '/media-prova';
mkdir($mediaDir);
foreach (['vecchio' => 300, 'medio' => 200, 'nuovo' => 100] as $name => $age) {
    file_put_contents($mediaDir . '/' . $name, str_repeat('x', 1000));
    touch($mediaDir . '/' . $name, time() - $age);
}
risorse_prune_media($mediaDir, 2500, $mediaDir . '/vecchio');
$left = array_map('basename', glob($mediaDir . '/*') ?: []);
sort($left);
$check('tetto della cache dei media', $left === ['nuovo', 'vecchio']);
putenv('WEB_CACHE_MAX_MB=10');
$check('tetto minimo 50 MB', risorse_media_cap() === 50 * 1048576);
putenv('WEB_CACHE_MAX_MB');
$check('tetto di base 500 MB', risorse_media_cap() === 500 * 1048576);
array_map('unlink', glob($mediaDir . '/*') ?: []);
rmdir($mediaDir);

array_map('unlink', glob($cache . '/*') ?: []);
@rmdir($cache);
exit($fail);
