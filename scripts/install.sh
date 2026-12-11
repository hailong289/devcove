#!/bin/sh
# Install the `devcove` CLI binary (macOS, Linux, WSL) without cloning the repository.
# Usage:
#   curl -fsSL https://raw.githubusercontent.com/hailong289/multi-php-docker/master/scripts/install.sh | sh
# Optional environment variables:
#   DEVCOVE_VERSION      Release tag (default: latest, e.g. v0.1.0)
#   DEVCOVE_INSTALL_DIR  Destination directory (default: /usr/local/bin if writable, else ~/.local/bin)
#   DEVCOVE_REPO         GitHub repo owner/name (default: hailong289/multi-php-docker)
#   DEVCOVE_BASE_URL     Override base URL hosting archives and checksums.txt (for testing/mirrors)
set -eu

REPO="${DEVCOVE_REPO:-hailong289/multi-php-docker}"
VERSION="${DEVCOVE_VERSION:-latest}"

fail() {
  printf 'devcove install error: %s\n' "$1" >&2
  exit 1
}

need_cmd() {
  command -v "$1" >/dev/null 2>&1 || fail "required command not found: $1"
}

detect_target() {
  os="$(uname -s)"
  arch="$(uname -m)"

  case "$os" in
    Darwin) os_part="apple-darwin" ;;
    Linux) os_part="unknown-linux-gnu" ;;
    *) fail "unsupported operating system: $os (on Windows use scripts/install.ps1)" ;;
  esac

  case "$arch" in
    arm64|aarch64) arch_part="aarch64" ;;
    x86_64|amd64) arch_part="x86_64" ;;
    *) fail "unsupported CPU architecture: $arch" ;;
  esac

  if [ "$os_part" = "apple-darwin" ] && [ "$arch_part" = "x86_64" ]; then
    # Rosetta shells report x86_64 on Apple Silicon.
    [ "$(sysctl -n sysctl.proc_translated 2>/dev/null)" = "1" ] && arch_part="aarch64" \
      || fail "Intel Macs are not supported; Devcove ships for Apple Silicon only"
  fi

  printf '%s-%s' "$arch_part" "$os_part"
}

compute_sha256() {
  file="$1"
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$file" | awk '{print $1}'
  elif command -v shasum >/dev/null 2>&1; then
    shasum -a 256 "$file" | awk '{print $1}'
  else
    fail "neither sha256sum nor shasum is available to verify download checksum"
  fi
}

pick_install_dir() {
  if [ -n "${DEVCOVE_INSTALL_DIR:-}" ]; then
    printf '%s' "$DEVCOVE_INSTALL_DIR"
    return
  fi
  if [ -d /usr/local/bin ] && [ -w /usr/local/bin ]; then
    printf '/usr/local/bin'
  else
    printf '%s/.local/bin' "$HOME"
  fi
}

main() {
  need_cmd curl
  need_cmd tar

  target="$(detect_target)"
  archive="devcove-${target}.tar.gz"

  if [ -n "${DEVCOVE_BASE_URL:-}" ]; then
    base_url="${DEVCOVE_BASE_URL%/}"
  elif [ "$VERSION" = "latest" ]; then
    base_url="https://github.com/${REPO}/releases/latest/download"
  else
    case "$VERSION" in
      v*) tag="$VERSION" ;;
      *) tag="v$VERSION" ;;
    esac
    base_url="https://github.com/${REPO}/releases/download/${tag}"
  fi

  tmp_dir="$(mktemp -d 2>/dev/null || mktemp -d -t devcove-install)"
  trap 'rm -rf "$tmp_dir"' EXIT INT TERM

  printf 'Downloading %s...\n' "${base_url}/${archive}"
  curl -fsSL "${base_url}/${archive}" -o "${tmp_dir}/${archive}" || fail "failed to download ${archive}"
  curl -fsSL "${base_url}/checksums.txt" -o "${tmp_dir}/checksums.txt" || fail "failed to download checksums.txt"

  expected="$(awk -v name="$archive" '$2 == name || $2 == ("*" name) { print $1; exit }' "${tmp_dir}/checksums.txt")"
  [ -n "$expected" ] || fail "checksum entry for ${archive} not found in checksums.txt"

  actual="$(compute_sha256 "${tmp_dir}/${archive}")"
  if [ "$actual" != "$expected" ]; then
    fail "checksum mismatch for ${archive}: expected ${expected}, got ${actual}"
  fi

  tar -xzf "${tmp_dir}/${archive}" -C "$tmp_dir"
  [ -f "${tmp_dir}/devcove" ] || fail "archive ${archive} did not contain devcove binary"

  install_dir="$(pick_install_dir)"
  mkdir -p "$install_dir"
  chmod +x "${tmp_dir}/devcove"
  mv "${tmp_dir}/devcove" "${install_dir}/devcove"

  printf 'Installed devcove to %s/devcove\n' "$install_dir"
  case ":${PATH}:" in
    *":${install_dir}:"*) ;;
    *)
      printf '\nNote: %s is not in your PATH. Add it to your shell profile:\n' "$install_dir"
      printf '  export PATH="%s:$PATH"\n' "$install_dir"
      ;;
  esac
  printf '\nRun `devcove init <path-to-your-php-projects>` then `devcove up` to get started.\n'
}

main "$@"
