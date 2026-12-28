#!/bin/bash
# Starts nginx with the shipped configuration (HTTP and HTTPS variants), sends
# requests that carry fake credentials, and checks that none is logged while
# method, route and status still are. Needs Docker; touches no other container.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TMP="$(mktemp -d)"
NAME="shipyard-log-test-$$"
trap 'docker rm -f "$NAME" >/dev/null 2>&1; docker network rm "$NAME" >/dev/null 2>&1; rm -rf "$TMP"' EXIT
docker network create "$NAME" >/dev/null

SECRET="FAKECREDENTIAL"
FAILED=0

run_variant() {
    local variant="$1" config="$2" scheme="$3"
    docker rm -f "$NAME" >/dev/null 2>&1 || true
    docker run -d --name "$NAME" --network "$NAME" \
        -v "$config:/etc/nginx/conf.d/default.conf:ro" \
        -v "$ROOT/docker/nginx/shipyard-app.conf:/etc/nginx/snippets/shipyard-app.conf:ro" \
        -v "$ROOT/docker/nginx/log-format.conf:/etc/nginx/conf.d/00-shipyard-log-format.conf:ro" \
        -v "$ROOT/docker/nginx/access-log.conf:/etc/nginx/snippets/shipyard-access-log.conf:ro" \
        -v "$TMP/certs:/etc/letsencrypt/live/panel.test:ro" \
        nginx:alpine sh -c 'rm -f /var/log/nginx/access.log; exec nginx -g "daemon off;"' >/dev/null
    for _ in $(seq 50); do docker exec "$NAME" curl -ks -o /dev/null "$scheme://localhost/health" && break; sleep 0.1; done

    request() { docker exec "$NAME" curl -ks -o /dev/null "$@" || true; }
    request "$scheme://localhost/api/invitations/$SECRET"
    request -X POST "$scheme://localhost/api/invitations/$SECRET/accept?x=$SECRET"
    request "$scheme://localhost//api//invitations/$SECRET"
    request "$scheme://localhost/app/invitations/accept?token=$SECRET"
    request -X POST "$scheme://localhost/api/webhook/7?token=$SECRET"
    request "$scheme://localhost/api/terminal-sessions/3/stream?ticket=$SECRET"
    request "$scheme://localhost/api/deployments/3/stream?ticket=$SECRET"
    request -e "$scheme://localhost/app/invitations/accept?token=$SECRET" "$scheme://localhost/app/assets/a.js"
    request -e "$scheme://localhost/api/invitations/$SECRET" "$scheme://localhost/api/servers"
    # Always over plain HTTP: the HTTPS variant logs this one before redirecting.
    request "http://localhost/app/invitations/accept?token=$SECRET"

    local log
    log="$(docker exec "$NAME" cat /var/log/nginx/access.log)"
    echo "--- $variant"; echo "$log"

    if grep -q "$SECRET" <<<"$log"; then echo "FAIL ($variant): a credential was logged"; FAILED=1; fi
    for expected in \
        '"GET /api/invitations/\[redacted\] HTTP/[0-9.]+" [0-9]{3} ' \
        '"POST /api/invitations/\[redacted\]/accept HTTP/[0-9.]+" [0-9]{3} ' \
        '"POST /api/webhook/7 HTTP/[0-9.]+" [0-9]{3} ' \
        '"GET /api/terminal-sessions/3/stream HTTP/[0-9.]+" [0-9]{3} ' \
        '"GET /app/invitations/accept HTTP/[0-9.]+" [0-9]{3} ' \
        "\"GET /api/servers HTTP/[0-9.]+\" [0-9]{3} .*\"$scheme://localhost/api/invitations/\[redacted\]\""; do
        grep -qE "$expected" <<<"$log" || { echo "FAIL ($variant): missing $expected"; FAILED=1; }
    done
}

mkdir -p "$TMP/certs"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=panel.test" \
    -keyout "$TMP/certs/privkey.pem" -out "$TMP/certs/fullchain.pem" 2>/dev/null
sed "s/{{DOMAIN}}/panel.test/g" "$ROOT/docker/nginx/templates/https.conf.template" > "$TMP/https.conf"

run_variant "HTTP" "$ROOT/docker/nginx/default.conf" http
run_variant "HTTPS" "$TMP/https.conf" https

[ "$FAILED" -eq 0 ] && echo "OK: no credential in the access log"
exit "$FAILED"
