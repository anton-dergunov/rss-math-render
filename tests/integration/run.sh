#!/bin/sh
set -eu

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
COMPOSE="docker compose -p rss-math-render-test -f $SCRIPT_DIR/compose.yaml"

cleanup() {
  $COMPOSE down --volumes --remove-orphans >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

cleanup
$COMPOSE up --detach --build

attempt=0
until curl --fail --silent http://127.0.0.1:18080/ >/dev/null 2>&1; do
  attempt=$((attempt + 1))
  if [ "$attempt" -ge 60 ]; then
    $COMPOSE logs freshrss
    exit 1
  fi
  sleep 1
done

LOGIN=$(curl --fail --silent \
  --request POST \
  --data-urlencode 'Email=anton' \
  --data-urlencode 'Passwd=integration-api-password' \
  http://127.0.0.1:18080/api/greader.php/accounts/ClientLogin)
AUTH=$(printf '%s\n' "$LOGIN" | sed -n 's/^Auth=//p')
if [ -z "$AUTH" ]; then
  printf '%s\n' "$LOGIN"
  exit 1
fi

api_post() {
  curl --fail --silent \
    --request POST \
    --header "Authorization: GoogleLogin auth=$AUTH" \
    "$@"
}

api_get() {
  curl --fail --silent \
    --header "Authorization: GoogleLogin auth=$AUTH" \
    "$@"
}

# Ingest an item before the extension is enabled. The display hook must repair it.
api_post \
  --data-urlencode 'ac=subscribe' \
  --data-urlencode 's=feed/http://fixture:8080/feed.xml' \
  http://127.0.0.1:18080/api/greader.php/reader/api/0/subscription/edit >/dev/null
$COMPOSE exec -T freshrss php /math-render-test/enable-extension.php
# The integration harness changes user configuration through a separate CLI
# process. Restart the disposable web container so Apache cannot retain a stale
# configuration/opcache view; normal production activation happens in the UI.
$COMPOSE restart freshrss >/dev/null
attempt=0
until curl --fail --silent http://127.0.0.1:18080/ >/dev/null 2>&1; do
  attempt=$((attempt + 1))
  [ "$attempt" -lt 60 ] || exit 1
  sleep 1
done
LOGIN=$(curl --fail --silent \
  --request POST \
  --data-urlencode 'Email=anton' \
  --data-urlencode 'Passwd=integration-api-password' \
  http://127.0.0.1:18080/api/greader.php/accounts/ClientLogin)
AUTH=$(printf '%s\n' "$LOGIN" | sed -n 's/^Auth=//p')
api_get 'http://127.0.0.1:18080/api/greader.php/reader/api/0/stream/contents/feed/http%3A%2F%2Ffixture%3A8080%2Ffeed.xml?n=20' \
  | node "$SCRIPT_DIR/assert-response.mjs" rendered

# Ingest with the extension enabled, then prove MathML was persisted by querying
# while the renderer is offline.
api_post \
  --data-urlencode 'ac=subscribe' \
  --data-urlencode 's=feed/http://fixture:8080/stored.xml' \
  http://127.0.0.1:18080/api/greader.php/reader/api/0/subscription/edit >/dev/null
$COMPOSE stop renderer
api_get 'http://127.0.0.1:18080/api/greader.php/reader/api/0/stream/contents/feed/http%3A%2F%2Ffixture%3A8080%2Fstored.xml?n=20' \
  | node "$SCRIPT_DIR/assert-response.mjs" rendered

# Ingest during an outage. It must be visible TeX until a later display-hook retry.
api_post \
  --data-urlencode 'ac=subscribe' \
  --data-urlencode 's=feed/http://fixture:8080/outage.xml' \
  http://127.0.0.1:18080/api/greader.php/reader/api/0/subscription/edit >/dev/null
api_get 'http://127.0.0.1:18080/api/greader.php/reader/api/0/stream/contents/feed/http%3A%2F%2Ffixture%3A8080%2Foutage.xml?n=20' \
  | node "$SCRIPT_DIR/assert-response.mjs" fallback

$COMPOSE start renderer >/dev/null
attempt=0
until $COMPOSE exec -T renderer node -e "fetch('http://127.0.0.1:3000/healthz').then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))"; do
  attempt=$((attempt + 1))
  [ "$attempt" -lt 20 ] || exit 1
  sleep 1
done
api_get 'http://127.0.0.1:18080/api/greader.php/reader/api/0/stream/contents/feed/http%3A%2F%2Ffixture%3A8080%2Foutage.xml?n=20' \
  | node "$SCRIPT_DIR/assert-response.mjs" repaired

printf '%s\n' 'FreshRSS 1.29.1 integration tests passed.'
