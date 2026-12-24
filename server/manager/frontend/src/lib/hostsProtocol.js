/** Custom URL scheme registered by scripts/hosts/ensure_hosts_env.* */

export const HOSTS_PROTOCOL_SCHEME = 'devcove-hosts'
export const HOSTS_PROTOCOL_ACTION = 'write'
export const HOSTS_PROTOCOL_WINDOW = 'devcoveHostsWriter'

export function normalizeHostsWriteToken(token) {
  const value = String(token || '')
    .trim()
    .toLowerCase()
  if (!/^[a-f0-9]{8,64}$/.test(value)) return ''
  return value
}

export function newHostsWriteToken() {
  const bytes = new Uint8Array(8)
  globalThis.crypto.getRandomValues(bytes)
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}

export function hostsProtocolUrl(token = '') {
  const normalized = normalizeHostsWriteToken(token)
  const base = `${HOSTS_PROTOCOL_SCHEME}://${HOSTS_PROTOCOL_ACTION}`
  return normalized ? `${base}?id=${normalized}` : base
}

export function hostsPlatform(userAgent = '', platform = '') {
  const ua = String(userAgent || '')
  const p = String(platform || '')
  if (/Win/i.test(ua) || /Win/i.test(p)) return 'windows'
  if (/Mac/i.test(p) || /Mac OS/i.test(ua) || /Macintosh/i.test(ua)) return 'macos'
  return 'linux'
}

function shellQuotePosix(path) {
  if (/^[A-Za-z0-9_./~-]+$/.test(path)) return path
  return `"${path.replace(/(["\\$`])/g, '\\$1')}"`
}

export function normalizeHostProjectPath(rawPath = '', os = 'macos') {
  let value = String(rawPath || '').trim()
  if (!value) return ''
  if (os === 'windows') {
    const m = value.match(/^\/(?:run\/desktop\/mnt\/host|host_mnt)\/([a-zA-Z])\/(.*)$/)
    if (m) {
      value = `${m[1].toUpperCase()}:\\${m[2].replace(/\//g, '\\')}`
    } else {
      value = value.replace(/\//g, '\\')
    }
    return value.replace(/\\+$/, '')
  }
  return value.replace(/\/+$/, '')
}

export function hostsSetupCommand(env = globalThis, hostProjectPath = '') {
  const nav = env?.navigator || {}
  const os = hostsPlatform(nav.userAgent, nav.platform)
  const base = normalizeHostProjectPath(hostProjectPath, os)
  if (os === 'windows') {
    const script = base
      ? `${base}\\scripts\\hosts\\ensure_hosts_env.ps1`
      : '$env:USERPROFILE\\.devcove\\stack\\scripts\\hosts\\ensure_hosts_env.ps1'
    return `powershell -ExecutionPolicy Bypass -File "${script}"`
  }
  const root = base || '~/.devcove/stack'
  if (os === 'macos') {
    return `bash ${shellQuotePosix(`${root}/scripts/hosts/ensure_hosts_env.sh`)}`
  }
  return `bash ${shellQuotePosix(`${root}/scripts/hosts/add_hostname.sh`)} --watch`
}

export function wildcardDnsCommand(action = 'install test', hostProjectPath = '') {
  const base = normalizeHostProjectPath(hostProjectPath, 'macos')
  const root = base || '~/.devcove/stack'
  return `bash ${shellQuotePosix(`${root}/scripts/hosts/wildcard_dns.sh`)} ${action}`
}

export function isHostsProtocolPlatform(userAgent = '', platform = '') {
  const os = hostsPlatform(userAgent, platform)
  return os === 'windows' || os === 'macos'
}

/**
 * Open the OS protocol handler. Must run in the same turn as a user click.
 * Chromium blocks custom schemes after await and in hidden iframes.
 * Same-window navigation blanks the Manager UI, so open a named tab instead.
 */
export function launchHostsWriteProtocol(env = globalThis, token = '') {
  const nav = env.navigator || {}
  if (!isHostsProtocolPlatform(nav.userAgent, nav.platform)) return false
  const url = hostsProtocolUrl(token)
  try {
    const doc = env.document
    if (doc?.createElement && doc.body) {
      const a = doc.createElement('a')
      a.href = url
      a.target = HOSTS_PROTOCOL_WINDOW
      a.rel = 'noopener'
      doc.body.appendChild(a)
      a.click()
      a.remove()
      return true
    }
  } catch (_) {
    return false
  }
  return false
}
