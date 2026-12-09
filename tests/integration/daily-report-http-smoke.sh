#!/bin/sh
set -eu

BASE_URL="${1:-http://127.0.0.1:18766}"
TOKEN="${2:?Pass the isolated admin token as the second argument}"
TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT HUP INT TERM

assert_code() {
  expected="$1"
  actual="$2"
  label="$3"
  if [ "$actual" != "$expected" ]; then
    echo "FAIL $label: expected HTTP $expected, got $actual" >&2
    exit 1
  fi
  echo "PASS $label: HTTP $actual"
}

code="$(curl --silent --show-error --output "$TMP_DIR/get-health" --write-out '%{http_code}' "$BASE_URL/health")"
assert_code 200 "$code" "GET /health"

code="$(curl --silent --show-error --request HEAD --output "$TMP_DIR/head-health" --write-out '%{http_code}' "$BASE_URL/health")"
assert_code 200 "$code" "HEAD /health"
if [ -s "$TMP_DIR/head-health" ]; then
  echo "FAIL HEAD /health returned a response body" >&2
  exit 1
fi
echo "PASS HEAD /health has no response body"

code="$(curl --silent --show-error --output "$TMP_DIR/status" --write-out '%{http_code}' "$BASE_URL/status")"
assert_code 200 "$code" "GET /status"

code="$(curl --silent --show-error --output "$TMP_DIR/admin-unauth" --write-out '%{http_code}' "$BASE_URL/admin")"
assert_code 401 "$code" "GET /admin without authentication"

code="$(curl --silent --show-error --output "$TMP_DIR/admin-auth" --write-out '%{http_code}' \
  --header "Authorization: Bearer $TOKEN" "$BASE_URL/admin")"
assert_code 200 "$code" "GET /admin with valid authentication"

code="$(curl --silent --show-error --output "$TMP_DIR/not-found" --write-out '%{http_code}' "$BASE_URL/__daily-report-smoke-not-found__")"
assert_code 404 "$code" "unknown route"
