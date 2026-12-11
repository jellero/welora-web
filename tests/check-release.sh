#!/usr/bin/env bash
# Prova ops/web/web-release.sh dall'inizio alla fine, con un repository e
# dei controlli GitHub finti: primo rilascio, nessun cambio, controlli rossi,
# versione rotta con ritorno indietro, disattivazione.
set -euo pipefail
cd "$(dirname "$0")/.."
src="$(pwd)"
work="$(mktemp -d)"
chmod 755 "$work"
script="$src/ops/web/web-release.sh"

git init -q -b main "$work/origin"
git -C "$work/origin" config user.email ci@example.invalid
git -C "$work/origin" config user.name ci
git archive HEAD | tar -x -C "$work/origin"
git -C "$work/origin" add -A
git -C "$work/origin" commit -qm "versione 1"

mkdir -p "$work/api"
checks() { # commit esito
    mkdir -p "$work/api/commits/$1"
    printf '{"total_count": 1, "check_runs": [{"status": "completed", "conclusion": "%s"}]}' "$2" > "$work/api/commits/$1/check-runs"
}
(cd "$work/api" && exec python3 -m http.server 18765 >/dev/null 2>&1) &
server=$!
docker network inspect welora_edge >/dev/null 2>&1 || docker network create welora_edge >/dev/null
cleanup() {
    kill "$server" 2>/dev/null || true
    [ -L "$work/base/current" ] && docker compose -f "$work/base/current/ops/web/compose.yml" down >/dev/null 2>&1 || true
}
trap cleanup EXIT
sleep 1

export WEB_BASE="$work/base" WEB_ROOT="$work/base" WEB_REPO_URL="$work/origin" \
    WEB_API="http://127.0.0.1:18765" WEB_STATE_DIR="$work/state" WEB_DISABLED_FILE="$work/disabled"
run() { bash "$script" 2>&1 | tail -1 | cut -d' ' -f1; }
current() { basename "$(readlink "$work/base/current")"; }
fail=0
expect() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "NO   $1: atteso $2, ottenuto $3"; fail=1; fi; }

v1="$(git -C "$work/origin" rev-parse HEAD)"
expect "senza controlli si aspetta" WEB_RELEASE_WAITING_CHECKS "$(run)"
checks "$v1" success
expect "primo rilascio" WEB_RELEASE_OK "$(run)"
expect "current sulla versione 1" "$v1" "$(current)"
cid() { docker compose -f "$work/base/current/ops/web/compose.yml" ps -q web; }
first_container="$(cid)"
expect "niente di nuovo" WEB_RELEASE_UP_TO_DATE "$(run)"

echo "<!-- v2 -->" >> "$work/origin/privacy.html"
git -C "$work/origin" commit -qam "versione 2 con controlli rossi"
v2="$(git -C "$work/origin" rev-parse HEAD)"
checks "$v2" failure
expect "controlli rossi: non esce" WEB_RELEASE_CHECKS_RED "$(run)"
expect "resta la versione 1" "$v1" "$(current)"

git -C "$work/origin" rm -q index.html
git -C "$work/origin" commit -qm "versione 3 rotta"
v3="$(git -C "$work/origin" rev-parse HEAD)"
checks "$v3" success
expect "versione rotta: torna indietro" WEB_RELEASE_FAILED "$(run)"
expect "di nuovo la versione 1" "$v1" "$(current)"
expect "non ritenta la versione rotta" WEB_RELEASE_FAILED_BEFORE "$(run)"

git -C "$work/origin" revert --no-edit HEAD >/dev/null
v4="$(git -C "$work/origin" rev-parse HEAD)"
checks "$v4" success
touch "$work/disabled"
expect "spento con il file" WEB_RELEASE_DISABLED "$(run)"
rm "$work/disabled"
expect "versione corretta" WEB_RELEASE_OK "$(run)"
expect "current sulla versione 4" "$v4" "$(current)"
expect "solo pagine cambiate: contenitore non riavviato" "$first_container" "$(cid)"

exit "$fail"
