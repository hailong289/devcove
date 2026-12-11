#!/bin/sh
# Every service caps its container log (json-file), so Docker Desktop / Linux disks do not fill up.
set -eu
ROOT=$(cd "$(dirname "$0")/.." && pwd)
missing=$(cd "$ROOT" && docker compose --profile '*' config --format json 2>/dev/null \
    | jq -r '.services | to_entries[] | select(.value.logging.options["max-size"] != "10m" or .value.logging.options["max-file"] != "3") | .key')
if [ -n "$missing" ]; then
    echo "FAIL: services without the log cap:" $missing
    exit 1
fi
echo "OK: every compose service caps its log"
