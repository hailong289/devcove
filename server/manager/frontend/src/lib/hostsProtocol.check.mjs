import assert from 'node:assert/strict'
import {
  HOSTS_PROTOCOL_WINDOW,
  hostsPlatform,
  hostsProtocolUrl,
  hostsSetupCommand,
  isHostsProtocolPlatform,
  launchHostsWriteProtocol,
  normalizeHostProjectPath,
  normalizeHostsWriteToken,
  wildcardDnsCommand,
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
assert.equal(
  normalizeHostProjectPath('/run/desktop/mnt/host/c/Users/me/.devcove/stack', 'windows'),
  'C:\\Users\\me\\.devcove\\stack',
)
assert.equal(
  hostsSetupCommand({ navigator: { userAgent: 'Macintosh', platform: 'MacIntel' } }),
  'bash ~/.devcove/stack/scripts/hosts/ensure_hosts_env.sh',
)
assert.equal(
  hostsSetupCommand(
    { navigator: { userAgent: 'Macintosh', platform: 'MacIntel' } },
    '/Users/me/Docker project/devcove',
  ),
  'bash "/Users/me/Docker project/devcove/scripts/hosts/ensure_hosts_env.sh"',
)
assert.equal(
  hostsSetupCommand(
    { navigator: { userAgent: 'Windows NT', platform: 'Win32' } },
    '/run/desktop/mnt/host/c/Users/me/.devcove/stack',
  ),
  'powershell -ExecutionPolicy Bypass -File "C:\\Users\\me\\.devcove\\stack\\scripts\\hosts\\ensure_hosts_env.ps1"',
)
assert.match(
  hostsSetupCommand({ navigator: { userAgent: 'X11; Linux x86_64', platform: 'Linux x86_64' } }),
  /add_hostname\.sh --watch$/,
)
assert.equal(
  wildcardDnsCommand('install test'),
  'bash ~/.devcove/stack/scripts/hosts/wildcard_dns.sh install test',
)
assert.equal(
  wildcardDnsCommand('install test', '/Users/me/Docker project/devcove'),
  'bash "/Users/me/Docker project/devcove/scripts/hosts/wildcard_dns.sh" install test',
)
assert.equal(
  wildcardDnsCommand('remove', '/Users/me/.devcove/stack'),
  'bash /Users/me/.devcove/stack/scripts/hosts/wildcard_dns.sh remove',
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
