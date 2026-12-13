import assert from 'node:assert/strict'
import {
  HOSTS_PROTOCOL_WINDOW,
  hostsPlatform,
  hostsProtocolUrl,
  hostsSetupCommand,
  isHostsProtocolPlatform,
  launchHostsWriteProtocol,
  normalizeHostsWriteToken,
} from './hostsProtocol.js'

assert.equal(normalizeHostsWriteToken('DEADBEEFcafe'), 'deadbeefcafe')
assert.equal(normalizeHostsWriteToken('nope!'), '')
assert.equal(hostsProtocolUrl('deadbeefcafebabe'), 'devcove-hosts://write?id=deadbeefcafebabe')
assert.equal(hostsProtocolUrl(''), 'devcove-hosts://write')
assert.equal(hostsPlatform('Mozilla/5.0 (Windows NT 10.0; Win64; x64)', 'Win32'), 'windows')
assert.equal(hostsPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'MacIntel'), 'macos')
assert.equal(hostsPlatform('Mozilla/5.0 (X11; Linux x86_64)', 'Linux x86_64'), 'linux')
assert.equal(isHostsProtocolPlatform('Mozilla/5.0 (Windows NT 10.0; Win64; x64)', 'Win32'), true)
assert.equal(isHostsProtocolPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 'MacIntel'), true)
assert.equal(isHostsProtocolPlatform('Mozilla/5.0 (X11; Linux x86_64)', 'Linux x86_64'), false)
assert.match(
  hostsSetupCommand({ navigator: { userAgent: 'Macintosh', platform: 'MacIntel' } }),
  /ensure_hosts_env\.sh$/,
)
assert.match(
  hostsSetupCommand({ navigator: { userAgent: 'Windows NT', platform: 'Win32' } }),
  /ensure_hosts_env\.ps1/,
)
assert.match(
  hostsSetupCommand({ navigator: { userAgent: 'X11; Linux x86_64', platform: 'Linux x86_64' } }),
  /add_hostname\.sh --watch$/,
)

const clicks = []
let createdIframe = false
const loc = { href: 'http://127.0.0.1:8080/server-manage/domains' }
const launched = launchHostsWriteProtocol(
  {
    navigator: { userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)', platform: 'Win32' },
    location: loc,
    document: {
      body: {
        appendChild() {},
      },
      createElement(tag) {
        if (tag === 'iframe') createdIframe = true
        const el = {
          href: '',
          target: '',
          rel: '',
          style: {},
          click() {
            clicks.push({ tag, href: el.href, target: el.target })
          },
          remove() {},
        }
        return el
      },
    },
  },
  'aabbccddeeff0011',
)

assert.equal(launched, true)
assert.equal(createdIframe, false, 'Chromium blocks custom protocols in hidden iframes')
assert.equal(
  loc.href,
  'http://127.0.0.1:8080/server-manage/domains',
  'must not navigate the current Manager page away',
)
assert.deepEqual(clicks, [
  {
    tag: 'a',
    href: 'devcove-hosts://write?id=aabbccddeeff0011',
    target: HOSTS_PROTOCOL_WINDOW,
  },
])

console.log('OK: hostsProtocol checks')
