#!/usr/bin/env bash
#
# Uji endpoint HTTP abot.
#
# Pakai server yang sudah berjalan:
#   php -S localhost:8080
#   ./tests/http.sh http://localhost:8080
#
# Disarankan pakai salinan data.json supaya data asli tidak berubah:
#   cp data.json /tmp/abot-data.json
#   ABOT_DATA_FILE=/tmp/abot-data.json ABOT_STORAGE_DIR=/tmp/abot-logs php -S localhost:8080
#
set -u

BASE_URL="${1:-http://localhost:8080}"
API_KEY="${ABOT_API_KEY:-qna-st407}"
ADMIN_KEY="${ABOT_ADMIN_KEY:-qna-st407-admin}"

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT

PASS=0
FAIL=0
CODE=""
BODY=""

check() {
  local name="$1"
  local condition="$2"
  local detail="${3:-}"

  if [ "$condition" = "0" ]; then
    PASS=$((PASS + 1))
    echo "[PASS] $name"
  else
    FAIL=$((FAIL + 1))
    echo "[FAIL] $name ${detail}"
  fi
}

request() {
  local method="$1"
  local url="$2"
  shift 2

  CODE="$(curl -sS -o "$TMP_DIR/body" -w '%{http_code}' -X "$method" "$@" "$url")"
  BODY="$(cat "$TMP_DIR/body")"
}

json() {
  printf '%s' "$BODY" | jq -r "$1" 2>/dev/null
}

echo "Menguji $BASE_URL"

# 1. Health (publik)
request GET "$BASE_URL/index.php?action=health"
check "health -> 200" "$([ "$CODE" = "200" ] && echo 0 || echo 1)" "code=$CODE"
check "health status OK" "$([ "$(json '.status')" = "OK" ] && echo 0 || echo 1)" "$BODY"

# 2. Chat GET
request GET "$BASE_URL/index.php?key=$API_KEY&input=halo"
check "chat GET -> 200" "$([ "$CODE" = "200" ] && echo 0 || echo 1)" "code=$CODE"
check "chat GET matched halo" "$([ "$(json '.matched')" = "halo" ] && echo 0 || echo 1)" "$BODY"
check "chat GET punya response" "$([ -n "$(json '.response')" ] && [ "$(json '.response')" != "null" ] && echo 0 || echo 1)" "$BODY"

# 3. Chat POST JSON + header key
request POST "$BASE_URL/index.php" \
  -H "Content-Type: application/json" \
  -H "X-API-Key: $API_KEY" \
  --data '{"input":"apa kabar"}'
check "chat POST JSON -> 200" "$([ "$CODE" = "200" ] && echo 0 || echo 1)" "code=$CODE"
check "chat POST JSON dapat jawaban" "$([ "$(json '.fallback')" = "false" ] && echo 0 || echo 1)" "$BODY"

# 4. Fallback
request GET "$BASE_URL/index.php?key=$API_KEY&input=zzzqqqwww"
check "fallback -> 200" "$([ "$CODE" = "200" ] && echo 0 || echo 1)" "code=$CODE"
check "fallback bernilai true" "$([ "$(json '.fallback')" = "true" ] && echo 0 || echo 1)" "$BODY"

# 5. Error: parameter kurang
request GET "$BASE_URL/index.php?input=halo"
check "tanpa key -> 400" "$([ "$CODE" = "400" ] && echo 0 || echo 1)" "code=$CODE"

# 6. Error: key salah
request GET "$BASE_URL/index.php?key=salah&input=halo"
check "key salah -> 401" "$([ "$CODE" = "401" ] && echo 0 || echo 1)" "code=$CODE"

# 7. Error: input kosong
request GET "$BASE_URL/index.php?key=$API_KEY&input=%20%20"
check "input kosong -> 400" "$([ "$CODE" = "400" ] && echo 0 || echo 1)" "code=$CODE"

# 8. Error: method tidak didukung
request PUT "$BASE_URL/index.php?key=$API_KEY&input=halo"
check "method PUT -> 405" "$([ "$CODE" = "405" ] && echo 0 || echo 1)" "code=$CODE"

# 9. OPTIONS preflight
request OPTIONS "$BASE_URL/index.php"
check "OPTIONS -> 204" "$([ "$CODE" = "204" ] && echo 0 || echo 1)" "code=$CODE"

# 10. JSON rusak
request POST "$BASE_URL/index.php" \
  -H "Content-Type: application/json" \
  --data '{bukan-json'
check "JSON rusak -> 400" "$([ "$CODE" = "400" ] && echo 0 || echo 1)" "code=$CODE"

# 11. Stats
request GET "$BASE_URL/index.php?action=stats&key=$API_KEY"
check "stats -> 200" "$([ "$CODE" = "200" ] && echo 0 || echo 1)" "code=$CODE"
check "stats punya total_requests" "$([ "$(json '.stats.total_requests')" != "null" ] && echo 0 || echo 1)" "$BODY"

# 12. Teach tanpa admin key
request POST "$BASE_URL/index.php?action=teach" \
  -H "Content-Type: application/json" \
  -H "X-API-Key: $API_KEY" \
  --data '{"input":"tes otomatis","response":"ok"}'
check "teach tanpa admin key -> 401" "$([ "$CODE" = "401" ] && echo 0 || echo 1)" "code=$CODE"

# 13. Teach dengan admin key
UNIQUE_INPUT="uji otomatis $(date +%s)"
request POST "$BASE_URL/index.php?action=teach" \
  -H "Content-Type: application/json" \
  -H "X-Admin-Key: $ADMIN_KEY" \
  --data "{\"input\":\"$UNIQUE_INPUT\",\"response\":[\"Jawaban uji otomatis.\"],\"keywords\":[\"tes otomatis\"]}"
check "teach -> 200" "$([ "$CODE" = "200" ] && echo 0 || echo 1)" "code=$CODE"
check "teach status OK" "$([ "$(json '.status')" = "OK" ] && echo 0 || echo 1)" "$BODY"

# 14. Entri hasil teach bisa dipakai
request POST "$BASE_URL/index.php" \
  -H "Content-Type: application/json" \
  -H "X-API-Key: $API_KEY" \
  --data "{\"input\":\"$UNIQUE_INPUT\"}"
check "chat entri baru -> 200" "$([ "$CODE" = "200" ] && echo 0 || echo 1)" "code=$CODE"
check "chat entri baru cocok" "$([ "$(json '.matched')" = "$UNIQUE_INPUT" ] && echo 0 || echo 1)" "$BODY"

# 15. Stats bertambah
request GET "$BASE_URL/index.php?action=stats&key=$API_KEY"
check "teach_count bertambah" "$([ "$(json '.stats.teach_count')" -ge 1 ] && echo 0 || echo 1)" "$BODY"

echo
echo "Hasil: $PASS lulus, $FAIL gagal."
exit $([ "$FAIL" -eq 0 ] && echo 0 || echo 1)
