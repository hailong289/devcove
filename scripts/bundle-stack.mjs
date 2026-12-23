#!/usr/bin/env node
// Stages tracked Devcove Docker stack files into a directory and/or a deterministic .tar.gz archive.
// Usage:
//   node scripts/bundle-stack.mjs --dir desktop/src-tauri/stack
//   node scripts/bundle-stack.mjs --tar target/devcove-stack.tar.gz
//   node scripts/bundle-stack.mjs --dir <dir> --tar <file>
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { chmodSync, copyFileSync, mkdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { gzipSync } from 'node:zlib'

const repo = resolve(dirname(fileURLToPath(import.meta.url)), '..')

// Everything containers and Manager need; user code (server/source) is mounted from SOURCE_DIR.
const PATHS = [
  'docker-compose.yml',
  'env.example.json',
  'compose',
  'docker_files',
  'configs',
  'scripts',
  'nginx',
  'apache',
  'mysql',
  'postgres',
  'server/manager',
  'server/source/.gitkeep',
  'server/backups',
  'logs',
]

function parseArgs(argv) {
  let outDir = null
  let outTar = null
  for (let i = 0; i < argv.length; i++) {
    if (argv[i] === '--dir' && argv[i + 1]) {
      outDir = resolve(argv[++i])
    } else if (argv[i] === '--tar' && argv[i + 1]) {
      outTar = resolve(argv[++i])
    } else if (argv[i] === '-h' || argv[i] === '--help') {
      console.log('Usage: node scripts/bundle-stack.mjs [--dir <path>] [--tar <path>]')
      process.exit(0)
    } else {
      throw new Error(`Unknown argument: ${argv[i]}`)
    }
  }
  if (!outDir && !outTar) {
    throw new Error('Specify at least one of --dir <path> or --tar <path>')
  }
  return { outDir, outTar }
}

function writeOctal(buf, offset, length, value) {
  const str = value.toString(8).padStart(length - 1, '0')
  buf.write(str, offset, length - 1, 'ascii')
  buf[offset + length - 1] = 0
}

function buildTarHeader(nameBuf, prefixBuf, size, mode, typeflag) {
  const header = Buffer.alloc(512, 0)
  nameBuf.copy(header, 0, 0, Math.min(nameBuf.length, 100))
  writeOctal(header, 100, 8, mode & 0o7777)
  writeOctal(header, 108, 8, 0) // uid
  writeOctal(header, 116, 8, 0) // gid
  writeOctal(header, 124, 12, size)
  writeOctal(header, 136, 12, 0) // mtime = 0 for deterministic archives
  header.fill(0x20, 148, 156) // checksum placeholder (spaces)
  header[156] = typeflag.charCodeAt(0)
  header.write('ustar\0', 257, 6, 'ascii')
  header.write('00', 263, 2, 'ascii')
  if (prefixBuf && prefixBuf.length > 0) {
    prefixBuf.copy(header, 345, 0, Math.min(prefixBuf.length, 155))
  }
  let checksum = 0
  for (let i = 0; i < 512; i++) checksum += header[i]
  const chk = checksum.toString(8).padStart(6, '0')
  header.write(chk, 148, 6, 'ascii')
  header[154] = 0
  header[155] = 0x20
  return header
}

function splitUstarPath(relPath) {
  const full = Buffer.from(relPath, 'utf8')
  if (full.length <= 100) {
    return { nameBuf: full, prefixBuf: null, needsPax: false }
  }
  // Find a '/' boundary so prefix <= 155 bytes and name <= 100 bytes
  let split = -1
  for (let i = 0; i < full.length; i++) {
    if (full[i] === 0x2f) {
      const prefixLen = i
      const nameLen = full.length - i - 1
      if (prefixLen <= 155 && nameLen > 0 && nameLen <= 100) {
        split = i
      }
    }
  }
  if (split !== -1) {
    return {
      prefixBuf: full.subarray(0, split),
      nameBuf: full.subarray(split + 1),
      needsPax: false,
    }
  }
  return { nameBuf: full.subarray(0, 100), prefixBuf: null, needsPax: true }
}

function paxRecord(key, value) {
  const payload = ` ${key}=${value}\n`
  let len = Buffer.byteLength(payload, 'utf8') + 1
  while (true) {
    const candidate = `${len}${payload}`
    const actual = Buffer.byteLength(candidate, 'utf8')
    if (actual === len) return Buffer.from(candidate, 'utf8')
    len = actual
  }
}

function pad512(buf) {
  const rem = buf.length % 512
  return rem === 0 ? buf : Buffer.concat([buf, Buffer.alloc(512 - rem, 0)])
}

function buildTarGz(entries) {
  const chunks = []
  for (const { rel, data, mode } of entries) {
    const normalized = rel.replace(/\\/g, '/')
    const { nameBuf, prefixBuf, needsPax } = splitUstarPath(normalized)
    if (needsPax) {
      const paxData = paxRecord('path', normalized)
      const paxName = Buffer.from('PaxHeader', 'ascii')
      chunks.push(buildTarHeader(paxName, null, paxData.length, 0o644, 'x'))
      chunks.push(pad512(paxData))
    }
    chunks.push(buildTarHeader(nameBuf, prefixBuf, data.length, mode, '0'))
    if (data.length > 0) {
      chunks.push(pad512(data))
    }
  }
  // Two 512-byte zero blocks terminate a tar archive.
  chunks.push(Buffer.alloc(1024, 0))
  return gzipSync(Buffer.concat(chunks), { level: 9 })
}

const { outDir, outTar } = parseArgs(process.argv.slice(2))

// Exclude installer scripts from the runtime stack bundle if needed? No — keep scripts/ intact
// except tests/installers are harmless, and keep exact parity with existing copy-stack.mjs behavior.
const rawStage = execFileSync('git', ['ls-files', '-s', '-z', '--', ...PATHS], { cwd: repo, encoding: 'utf8' })
const EXCLUDED = new Set([
  'scripts/bundle-stack.mjs',
  'scripts/release.mjs',
  'scripts/install.sh',
  'scripts/install.ps1',
])

const staged = rawStage
  .split('\0')
  .filter(Boolean)
  .map((line) => {
    const tab = line.indexOf('\t')
    const meta = line.slice(0, tab).split(' ')
    const file = line.slice(tab + 1)
    const gitMode = meta[0]
    return { file, gitMode }
  })
  .filter(({ file }) => file && !file.startsWith('server/manager/backend/tests/') && !EXCLUDED.has(file))
  .sort((a, b) => (a.file < b.file ? -1 : a.file > b.file ? 1 : 0))

const hash = createHash('sha256')
const entries = []

for (const { file, gitMode } of staged) {
  const from = join(repo, file)
  const data = readFileSync(from)
  const mode = gitMode === '100755' ? 0o755 : 0o644
  hash.update(file).update('\0').update(data)
  entries.push({ rel: file, from, data, mode, rawMode: statSync(from).mode })
}

const versionText = hash.digest('hex').slice(0, 16) + '\n'
const versionBuf = Buffer.from(versionText, 'utf8')

if (outDir) {
  rmSync(outDir, { recursive: true, force: true })
  mkdirSync(outDir, { recursive: true })
  for (const entry of entries) {
    const to = join(outDir, entry.rel)
    mkdirSync(dirname(to), { recursive: true })
    copyFileSync(entry.from, to)
    chmodSync(to, entry.rawMode)
  }
  writeFileSync(join(outDir, '.stack-version'), versionBuf)
  console.log(`stack dir: ${entries.length} files (${versionText.trim()}) → ${outDir}`)
}

if (outTar) {
  mkdirSync(dirname(outTar), { recursive: true })
  const tarEntries = [
    ...entries.map((e) => ({ rel: e.rel, data: e.data, mode: e.mode })),
    { rel: '.stack-version', data: versionBuf, mode: 0o644 },
  ]
  const gz = buildTarGz(tarEntries)
  writeFileSync(outTar, gz)
  console.log(`stack tar: ${entries.length} files, ${(gz.length / 1024).toFixed(1)} KB (${versionText.trim()}) → ${outTar}`)
}
