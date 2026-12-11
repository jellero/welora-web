#!/usr/bin/env bash
# Rilascio automatico del sito www.welora.it (docs/PRODUZIONE.md).
# Lo lancia il timer welora-web-release ogni 5 minuti, come root.
#
# Se main di jellero/welora-web è cambiato e i suoi controlli su GitHub sono
# verdi, scarica la nuova versione in /opt/welora/web/releases/<commit>,
# sposta il collegamento current, prova le pagine principali e, se una non
# risponde, torna alla versione di prima da solo.
set -euo pipefail

BASE="${WEB_BASE:-/opt/welora/web}"
REPO_URL="${WEB_REPO_URL:-https://github.com/jellero/welora-web.git}"
API="${WEB_API:-https://api.github.com/repos/jellero/welora-web}"
STATE_DIR="${WEB_STATE_DIR:-/var/lib/welora-web-release}"
DISABLED="${WEB_DISABLED_FILE:-/etc/welora/web-release.disabled}"
KEEP="${WEB_KEEP_RELEASES:-5}"
PAGES="/ /risorse /prodotto /contatti /privacy /academy/ /guide/ /manuale/"

mkdir -p "$STATE_DIR" "$BASE/releases"
chmod 755 "$BASE" "$BASE/releases"   # Apache nel contenitore legge come www-data
exec 9>"$STATE_DIR/lock"
if ! flock -n 9; then
    echo "WEB_RELEASE_BUSY"
    exit 0
fi

state() { # esito commit nota
    printf '{"time":"%s","result":"%s","commit":"%s","note":"%s"}\n' \
        "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1" "${2:-}" "${3:-}" > "$STATE_DIR/last.json.tmp"
    mv "$STATE_DIR/last.json.tmp" "$STATE_DIR/last.json"
    echo "$1 ${2:-} ${3:-}"
}

if [ -e "$DISABLED" ]; then
    state WEB_RELEASE_DISABLED
    exit 0
fi

GIT="git --git-dir=$BASE/repo.git"
if [ ! -d "$BASE/repo.git" ]; then
    # Solo main: niente rami delle PR.
    git clone --quiet --bare --single-branch --branch main "$REPO_URL" "$BASE/repo.git"
fi
$GIT fetch --quiet origin +refs/heads/main:refs/heads/main
target="$($GIT rev-parse refs/heads/main)"

current=""
if [ -L "$BASE/current" ]; then
    current="$(basename "$(readlink "$BASE/current")")"
fi

if [ "$current" = "$target" ]; then
    state WEB_RELEASE_UP_TO_DATE "$target"
    exit 0
fi
if grep -qx "$target" "$STATE_DIR/failed" 2>/dev/null; then
    state WEB_RELEASE_FAILED_BEFORE "$target" "serve un main più nuovo"
    exit 0
fi
if [ -n "$current" ] && ! $GIT merge-base --is-ancestor "$current" "$target"; then
    state WEB_RELEASE_NOT_FAST_FORWARD "$target" "in produzione c'è $current"
    exit 0
fi

# Controlli di GitHub sul commit: tutti finiti e nessuno rosso.
checks="$(curl -fsS --max-time 20 -H 'Accept: application/vnd.github+json' "$API/commits/$target/check-runs?per_page=100" || true)"
total="$(printf '%s' "$checks" | grep -o '"total_count": *[0-9]*' | grep -o '[0-9]*$' || echo 0)"
if [ -z "$checks" ] || [ "${total:-0}" -eq 0 ]; then
    state WEB_RELEASE_WAITING_CHECKS "$target" "controlli non ancora visibili"
    exit 0
fi
if printf '%s' "$checks" | grep -o '"status": *"[a-z_]*"' | grep -vq '"completed"'; then
    state WEB_RELEASE_WAITING_CHECKS "$target" "controlli in corso"
    exit 0
fi
if printf '%s' "$checks" | grep -o '"conclusion": *"[a-z_]*"' | grep -Evq '"(success|skipped|neutral)"'; then
    state WEB_RELEASE_CHECKS_RED "$target"
    echo "$target" >> "$STATE_DIR/failed"
    exit 0
fi

# Nuova versione accanto a quelle vecchie.
dir="$BASE/releases/$target"
if [ ! -d "$dir" ]; then
    tmp="$BASE/releases/.tmp-$target"
    rm -rf "$tmp"
    mkdir -p "$tmp"
    $GIT archive "$target" | tar -x -C "$tmp"
    mv "$tmp" "$dir"
fi

switch_to() { # commit [commit da cui si arriva]
    ln -sfn "releases/$1" "$BASE/current.new"
    mv -T "$BASE/current.new" "$BASE/current"
    # Il sito è montato in sola lettura: per pagine, CSS e PHP basta spostare
    # current. Docker lavora solo se cambia il contenitore (ops/web) o se non
    # sta girando.
    local running
    running="$(docker compose -f "$BASE/current/ops/web/compose.yml" ps -q --status running web 2>/dev/null || true)"
    if [ -n "$running" ] && [ -n "${2:-}" ] && $GIT diff --quiet "$2" "$1" -- ops/web; then
        return 0
    fi
    docker compose -f "$BASE/current/ops/web/compose.yml" up -d --build --quiet-pull >/dev/null
}

healthy() {
    local container code path i
    for i in $(seq 1 15); do
        container="$(docker compose -f "$BASE/current/ops/web/compose.yml" ps -q web 2>/dev/null || true)"
        if [ -n "$container" ] && docker exec "$container" curl -fsS -o /dev/null -H 'Host: www.welora.it' http://localhost/ 2>/dev/null; then
            break
        fi
        sleep 2
    done
    [ -n "$container" ] || return 1
    for path in $PAGES; do
        code="$(docker exec "$container" curl -s -o /dev/null -w '%{http_code}' -H 'Host: www.welora.it' "http://localhost$path" || echo 000)"
        if [ "$code" != "200" ]; then
            echo "pagina $path: $code" >&2
            return 1
        fi
    done
    docker exec "$container" curl -fsS -H 'Host: www.welora.it' http://localhost/ | grep -q 'Welora'
}

switch_to "$target" "$current"
if healthy; then
    state WEB_RELEASE_OK "$target" "prima: ${current:-nessuna}"
else
    echo "$target" >> "$STATE_DIR/failed"
    if [ -n "$current" ] && [ -d "$BASE/releases/$current" ]; then
        switch_to "$current" "$target"
        state WEB_RELEASE_FAILED "$target" "tornato a $current"
    else
        state WEB_RELEASE_FAILED "$target" "nessuna versione precedente"
    fi
    exit 1
fi

# Tiene solo le ultime versioni.
ls -1t "$BASE/releases" | grep -E '^[0-9a-f]{40}$' | tail -n "+$((KEEP + 1))" | while read -r old; do
    [ "$old" = "$target" ] || rm -rf "${BASE:?}/releases/$old"
done
