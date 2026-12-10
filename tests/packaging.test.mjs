import assert from 'node:assert/strict'
import { execFile, execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { chmodSync, existsSync, mkdtempSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { createServer } from 'node:http'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'
import { promisify } from 'node:util'

const execFileAsync = promisify(execFile)

const repoRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const installSh = join(repoRoot, 'scripts', 'install.sh')
const hbGenerator = join(repoRoot, 'packaging', 'homebrew', 'generate.mjs')

function detectTarget() {
  const os = process.platform === 'darwin' ? 'apple-darwin' : 'unknown-linux-gnu'
  const arch = process.arch === 'arm64' ? 'aarch64' : 'x86_64'
  return `${arch}-${os}`
}

test('install.sh verifies checksum, installs binary, and rejects bad checksum', async () => {
  execFileSync('sh', ['-n', installSh], { stdio: 'pipe' })

  const work = mkdtempSync(join(tmpdir(), 'devcove-install-test-'))
  let server
  try {
    const target = detectTarget()
    const archiveName = `devcove-${target}.tar.gz`

    // Create a mock `devcove` binary archive
    const payloadDir = join(work, 'payload')
    mkdirSync(payloadDir, { recursive: true })
    const mockBin = join(payloadDir, 'devcove')
    writeFileSync(mockBin, '#!/bin/sh\necho "devcove mock ok"\n')
    chmodSync(mockBin, 0o755)
    const archivePath = join(work, archiveName)
    execFileSync('tar', ['-czf', archivePath, '-C', payloadDir, 'devcove'])
    const archiveBytes = readFileSync(archivePath)
    const sha = createHash('sha256').update(archiveBytes).digest('hex')

    let checksumsBody = `${sha}  ${archiveName}\n`

    server = createServer((req, res) => {
      if (req.url === `/${archiveName}`) {
        res.writeHead(200, { 'Content-Type': 'application/gzip' })
        res.end(archiveBytes)
      } else if (req.url === '/checksums.txt') {
        res.writeHead(200, { 'Content-Type': 'text/plain' })
        res.end(checksumsBody)
      } else {
        res.writeHead(404)
        res.end('not found')
      }
    })
    await new Promise((r) => server.listen(0, '127.0.0.1', r))
    const { port } = server.address()
    const baseUrl = `http://127.0.0.1:${port}`

    // 1. Valid checksum installs executable devcove
    const binDirOk = join(work, 'bin-ok')
    await execFileAsync('sh', [installSh], {
      env: {
        ...process.env,
        DEVCOVE_BASE_URL: baseUrl,
        DEVCOVE_INSTALL_DIR: binDirOk,
        DEVCOVE_VERSION: 'v0.2.0',
      },
    })
    const installed = join(binDirOk, 'devcove')
    assert.equal(existsSync(installed), true)
    const out = execFileSync(installed, [], { encoding: 'utf8' }).trim()
    assert.equal(out, 'devcove mock ok')

    // 2. Corrupted checksum fails cleanly and writes nothing
    checksumsBody = `${'0'.repeat(64)}  ${archiveName}\n`
    const binDirBad = join(work, 'bin-bad')
    let failed = false
    try {
      await execFileAsync('sh', [installSh], {
        env: {
          ...process.env,
          DEVCOVE_BASE_URL: baseUrl,
          DEVCOVE_INSTALL_DIR: binDirBad,
          DEVCOVE_VERSION: 'v0.2.0',
        },
      })
    } catch {
      failed = true
    }
    assert.equal(failed, true, 'install.sh must fail when SHA256 mismatches')
    assert.equal(existsSync(join(binDirBad, 'devcove')), false)
  } finally {
    if (server) await new Promise((r) => server.close(r))
    rmSync(work, { recursive: true, force: true })
  }
})

test('homebrew generator outputs valid Ruby Formula and Cask with exact SHA256s', () => {
  const work = mkdtempSync(join(tmpdir(), 'devcove-hb-test-'))
  try {
    const checksums = join(work, 'checksums.txt')
    const h = (c) => c.repeat(64)
    writeFileSync(
      checksums,
      [
        `${h('1')}  devcove-aarch64-apple-darwin.tar.gz`,
        `${h('2')}  devcove-x86_64-apple-darwin.tar.gz`,
        `${h('3')}  devcove-x86_64-unknown-linux-gnu.tar.gz`,
        `${h('4')}  devcove-aarch64-unknown-linux-gnu.tar.gz`,
        `${h('5')}  Devcove_0.2.0_aarch64.dmg`,
        `${h('6')}  Devcove_0.2.0_x64.dmg`,
      ].join('\n') + '\n',
    )

    const outDir = join(work, 'tap')
    execFileSync(
      process.execPath,
      [hbGenerator, '--version', '0.2.0', '--checksums', checksums, '--out', outDir],
      { cwd: repoRoot, stdio: 'pipe' },
    )

    const formulaPath = join(outDir, 'Formula', 'devcove.rb')
    const caskPath = join(outDir, 'Casks', 'devcove.rb')
    const formula = readFileSync(formulaPath, 'utf8')
    const cask = readFileSync(caskPath, 'utf8')

    assert.match(formula, /version "0\.2\.0"/)
    assert.match(formula, new RegExp(h('1')))
    assert.match(formula, new RegExp(h('2')))
    assert.match(formula, new RegExp(h('3')))
    assert.match(formula, new RegExp(h('4')))
    assert.match(formula, /hailong289\/multi-php-docker\/releases\/download\/v0\.2\.0\//)

    assert.match(cask, /version "0\.2\.0"/)
    assert.match(cask, new RegExp(h('5')))
    assert.match(cask, new RegExp(h('6')))
    assert.match(cask, /app "Devcove\.app"/)
    assert.match(cask, /com\.apple\.quarantine/)

    // Validate Ruby syntax when ruby is available
    try {
      execFileSync('ruby', ['-c', formulaPath], { stdio: 'pipe' })
      execFileSync('ruby', ['-c', caskPath], { stdio: 'pipe' })
    } catch (err) {
      if (err.code !== 'ENOENT') throw err
    }
  } finally {
    rmSync(work, { recursive: true, force: true })
  }
})
