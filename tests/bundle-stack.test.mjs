import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { existsSync, mkdtempSync, readFileSync, rmSync, statSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'

const repoRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const bundler = join(repoRoot, 'scripts', 'bundle-stack.mjs')

test('bundle-stack outputs matching dir and tar.gz with executable bits preserved', () => {
  const work = mkdtempSync(join(tmpdir(), 'devcove-bundle-test-'))
  try {
    const outDir = join(work, 'dir')
    const outTar = join(work, 'stack.tar.gz')
    const extracted = join(work, 'extracted')

    execFileSync(process.execPath, [bundler, '--dir', outDir, '--tar', outTar], {
      cwd: repoRoot,
      stdio: 'pipe',
    })

    const versionDir = readFileSync(join(outDir, '.stack-version'), 'utf8')
    assert.match(versionDir, /^[0-9a-f]{16}\n$/)
    assert.equal(existsSync(join(outDir, 'docker-compose.yml')), true)
    assert.equal(existsSync(join(outDir, 'server/manager/backend/tests')), false)

    // Extract tarball using system tar and compare contents + permissions
    execFileSync('mkdir', ['-p', extracted])
    execFileSync('tar', ['-xzf', outTar, '-C', extracted])

    const versionTar = readFileSync(join(extracted, '.stack-version'), 'utf8')
    assert.equal(versionTar, versionDir)
    assert.deepEqual(
      readFileSync(join(extracted, 'docker-compose.yml')),
      readFileSync(join(outDir, 'docker-compose.yml')),
    )
    assert.equal(existsSync(join(extracted, 'server/manager/backend/tests')), false)

    if (process.platform !== 'win32') {
      const shMode = statSync(join(extracted, 'scripts/docker/entrypoint.sh')).mode
      assert.notEqual(shMode & 0o111, 0, 'entrypoint.sh must keep executable bit in tar.gz')
    }

    // Reproducibility: a second tar build produces identical bytes
    const outTar2 = join(work, 'stack-2.tar.gz')
    execFileSync(process.execPath, [bundler, '--tar', outTar2], {
      cwd: repoRoot,
      stdio: 'pipe',
    })
    assert.deepEqual(readFileSync(outTar), readFileSync(outTar2))
  } finally {
    rmSync(work, { recursive: true, force: true })
  }
})
