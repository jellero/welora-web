#!/usr/bin/env bash
# Prova il contenitore del sito con la stessa compose.yml della produzione.
# Uso (CI): tests/check-site.sh   — serve Docker con compose v2.
set -euo pipefail
cd "$(dirname "$0")/.."

root="$(mktemp -d)"
chmod 755 "$root"   # Apache (www-data) deve poter entrare, come in /opt/welora/web
cache="$(mktemp -d)"
chmod 777 "$cache"   # cache di /risorse, scritta da www-data come /opt/welora/web-cache
export WEB_CACHE="$cache"
sha="$(git rev-parse HEAD)"
mkdir -p "$root/releases/$sha"
git archive HEAD | tar -x -C "$root/releases/$sha"
ln -s "releases/$sha" "$root/current"

docker network inspect welora_edge >/dev/null 2>&1 || docker network create welora_edge >/dev/null
export WEB_ROOT="$root"
compose=(docker compose -f "$root/current/ops/web/compose.yml")
"${compose[@]}" up -d --build --quiet-pull
trap '"${compose[@]}" logs --no-color | tail -50; "${compose[@]}" down -v >/dev/null 2>&1 || true' EXIT
container="$("${compose[@]}" ps -q web)"

get() { # host percorso [opzioni curl]
    local host="$1" path="$2"; shift 2
    docker exec "$container" curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -H "Host: $host" "$@" "http://localhost$path"
}

for i in $(seq 1 30); do
    [ "$(get www.welora.it / | cut -d' ' -f1)" = "200" ] && break
    sleep 1
done

fail=0
expect() { # descrizione atteso ottenuto
    if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "NO   $1: atteso «$2», ottenuto «$3»"; fail=1; fi
}

# Pagine principali e tutte le pagine .html del sito, con l'indirizzo pulito.
pages="/ /risorse /academy/ /guide/ /manuale/"
for f in *.html guide/*.html en/*.html de/*.html; do
    case "$f" in en/index.html|de/index.html) pages="$pages /${f%index.html}"; continue ;; esac
    case "$f" in index.html) continue ;; esac
    pages="$pages /${f%.html}"
done
for p in $pages; do
    expect "pagina $p" "200" "$(get www.welora.it "$p" | cut -d' ' -f1)"
done
expect "sitemap" "200" "$(get www.welora.it /sitemap.xml | cut -d' ' -f1)"
expect "robots" "200" "$(get www.welora.it /robots.txt | cut -d' ' -f1)"

# Rimandi delle regole .htaccess.
expect "welora.it va su www" "301 https://www.welora.it/prodotto" "$(get welora.it /prodotto)"
expect "/index.html va su /" "301 https://www.welora.it/" "$(get www.welora.it /index.html)"
expect "/prodotto.html va su /prodotto" "301 https://www.welora.it/prodotto" "$(get www.welora.it /prodotto.html)"

# File del repository che non devono uscire.
for p in /README.md /docs/marketing/firma-email.html /docs/marketing/marchio.md /.git/config /ops/web/compose.yml /ops/web/web-release.sh /tests/editorial-smoke.php /private/editorial-config.example.php /.github/workflows/sito.yml /EDITORIAL.md; do
    code="$(get www.welora.it "$p" | cut -d' ' -f1)"
    case "$code" in 403|404) echo "ok   nascosto $p ($code)" ;; *) echo "NO   $p visibile ($code)"; fail=1 ;; esac
done

# PHP funziona: il modulo contatti rifiuta una richiesta vuota.
code="$(get www.welora.it /contact-general.php -X POST -d 'x=1' | cut -d' ' -f1)"
# Il modulo rimanda (303) i browser senza JavaScript, risponde 422 a chi chiede JSON: tutti e due vogliono dire PHP attivo.
case "$code" in 303|422) echo "ok   modulo contatti risponde ($code)" ;; *) echo "NO   modulo contatti: $code"; fail=1 ;; esac

# Newsletter e disiscrizione: pagine con il pulsante, niente admin qui (risponde «non riuscito»).
token=0123456789abcdef0123456789abcdef0123456789abcdef
expect "/newsletter" "200" "$(get www.welora.it /newsletter | cut -d' ' -f1)"
expect "/newsletter iscrizione incompleta" "422" "$(get www.welora.it /newsletter -X POST -d 'email=x' | cut -d' ' -f1)"
expect "conferma senza token" "404" "$(get www.welora.it /newsletter/conferma | cut -d' ' -f1)"
expect "conferma: pagina con il pulsante" "200" "$(get www.welora.it "/newsletter/conferma?t=$token" | cut -d' ' -f1)"
expect "disiscrizione senza token" "404" "$(get www.welora.it /disiscrizione | cut -d' ' -f1)"
expect "disiscrizione: pagina con il pulsante" "200" "$(get www.welora.it "/disiscrizione?t=$token" | cut -d' ' -f1)"
expect "disiscrizione dal programma di posta senza admin" "503" "$(get www.welora.it "/disiscrizione?t=$token" -X POST -d 'List-Unsubscribe=One-Click' | cut -d' ' -f1)"
code="$(get www.welora.it /lib/newsletter.php | cut -d' ' -f1)"
case "$code" in 403|404) echo "ok   nascosto /lib/newsletter.php ($code)" ;; *) echo "NO   /lib/newsletter.php visibile ($code)"; fail=1 ;; esac

# Backoffice editoriale spento senza configurazione.
code="$(get www.welora.it /editorial-admin.php | cut -d' ' -f1)"
case "$code" in 401|503) echo "ok   backoffice editoriale chiuso ($code)" ;; *) echo "NO   backoffice editoriale: $code"; fail=1 ;; esac

# /risorse senza admin (qui non c'è): resta la pagina fissa, i post rispondono 404, anche sull'anteprima.
anteprima=(-H 'X-Forwarded-Host: anteprima.welora.it')
expect "/risorse sull'anteprima senza admin" "200" "$(get www.welora.it /risorse "${anteprima[@]}" | cut -d' ' -f1)"
expect "/risorse/ con la barra" "200" "$(get www.welora.it /risorse/ | cut -d' ' -f1)"
expect "post su www spento" "404" "$(get www.welora.it /risorse/un-post | cut -d' ' -f1)"
expect "post sconosciuto sull'anteprima" "404" "$(get www.welora.it /risorse/un-post "${anteprima[@]}" | cut -d' ' -f1)"
expect "video sconosciuto" "404" "$(get www.welora.it /risorse/un-post/video.mp4 "${anteprima[@]}" | cut -d' ' -f1)"
expect "sitemap sull'anteprima" "200" "$(get www.welora.it /sitemap.xml "${anteprima[@]}" | cut -d' ' -f1)"
body="$(docker exec "$container" curl -s -H 'Host: www.welora.it' http://localhost/risorse)"
case "$body" in *"Tre percorsi, un solo punto di riferimento."*) echo "ok   /risorse mostra la pagina fissa" ;; *) echo "NO   /risorse senza la pagina fissa"; fail=1 ;; esac
case "$body" in *"data-newsletter-form"*) echo "ok   /risorse con il riquadro della newsletter" ;; *) echo "NO   /risorse senza newsletter"; fail=1 ;; esac
sitemap="$(docker exec "$container" curl -s -H 'Host: www.welora.it' http://localhost/sitemap.xml)"
case "$sitemap" in *"<loc>https://www.welora.it/</loc>"*"</urlset>"*) echo "ok   sitemap completa" ;; *) echo "NO   sitemap"; fail=1 ;; esac

exit "$fail"
