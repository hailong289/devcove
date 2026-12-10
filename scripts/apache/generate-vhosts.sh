#!/bin/sh
# One vhost per enabled site with WEB_SERVER=apache in env.json, written to $APACHE_SITES_DIR.
# Adds a :443 vhost when SSL_ENABLED and nginx/ssl/<APP_NAME>/{cert,key}.pem exist (same certs Nginx uses).
# Like the Nginx templates, a vhost edited in the Manager is kept until its first line (the site's host,
# path, PHP, SSL and env file) changes; then it is regenerated. ENV_FILE=.env.<name> adds SetEnv APP_ENV_FILE
# (loaded by scripts/php/env-prepend.php). Vhosts of sites that left Apache are removed.

JSON_FILE="${ENV_JSON_FILE:-/var/host-project/env.json}"
OUT="${APACHE_SITES_DIR:-/etc/apache-sites}"
SSL_DIR="${APACHE_SSL_DIR:-/etc/apache-ssl}"

if [ ! -f "$JSON_FILE" ]; then
    echo "Không thấy env.json: $JSON_FILE" >&2
    exit 1
fi
mkdir -p "$OUT"
wanted=$(mktemp)
trap 'rm -f "$wanted"' EXIT INT TERM

site_block() {
    host="$1"; path="$2"; php="$3"; env_file="$4"
    [ -n "$env_file" ] && echo "    SetEnv APP_ENV_FILE \"${env_file}\""
    cat <<EOF
    ServerName ${host}
    DocumentRoot "${path}"
    <Directory "${path}">
        Options FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    <FilesMatch "\.php\$">
        SetHandler "proxy:fcgi://${php}:9000"
    </FilesMatch>
    # HTTP and HTTPS share one pair of files, shown per domain in the Manager.
    ErrorLog /var/log/apache/${host}_error.log
    CustomLog /var/log/apache/${host}_access.log combined
EOF
}

jq -r '
    to_entries[]
    | select(.key | test("^SERVER_NAME[0-9]*$"))
    | .value
    | select(((.ENABLED // true) | tostring | ascii_downcase) as $e | ($e != "false" and $e != "0" and $e != "no" and $e != "off"))
    | select(((.WEB_SERVER // "") | tostring | ascii_downcase) == "apache")
    | [(.APP_NAME // ""), (.DOMAIN_NAME // ""), (.SERVER_PATH // ""), (.CONTAINER_PHP_VERSION // ""), ((.SSL_ENABLED // false) | tostring | ascii_downcase), (.ENV_FILE // "")]
    | @tsv
' "$JSON_FILE" | while IFS="$(printf '\t')" read -r app host path php ssl env_name; do
    # Values are written verbatim into Apache config; env.json may be hand-edited.
    if ! printf '%s' "$app" | grep -Eq '^[A-Za-z0-9][A-Za-z0-9._-]*$' \
        || ! printf '%s' "$host" | grep -Eq '^[A-Za-z0-9.-]+$' \
        || ! printf '%s' "$path" | grep -Eq '^/var/www/[A-Za-z0-9._/-]+$' \
        || ! printf '%s' "$php" | grep -Eq '^[A-Za-z0-9._-]+$'; then
        echo "Bỏ qua site không hợp lệ: app=$app host=$host" >&2
        continue
    fi
    # Same rule as TerminalSession::projectDirFromServerPath: strip one /webroot, /public or /web.
    env_file=""
    if [ -n "$env_name" ] && [ "$env_name" != ".env" ]; then
        if ! printf '%s' "$env_name" | grep -Eq '^\.env(\.[A-Za-z0-9_-]+)*$'; then
            echo "Bỏ qua ENV_FILE không hợp lệ của $app: $env_name" >&2
        else
            case "$path" in
                /var/www/source|/var/www/source/*)
                    dir=${path%/}
                    case "$dir" in
                        */webroot) dir=${dir%/webroot} ;;
                        */public) dir=${dir%/public} ;;
                        */web) dir=${dir%/web} ;;
                    esac
                    env_file="$dir/$env_name"
                    ;;
            esac
        fi
    fi
    file="$OUT/${app}.conf"
    echo "${app}.conf" >> "$wanted"
    with_ssl=0
    case "$ssl" in
        true|1|yes|on)
            if [ -f "$SSL_DIR/$app/cert.pem" ] && [ -f "$SSL_DIR/$app/key.pem" ]; then
                with_ssl=1
            else
                echo "SSL bật cho $app nhưng thiếu cert/key trong $SSL_DIR/$app; chỉ ghi HTTP" >&2
            fi
            ;;
    esac
    header="# multi-php: host=$host path=$path php=$php ssl=$with_ssl${env_file:+ env=$env_file} (sửa site trong Manager hoặc dòng này thì file được sinh lại)"
    if [ -f "$file" ] && [ "$(head -n 1 "$file")" = "$header" ]; then
        echo "Giữ vhost: $file ($host)"
        continue
    fi
    {
        echo "$header"
        echo "<VirtualHost *:80>"
        site_block "$host" "$path" "$php" "$env_file"
        echo "</VirtualHost>"
    } > "$file"
    if [ "$with_ssl" = "1" ]; then
        {
            echo ""
            echo "<VirtualHost *:443>"
            site_block "$host" "$path" "$php" "$env_file"
            echo "    SSLEngine on"
            echo "    SSLCertificateFile $SSL_DIR/$app/cert.pem"
            echo "    SSLCertificateKeyFile $SSL_DIR/$app/key.pem"
            echo "</VirtualHost>"
        } >> "$file"
    fi
    chmod 644 "$file"
    echo "Ghi vhost: $file ($host)"
done

for existing in "$OUT"/*.conf; do
    [ -e "$existing" ] || break
    if ! grep -Fxq "$(basename "$existing")" "$wanted"; then
        rm -f "$existing"
        echo "Xóa vhost: $existing"
    fi
done

sh "$(dirname "$0")/access.sh"
