#!/usr/bin/env bash
# Apply domains from env.json (+ runtime/hosts.extra.json) into the OS hosts file.
# Usage:
#   ./scripts/hosts/add_hostname.sh              # one-shot apply
#   ./scripts/hosts/add_hostname.sh --watch       # watch runtime/hosts.sync for Manager
#   ./scripts/hosts/add_hostname.sh --force-admin # prefer elevated write

set -eu
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"

IP_ADDRESS="127.0.0.1"
BEGIN='# devcove:managed:begin'
END='# devcove:managed:end'

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
cd "$REPO_ROOT"

JSON_FILE="$REPO_ROOT/env.json"
RUNTIME_DIR="$REPO_ROOT/runtime"
EXTRA_FILE="$RUNTIME_DIR/hosts.extra.json"
SYNC_FILE="$RUNTIME_DIR/hosts.sync"
STATUS_FILE="$RUNTIME_DIR/hosts.status.json"

WATCH=0
FORCE_ADMIN=0
REQUEST_ID=""
for arg in "$@"; do
  case "$arg" in
    --watch) WATCH=1 ;;
    --force-admin) FORCE_ADMIN=1 ;;
    -h|--help)
      sed -n '2,7p' "$0"
      exit 0
      ;;
  esac
done

OS_TYPE="$(uname -s | tr '[:upper:]' '[:lower:]')"
PLATFORM='linux'
HOSTS_FILE='/etc/hosts'
case "$OS_TYPE" in
  linux*)
    if grep -qi microsoft /proc/version 2>/dev/null; then
      PLATFORM='wsl'
      HOSTS_FILE='/mnt/c/Windows/System32/drivers/etc/hosts'
    fi
    ;;
  darwin*)
    PLATFORM='mac'
    HOSTS_FILE='/etc/hosts'
    ;;
  msys*|mingw*|cygwin*)
    echo "On native Windows use: powershell -ExecutionPolicy Bypass -File .\\scripts\\hosts\\add_hostname.ps1"
    exit 1
    ;;
  *)
    echo "Unsupported OS: $OS_TYPE"
    exit 1
    ;;
esac

JSON_TOOL=""
if command -v jq >/dev/null 2>&1; then
  JSON_TOOL="jq"
elif [ "$PLATFORM" = 'mac' ] && command -v osascript >/dev/null 2>&1; then
  JSON_TOOL="jxa"
elif command -v python3 >/dev/null 2>&1; then
  JSON_TOOL="python3"
else
  echo "jq not found. Trying to install..."
  if command -v sudo >/dev/null 2>&1 && command -v apt-get >/dev/null 2>&1; then
    sudo apt-get update && sudo apt-get install -y jq
  fi
  if command -v jq >/dev/null 2>&1; then
    JSON_TOOL="jq"
  else
    echo "Please install jq or python3 manually."
    exit 1
  fi
fi

mkdir -p "$RUNTIME_DIR"

LOCK_DIR="$RUNTIME_DIR/hosts.write.lock"

release_write_lock() {
  if [ ! -d "$LOCK_DIR" ]; then
    return 0
  fi
  owner="$(cat "$LOCK_DIR/pid" 2>/dev/null || true)"
  if [ "$owner" = "$$" ]; then
    rm -rf "$LOCK_DIR"
  fi
}

acquire_write_lock() {
  i=0
  while ! mkdir "$LOCK_DIR" 2>/dev/null; do
    oldpid="$(cat "$LOCK_DIR/pid" 2>/dev/null || true)"
    if [ -n "$oldpid" ] && ! kill -0 "$oldpid" 2>/dev/null; then
      rm -rf "$LOCK_DIR"
      continue
    fi
    sleep 0.2
    i=$((i + 1))
    # ~90s: another write may be waiting on the admin password dialog.
    if [ "$i" -ge 450 ]; then
      echo "Timed out waiting for hosts write lock" >&2
      return 1
    fi
  done
  printf '%s\n' "$$" > "$LOCK_DIR/pid"
  trap release_write_lock EXIT INT TERM
}

read_env_domains() {
  [ -f "$JSON_FILE" ] || return 0
  case "$JSON_TOOL" in
    jq)
      jq -r 'to_entries[] | select(.key | test("^SERVER_NAME")) | .value.DOMAIN_NAME // empty' "$JSON_FILE"
      ;;
    jxa)
      osascript -l JavaScript - "$JSON_FILE" <<'JXA'
function run(argv) {
  ObjC.import("Foundation");
  const txt = $.NSString.stringWithContentsOfFileEncodingError(argv[0], $.NSUTF8StringEncoding, null);
  if (!txt || txt.isNil()) return "";
  const data = JSON.parse(ObjC.unwrap(txt));
  if (!data || typeof data !== "object") return "";
  return Object.entries(data)
    .filter(([k]) => /^SERVER_NAME/.test(k))
    .map(([, v]) => (v && typeof v.DOMAIN_NAME === "string" ? v.DOMAIN_NAME : ""))
    .filter(Boolean)
    .join("\n");
}
JXA
      ;;
    python3)
      python3 - "$JSON_FILE" <<'PY'
import json, re, sys
with open(sys.argv[1], encoding="utf-8") as f:
    data = json.load(f)
if isinstance(data, dict):
    for k, v in data.items():
        if re.match(r"^SERVER_NAME", str(k)) and isinstance(v, dict) and v.get("DOMAIN_NAME"):
            print(v["DOMAIN_NAME"])
PY
      ;;
  esac
}

read_extra_domains() {
  [ -f "$EXTRA_FILE" ] || return 0
  case "$JSON_TOOL" in
    jq)
      jq -r '.[]?' "$EXTRA_FILE"
      ;;
    jxa)
      osascript -l JavaScript - "$EXTRA_FILE" <<'JXA'
function run(argv) {
  ObjC.import("Foundation");
  const txt = $.NSString.stringWithContentsOfFileEncodingError(argv[0], $.NSUTF8StringEncoding, null);
  if (!txt || txt.isNil()) return "";
  const data = JSON.parse(ObjC.unwrap(txt));
  return Array.isArray(data) ? data.filter((v) => typeof v === "string").join("\n") : "";
}
JXA
      ;;
    python3)
      python3 - "$EXTRA_FILE" <<'PY'
import json, sys
with open(sys.argv[1], encoding="utf-8") as f:
    data = json.load(f)
if isinstance(data, list):
    for item in data:
        if isinstance(item, str):
            print(item)
PY
      ;;
  esac
}

read_sync_field() {
  local field="$1"
  [ -f "$SYNC_FILE" ] || return 0
  case "$JSON_TOOL" in
    jq)
      jq -r ".${field} // empty" "$SYNC_FILE" 2>/dev/null || true
      ;;
    jxa)
      osascript -l JavaScript - "$SYNC_FILE" "$field" 2>/dev/null <<'JXA' || true
function run(argv) {
  ObjC.import("Foundation");
  const txt = $.NSString.stringWithContentsOfFileEncodingError(argv[0], $.NSUTF8StringEncoding, null);
  if (!txt || txt.isNil()) return "";
  const data = JSON.parse(ObjC.unwrap(txt));
  const val = data && typeof data === "object" ? data[argv[1]] : null;
  return val === undefined || val === null ? "" : String(val);
}
JXA
      ;;
    python3)
      python3 - "$SYNC_FILE" "$field" 2>/dev/null <<'PY' || true
import json, sys
with open(sys.argv[1], encoding="utf-8") as f:
    data = json.load(f)
val = data.get(sys.argv[2]) if isinstance(data, dict) else None
if isinstance(val, bool):
    print("true" if val else "false")
elif val is not None:
    print(val)
PY
      ;;
  esac
}

read_domains() {
  {
    read_env_domains
    read_extra_domains
  } | tr '[:upper:]' '[:lower:]' | sed '/^$/d' | sort -u
}

# Bash 3.2 (macOS /bin/bash) has no mapfile/readarray.
load_domains() {
  domains=()
  while IFS= read -r domain || [ -n "$domain" ]; do
    [ -n "$domain" ] || continue
    domains+=("$domain")
  done <<EOF
$(read_domains || true)
EOF
}

domains_map_json() {
  state="$1"
  shift
  first=1
  printf '{'
  for domain in "$@"; do
    [ -n "$domain" ] || continue
    if [ "$first" -eq 1 ]; then first=0; else printf ','; fi
    printf '"%s":"%s"' "$domain" "$state"
  done
  printf '}'
}

manual_json() {
  lines_json=$(
    first=1
    printf '['
    for domain in "$@"; do
      [ -n "$domain" ] || continue
      if [ "$first" -eq 1 ]; then first=0; else printf ','; fi
      printf '"%s %s"' "$IP_ADDRESS" "$domain"
    done
    printf ']'
  )
  printf '{"hosts_path":"%s","lines":%s}' "$HOSTS_FILE" "$lines_json"
}

sync_request_id() {
  read_sync_field "request_id"
}

write_status() {
  status="$1"
  message_key="$2"
  domains_json="$3"
  manual_json_payload="${4:-}"
  updated_at="$(date -u '+%Y-%m-%dT%H:%M:%SZ')"
  tmp="$STATUS_FILE.tmp"
  req_json=""
  if printf '%s' "$REQUEST_ID" | grep -Eq '^[a-f0-9]{8,64}$'; then
    req_json="$(printf ',"request_id":"%s"' "$REQUEST_ID")"
  fi
  if [ -n "$manual_json_payload" ]; then
    printf '{"status":"%s","message_key":"%s","updated_at":"%s"%s,"domains":%s,"manual":%s}\n' \
      "$status" "$message_key" "$updated_at" "$req_json" "$domains_json" "$manual_json_payload" > "$tmp"
  else
    printf '{"status":"%s","message_key":"%s","updated_at":"%s"%s,"domains":%s}\n' \
      "$status" "$message_key" "$updated_at" "$req_json" "$domains_json" > "$tmp"
  fi
  mv "$tmp" "$STATUS_FILE"
}

build_hosts_tmp() {
  domains=("$@")
  tmp="$(mktemp)"
  if [ -f "$HOSTS_FILE" ]; then
    awk -v begin="$BEGIN" -v end="$END" '
      $0 == begin { skip=1; next }
      $0 == end { skip=0; next }
      !skip { print }
    ' "$HOSTS_FILE" > "$tmp" || true
  else
    : > "$tmp"
  fi
  {
    printf '%s\n' "$BEGIN"
    for domain in "${domains[@]}"; do
      [ -n "$domain" ] || continue
      printf '%s %s\n' "$IP_ADDRESS" "$domain"
    done
    printf '%s\n' "$END"
  } >> "$tmp"
  printf '%s' "$tmp"
}

# Set when the macOS admin dialog is cancelled. apply_and_status reads this.
HOSTS_ELEVATION_DENIED=0

# Copy tmp hosts file into place (sudo, or macOS GUI elevation when no TTY).
install_hosts_file() {
  local src="$1"
  local err=""
  local rc=0
  if [ "$PLATFORM" = 'mac' ] && [ ! -t 0 ] && command -v osascript >/dev/null 2>&1; then
    err="$(osascript - "$src" "$HOSTS_FILE" <<'APPLESCRIPT' 2>&1
on run argv
  set srcPath to item 1 of argv
  set dstPath to item 2 of argv
  do shell script "cp " & quoted form of srcPath & " " & quoted form of dstPath with administrator privileges
end run
APPLESCRIPT
)" || rc=$?
    if [ "$rc" -ne 0 ]; then
      printf '%s\n' "$err" >&2
      if printf '%s' "$err" | grep -Eqi 'user canceled|user cancelled|\(-128\)'; then
        HOSTS_ELEVATION_DENIED=1
      fi
      return "$rc"
    fi
    return 0
  fi
  sudo cp "$src" "$HOSTS_FILE"
}

apply_unix() {
  domains=("$@")
  tmp="$(build_hosts_tmp "${domains[@]}")"
  local rc=0

  if [ "$FORCE_ADMIN" -eq 1 ]; then
    install_hosts_file "$tmp" || rc=$?
  elif cp "$tmp" "$HOSTS_FILE" 2>/dev/null; then
    rc=0
  else
    install_hosts_file "$tmp" || rc=$?
  fi
  rm -f "$tmp"
  return "$rc"
}

apply_wsl() {
  domains=("$@")
  # Prefer elevating via PowerShell helper in the same scripts folder.
  ps1_win="$(wslpath -w "$SCRIPT_DIR/add_hostname.ps1")"
  if [ "$FORCE_ADMIN" -eq 1 ]; then
    powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$ps1_win" -Once -ForceAdmin
    return $?
  fi
  if powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$ps1_win" -Once; then
    return 0
  fi
  powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$ps1_win" -Once -ForceAdmin
}

apply_hosts() {
  load_domains
  echo "Applying domains: ${domains[*]:-}"
  if [ "$PLATFORM" = 'wsl' ]; then
    apply_wsl "${domains[@]:-}"
  else
    apply_unix "${domains[@]:-}"
  fi
}

apply_and_status() {
  local force_from_sync="${1:-0}"
  local rc=1
  HOSTS_ELEVATION_DENIED=0
  if ! acquire_write_lock; then
    return 1
  fi
  REQUEST_ID="$(sync_request_id)"
  if [ "$force_from_sync" = "1" ]; then
    FORCE_ADMIN=1
  fi
  load_domains
  domains_json="$(domains_map_json unknown "${domains[@]:-}")"
  if [ "$FORCE_ADMIN" -eq 1 ]; then
    write_status busy hosts.elevation_required "$domains_json"
  else
    write_status busy hosts.processing "$domains_json"
  fi
  if apply_hosts; then
    write_status success hosts.sync_success "$(domains_map_json synced "${domains[@]:-}")"
    rm -f "$SYNC_FILE"
    echo "Hosts updated successfully."
    rc=0
  else
    if [ "$HOSTS_ELEVATION_DENIED" -eq 1 ]; then
      write_status error hosts.elevation_denied "$(domains_map_json unknown "${domains[@]:-}")"
      echo "Admin password prompt was cancelled."
    else
      write_status error hosts.manual_required "$(domains_map_json unknown "${domains[@]:-}")" "$(manual_json "${domains[@]:-}")"
      echo "Hosts update failed. Add entries manually if needed."
    fi
    rm -f "$SYNC_FILE"
    rc=1
  fi
  release_write_lock
  return "$rc"
}

if [ "$WATCH" -eq 1 ]; then
  echo "add_hostname watching $SYNC_FILE ($PLATFORM)"
  echo "Press Ctrl+C to stop."
  while true; do
    if [ -f "$SYNC_FILE" ]; then
      force_sync=0
      if [ "$(read_sync_field "force_admin")" = "true" ]; then
        force_sync=1
      fi
      apply_and_status "$force_sync" || true
      rm -f "$SYNC_FILE"
    fi
    sleep 1
  done
fi

apply_and_status 0
