<?php
declare(strict_types=1);

// Controlla che i link interni delle pagine HTML portino a un file vero.
// Uso: php tests/check-links.php  (dalla cartella del sito)

$root = dirname(__DIR__);
$files = array_merge(glob($root . '/*.html') ?: [], glob($root . '/*/*.html') ?: []);
$broken = [];

$exists = static function (string $path) use ($root): bool {
    $path = rtrim($path, '/');
    if ($path === '') {
        return is_file($root . '/index.html');
    }
    foreach (['', '.html', '/index.html', '/index.php'] as $suffix) {
        if (is_file($root . $path . $suffix)) {
            return true;
        }
    }
    // Pagine fatte da PHP con le regole di .htaccess.
    return (bool) preg_match('#^/(risorse|academy|guide|sitemap\.xml)(/|$)#', $path);
};

foreach ($files as $file) {
    $html = (string) file_get_contents($file);
    preg_match_all('/\s(?:href|src)="([^"]+)"/i', $html, $matches);
    foreach ($matches[1] as $link) {
        if (!str_starts_with($link, '/') || str_starts_with($link, '//')) {
            continue; // esterni, ancore, mailto, relativi
        }
        $path = (string) parse_url($link, PHP_URL_PATH);
        if (!$exists(rawurldecode($path))) {
            $broken[] = substr($file, strlen($root)) . ' → ' . $link;
        }
    }
}

if ($broken !== []) {
    echo "Link interni rotti:\n  " . implode("\n  ", array_unique($broken)) . "\n";
    exit(1);
}
echo 'Link interni: tutti validi (' . count($files) . " pagine)\n";
