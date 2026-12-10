#!/bin/sh
# Sites sharing one source with different ENV_FILE: nginx/apache emit APP_ENV_FILE only where set.
set -eu

ROOT="$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT INT TERM

mkdir -p "$TMP/examples" "$TMP/templates" "$TMP/ssl" "$TMP/apache" "$TMP/access"
cp "$ROOT/nginx/examples/server_example.txt" "$TMP/examples/"
cp "$ROOT/nginx/examples/server_ssl_example.txt" "$TMP/examples/"

write_env() {
    cat > "$TMP/env.json" <<EOF
{
  "SERVER_NAME1": {"APP_NAME": "a", "DOMAIN_NAME": "a.test", "SERVER_PATH": "/var/www/source/shared/public",
    "CONTAINER_PHP_VERSION": "php8.5_container", "ENV_FILE": "$1"},
  "SERVER_NAME2": {"APP_NAME": "b", "DOMAIN_NAME": "b.test", "SERVER_PATH": "/var/www/source/shared/public",
    "CONTAINER_PHP_VERSION": "php8.5_container"},
  "SERVER_NAME3": {"APP_NAME": "c", "DOMAIN_NAME": "c.test", "SERVER_PATH": "/var/www/source/shared/public",
    "CONTAINER_PHP_VERSION": "php8.5_container", "WEB_SERVER": "apache", "ENV_FILE": ".env.cum2"}
}
EOF
}

run_nginx() {
    ENV_JSON_FILE="$TMP/env.json" \
    NGINX_TEMPLATE_FILE="$TMP/examples/server_example.txt" \
    NGINX_SSL_TEMPLATE_FILE="$TMP/examples/server_ssl_example.txt" \
    NGINX_OUTPUT_DIR="$TMP/templates" \
    NGINX_SSL_DIR="$TMP/ssl" \
    NGINX_ACCESS_DIR="$TMP/access" \
    sh "$ROOT/scripts/nginx/auto-add-template.sh" 2>&1 || true
}

fail() {
    echo "FAIL: $1" >&2
    exit 1
}

write_env .env.cum1
run_nginx > "$TMP/run1.log"
a="$TMP/templates/a.template"
b="$TMP/templates/b.template"
grep -q 'fastcgi_param APP_ENV_FILE /var/www/source/shared/.env.cum1;' "$a" || fail "a gets APP_ENV_FILE"
echo "OK: a gets APP_ENV_FILE"
! grep -q APP_ENV_FILE "$b" || fail "b has no APP_ENV_FILE"
sed -e 's|${SERVER_NAME}|b.test|g' -e 's|${SERVER_PATH}|/var/www/source/shared/public|g' \
    -e 's|${CONTAINER_PHP_VERSION}|php8.5_container|g' -e 's|${APP_NAME}|b|g' \
    "$TMP/examples/server_example.txt" | grep -v "include $TMP/access/" > "$TMP/b.expected"
# access.sh adds its include on BusyBox sed only; ignore it (grep on both sides keeps newlines equal).
grep -v "include $TMP/access/" "$b" | cmp -s "$TMP/b.expected" - || fail "b identical to plain template"
echo "OK: b unchanged (no APP_ENV_FILE)"

write_env .env.cum3
run_nginx > "$TMP/run2.log"
grep -q 'fastcgi_param APP_ENV_FILE /var/www/source/shared/.env.cum3;' "$a" || fail "a regenerated on env change"
grep -q 'env(/var/www/source/shared/.env.cum1→/var/www/source/shared/.env.cum3)' "$TMP/run2.log" || fail "env reason logged"
echo "OK: a regenerated when ENV_FILE changes"

run_nginx > "$TMP/run3.log"
grep -q "Giữ template.*a.template" "$TMP/run3.log" || fail "a kept when unchanged"
grep -q "Giữ template.*b.template" "$TMP/run3.log" || fail "b kept when unchanged"
echo "OK: unchanged sites kept"

ENV_JSON_FILE="$TMP/env.json" APACHE_SITES_DIR="$TMP/apache" APACHE_SSL_DIR="$TMP/ssl" \
    sh "$ROOT/scripts/apache/generate-vhosts.sh" >/dev/null 2>&1 || true
grep -q 'SetEnv APP_ENV_FILE "/var/www/source/shared/.env.cum2"' "$TMP/apache/c.conf" || fail "apache SetEnv"
echo "OK: apache SetEnv APP_ENV_FILE"

# A custom template without SCRIPT_FILENAME cannot carry APP_ENV_FILE: keep it instead of rewriting every run.
grep -v SCRIPT_FILENAME "$ROOT/nginx/examples/server_example.txt" > "$TMP/examples/server_example.txt"
rm -f "$a"
run_nginx > "$TMP/run4.log"
run_nginx > "$TMP/run5.log"
grep -q "Giữ template.*a.template" "$TMP/run5.log" || fail "custom template kept"
grep -q "APP_ENV_FILE" "$TMP/run4.log" || fail "warns custom template lacks SCRIPT_FILENAME"
echo "OK: custom template without SCRIPT_FILENAME kept + warned"
