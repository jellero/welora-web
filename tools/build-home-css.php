<?php
// Unisce gli 8 fogli di stile della home in home-bundle.css (stesso ordine della cascata).
// Uso: php tools/build-home-css.php        -> riscrive home-bundle.css
//      php tools/build-home-css.php --check -> esce con 1 se home-bundle.css non è aggiornato
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
$parts = ['styles.css', 'blue-theme.css', 'consent.css', 'home-enhancements.css', 'nav-flat.css', 'calm.css', 'home.css', 'footer.css'];
$out = "/* File generato da tools/build-home-css.php: non modificarlo a mano. */\n";
foreach ($parts as $p) {
    $css = file_get_contents("$root/$p");
    if ($css === false) { fwrite(STDERR, "Manca $p\n"); exit(1); }
    $out .= "\n/* ---- $p ---- */\n" . rtrim(str_replace("\r\n", "\n", $css)) . "\n";
}
$target = "$root/home-bundle.css";
if (in_array('--check', $argv, true)) {
    $cur = @file_get_contents($target);
    if ($cur === false || str_replace("\r\n", "\n", $cur) !== $out) { fwrite(STDERR, "home-bundle.css non aggiornato: esegui php tools/build-home-css.php\n"); exit(1); }
    echo "home-bundle.css aggiornato\n"; exit(0);
}
file_put_contents($target, $out);
echo "Scritto home-bundle.css (" . strlen($out) . " byte)\n";
