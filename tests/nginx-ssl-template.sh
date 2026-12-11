#!/bin/sh
set -eu

ROOT="$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT INT TERM

mkdir -p "$TMP/examples" "$TMP/templates" "$TMP/ssl/ssl-app" "$TMP/ssl/http-only"
cp "$ROOT/nginx/examples/server_example.txt" "$TMP/examples/"
cp "$ROOT/nginx/examples/server_ssl_example.txt" "$TMP/examples/"

cat > "$TMP/env.json" <<'EOF'
{
  "SERVER_NAME1": {
    "APP_NAME": "ssl-app",
    "DOMAIN_NAME": "ssl-app.test",
    "SERVER_PATH": "/var/www/source/ssl-app/public",
    "CONTAINER_PHP_VERSION": "php8.5_container",
    "ENABLED": true,
    "SSL_ENABLED": true,
    "SSL_MODE": "generated"
  },
  "SERVER_NAME2": {
    "APP_NAME": "http-only",
    "DOMAIN_NAME": "http-only.test",
    "SERVER_PATH": "/var/www/source/http-only/public",
    "CONTAINER_PHP_VERSION": "php8.5_container",
    "ENABLED": true,
    "SSL_ENABLED": false
  },
  "SERVER_NAME3": {
    "APP_NAME": "ssl-missing",
    "DOMAIN_NAME": "ssl-missing.test",
    "SERVER_PATH": "/var/www/source/ssl-missing/public",
    "CONTAINER_PHP_VERSION": "php8.5_container",
    "ENABLED": true,
    "SSL_ENABLED": true
  }
}
EOF

printf 'dummy-cert\n' > "$TMP/ssl/ssl-app/cert.pem"
printf 'dummy-key\n' > "$TMP/ssl/ssl-app/key.pem"

ENV_JSON_FILE="$TMP/env.json" \
NGINX_TEMPLATE_FILE="$TMP/examples/server_example.txt" \
NGINX_SSL_TEMPLATE_FILE="$TMP/examples/server_ssl_example.txt" \
NGINX_OUTPUT_DIR="$TMP/templates" \
NGINX_SSL_DIR="$TMP/ssl" \
sh "$ROOT/scripts/nginx/auto-add-template.sh"

ssl_out="$TMP/templates/ssl-app.template"
http_out="$TMP/templates/http-only.template"
missing_out="$TMP/templates/ssl-missing.template"

fail() {
    echo "FAIL: $1" >&2
    exit 1
}

grep -q 'listen 80' "$ssl_out" || fail "ssl-app missing listen 80"
grep -q 'listen 443 ssl' "$ssl_out" || fail "ssl-app missing listen 443"
grep -q 'ssl-app.test' "$ssl_out" || fail "ssl-app missing domain"
grep -q "$TMP/ssl/ssl-app/cert.pem" "$ssl_out" || fail "ssl-app missing cert path"

grep -q 'listen 80' "$http_out" || fail "http-only missing listen 80"
if grep -q 'listen 443' "$http_out"; then
    fail "http-only should not listen 443"
fi

grep -q 'listen 80' "$missing_out" || fail "ssl-missing missing listen 80"
if grep -q 'listen 443' "$missing_out"; then
    fail "ssl-missing without files should not listen 443"
fi

echo "OK: nginx ssl template generation"

# Certs live next to env.json (same layout as /var/host-project), without NGINX_SSL_DIR.
PROJ="$(mktemp -d)"
trap 'rm -rf "$TMP" "$PROJ"' EXIT INT TERM
mkdir -p "$PROJ/nginx/examples" "$PROJ/nginx/templates" "$PROJ/nginx/ssl/proj-app"
cp "$ROOT/nginx/examples/server_example.txt" "$PROJ/nginx/examples/"
cp "$ROOT/nginx/examples/server_ssl_example.txt" "$PROJ/nginx/examples/"
printf 'dummy-cert\n' > "$PROJ/nginx/ssl/proj-app/cert.pem"
printf 'dummy-key\n' > "$PROJ/nginx/ssl/proj-app/key.pem"
cat > "$PROJ/env.json" <<'EOF'
{
  "SERVER_NAME1": {
    "APP_NAME": "proj-app",
    "DOMAIN_NAME": "proj-app.test",
    "SERVER_PATH": "/var/www/source/proj-app/public",
    "CONTAINER_PHP_VERSION": "php8.5_container",
    "ENABLED": true,
    "SSL_ENABLED": true,
    "SSL_MODE": "generated"
  }
}
EOF

ENV_JSON_FILE="$PROJ/env.json" \
NGINX_TEMPLATE_FILE="$PROJ/nginx/examples/server_example.txt" \
NGINX_SSL_TEMPLATE_FILE="$PROJ/nginx/examples/server_ssl_example.txt" \
NGINX_OUTPUT_DIR="$PROJ/nginx/templates" \
sh "$ROOT/scripts/nginx/auto-add-template.sh"

proj_out="$PROJ/nginx/templates/proj-app.template"
grep -q 'listen 443 ssl' "$proj_out" || fail "project-layout ssl-app missing listen 443"
grep -q "$PROJ/nginx/ssl/proj-app/cert.pem" "$proj_out" || fail "project-layout cert path should match env.json sibling nginx/ssl"

echo "OK: nginx ssl template uses certs beside env.json"

# TARGET=staging proxies the site to REMOTES.staging; switching back to local restores PHP.
cat > "$PROJ/env.json" <<'EOF'
{
  "SERVER_NAME1": {
    "APP_NAME": "proj-app",
    "DOMAIN_NAME": "proj-app.test",
    "SERVER_PATH": "/var/www/source/proj-app/public",
    "CONTAINER_PHP_VERSION": "php8.5_container",
    "ENABLED": true,
    "SSL_ENABLED": true,
    "SSL_MODE": "generated",
    "REMOTES": {"dev": "http://dev.example.com:8080", "staging": "https://staging.example.com"},
    "TARGET": "staging"
  }
}
EOF
run_proj() {
    ENV_JSON_FILE="$PROJ/env.json" \
    NGINX_TEMPLATE_FILE="$PROJ/nginx/examples/server_example.txt" \
    NGINX_SSL_TEMPLATE_FILE="$PROJ/nginx/examples/server_ssl_example.txt" \
    NGINX_OUTPUT_DIR="$PROJ/nginx/templates" \
    sh "$ROOT/scripts/nginx/auto-add-template.sh" > /dev/null
}
run_proj
grep -q 'set $remote_upstream https://staging.example.com;' "$proj_out" || fail "staging proxy_pass missing"
grep -q 'proxy_set_header Host staging.example.com;' "$proj_out" || fail "staging Host header missing"
grep -q 'listen 443 ssl' "$proj_out" || fail "staging proxy should keep 443"
[ "$(grep -c 'proxy_cookie_flags ~ nosecure' "$proj_out")" = "1" ] || fail "nosecure only on the http block"
if grep -q 'fastcgi_pass' "$proj_out"; then fail "staging proxy should not pass to PHP"; fi

sed -i.bak 's/"TARGET": "staging"/"TARGET": "dev"/' "$PROJ/env.json"
run_proj
grep -q 'set $remote_upstream http://dev.example.com:8080;' "$proj_out" || fail "dev proxy missing"
grep -q 'proxy_set_header Host dev.example.com;' "$proj_out" || fail "dev Host header should drop the port"
grep -q 'proxy_set_header Upgrade $http_upgrade;' "$proj_out" || fail "proxy should pass WebSocket upgrades"

# A dev server on the Mac (Node on localhost:3000) is reached from the nginx container via host.docker.internal.
sed -i.bak 's#"http://dev.example.com:8080"#"http://localhost:3000"#' "$PROJ/env.json"
run_proj
grep -q 'set $remote_upstream http://host.docker.internal:3000;' "$proj_out" || fail "localhost should proxy to host.docker.internal"
grep -q 'proxy_set_header Host localhost;' "$proj_out" || fail "localhost Host header should stay localhost"
grep -q '# remote: http://localhost:3000' "$proj_out" || fail "remote comment should keep the saved URL"

sed -i.bak 's/"TARGET": "dev"/"TARGET": "local"/' "$PROJ/env.json"
run_proj
grep -q 'fastcgi_pass' "$proj_out" || fail "local should be PHP again"
if grep -q 'remote:' "$proj_out"; then fail "local should not keep the proxy"; fi

sed -i.bak 's#"https://staging.example.com"#"https://x.com; evil"#; s/"TARGET": "local"/"TARGET": "staging"/' "$PROJ/env.json"
run_proj 2>/dev/null
if grep -q 'evil' "$proj_out"; then fail "unsafe remote URL written into nginx"; fi

echo "OK: nginx remote proxy (dev/staging)"
