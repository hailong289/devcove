#!/bin/sh
# Generates vhosts from env.json, starts Apache, and re-applies on the Manager's trigger file
# (runtime/apache.reload). A config that fails `httpd -t` is rolled back to the previous vhosts.

TRIGGER="/var/runtime/apache.reload"
LOG="/var/runtime/apache.reload.log"
SITES="${APACHE_SITES_DIR:-/etc/apache-sites}"
ACCESS="${APACHE_ACCESS_DIR:-/etc/apache-access}"

mkdir -p /var/runtime /var/log/apache "$SITES" "$ACCESS"

apply() {
    backup=$(mktemp -d)
    mkdir -p "$backup/sites" "$backup/access"
    cp "$SITES"/*.conf "$backup/sites"/ 2>/dev/null
    cp "$ACCESS"/*.conf "$backup/access"/ 2>/dev/null
    if sh /var/scripts/apache/generate-vhosts.sh > "$LOG" 2>&1 && httpd -t >> "$LOG" 2>&1; then
        if [ "$1" = "reload" ]; then
            httpd -k graceful >> "$LOG" 2>&1
        fi
        echo "OK $(date -u '+%Y-%m-%dT%H:%M:%SZ')" >> "$LOG"
    else
        find "$SITES" "$ACCESS" -maxdepth 1 -type f -name '*.conf' -delete
        cp "$backup/sites"/*.conf "$SITES"/ 2>/dev/null
        cp "$backup/access"/*.conf "$ACCESS"/ 2>/dev/null
        echo "Cấu hình lỗi; giữ cấu hình cũ $(date -u '+%Y-%m-%dT%H:%M:%SZ')" >> "$LOG"
    fi
    rm -rf "$backup"
}

rm -f "$TRIGGER"
apply start

(
    while true; do
        if [ -f "$TRIGGER" ]; then
            rm -f "$TRIGGER"
            apply reload
        fi
        sleep 1
    done
) &

exec httpd-foreground
