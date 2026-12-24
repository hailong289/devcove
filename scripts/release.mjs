#!/usr/bin/env node
// Bump Devcove version across CLI, Desktop, and lockfiles, commit, create annotated tag, and push.
// Usage:
//   ./scripts/release.mjs <X.Y.Z | vX.Y.Z | patch | minor | major> [--dry-run] [--no-push] [--allow-dirty]
// Examples:
//   ./scripts/release.mjs 26.0.1
//   ./scripts/release.mjs patch
//   ./scripts/release.mjs minor --no-push
//   ./scripts/release.mjs 26.0.1 --dry-run
import { execFileSync } from 'node:child_process'
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const repo = resolve(dirname(fileURLToPath(import.meta.url)), '..')

const VERSION_FILES = [
  'desktop/src-tauri/tauri.conf.json',
  'desktop/package.json',
  'desktop/package-lock.json',
  'cli/Cargo.toml',
  'crates/devcove-core/Cargo.toml',
  'desktop/src-tauri/Cargo.toml',
  'Cargo.lock',
]

const CARGO_LOCK_PACKAGES = ['devcove-cli', 'devcove-core', 'devcove-desktop']

function usage(exitCode = 0) {
  const out = exitCode === 0 ? console.log : console.error
  out(`Usage: ./scripts/release.mjs <version|patch|minor|major> [options]

Options:
  --dry-run      Show what would change without writing files or running git mutations
  --no-push      Update files, commit, and create local tag without pushing to origin
  --allow-dirty  Allow running with uncommitted changes (only version files are staged)
  -h, --help     Show this help message`)
  process.exit(exitCode)
}

function parseArgs(argv) {
  let target = ''
  let dryRun = false
  let noPush = false
  let allowDirty = false

  for (const arg of argv) {
    if (arg === '-h' || arg === '--help') usage(0)
    else if (arg === '--dry-run') dryRun = true
    else if (arg === '--no-push') noPush = true
    else if (arg === '--allow-dirty') allowDirty = true
    else if (arg.startsWith('-')) {
      console.error(`Unknown option: ${arg}`)
      usage(1)
    } else if (!target) {
      target = arg
    } else {
      console.error(`Unexpected argument: ${arg}`)
      usage(1)
    }
  }

  if (!target) {
    console.error('Missing version argument (e.g. 26.0.1, patch, minor, major).')
    usage(1)
  }

  return { target, dryRun, noPush, allowDirty }
}

function git(args, opts = {}) {
  return execFileSync('git', args, {
    cwd: repo,
    encoding: 'utf8',
    stdio: opts.inherit ? 'inherit' : ['ignore', 'pipe', 'pipe'],
  })
}

function resolveVersion(current, target) {
  const m = current.match(/^(\d+)\.(\d+)\.(\d+)/)
  if (!m) {
    throw new Error(`Current version "${current}" is not valid semver`)
  }
  const major = Number(m[1])
  const minor = Number(m[2])
  const patch = Number(m[3])

  if (target === 'patch') return `${major}.${minor}.${patch + 1}`
  if (target === 'minor') return `${major}.${minor + 1}.0`
  if (target === 'major') return `${major + 1}.0.0`

  const cleaned = target.replace(/^v/, '')
  if (!/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/.test(cleaned)) {
    throw new Error(`Invalid version "${target}". Expected X.Y.Z, patch, minor, or major.`)
  }
  return cleaned
}

function updateJsonVersion(relPath, version, { includeRootPackage = false } = {}) {
  const fullPath = join(repo, relPath)
  const raw = readFileSync(fullPath, 'utf8')
  const data = JSON.parse(raw)
  data.version = version
  if (includeRootPackage && data.packages && data.packages['']) {
    data.packages[''].version = version
  }
  const trailingNewline = raw.endsWith('\n') ? '\n' : ''
  return JSON.stringify(data, null, 2) + trailingNewline
}

function updateCargoTomlVersion(relPath, version) {
  const fullPath = join(repo, relPath)
  const raw = readFileSync(fullPath, 'utf8')
  let replaced = false
  const updated = raw.replace(
    /^(\[package\][\s\S]*?^version\s*=\s*")([^"]+)(")/m,
    (_m, pre, _old, post) => {
      replaced = true
      return `${pre}${version}${post}`
    },
  )
  if (!replaced) {
    throw new Error(`Could not find [package] version in ${relPath}`)
  }
  return updated
}

function updateCargoLockVersion(relPath, version) {
  const fullPath = join(repo, relPath)
  let content = readFileSync(fullPath, 'utf8')
  for (const pkg of CARGO_LOCK_PACKAGES) {
    const pattern = new RegExp(
      `(\\[\\[package\\]\\]\\r?\\nname = "${pkg}"\\r?\\nversion = ")([^"]+)(")`,
    )
    if (!pattern.test(content)) {
      throw new Error(`Could not find package "${pkg}" in ${relPath}`)
    }
    content = content.replace(pattern, `$1${version}$3`)
  }
  return content
}

function tagExistsLocally(tag) {
  try {
    git(['rev-parse', '-q', '--verify', `refs/tags/${tag}`])
    return true
  } catch {
    return false
  }
}

function main() {
  const { target, dryRun, noPush, allowDirty } = parseArgs(process.argv.slice(2))

  const tauriConfPath = join(repo, 'desktop/src-tauri/tauri.conf.json')
  const currentVersion = JSON.parse(readFileSync(tauriConfPath, 'utf8')).version
  const nextVersion = resolveVersion(currentVersion, target)
  const tag = `v${nextVersion}`

  const branch = git(['rev-parse', '--abbrev-ref', 'HEAD']).trim()
  const status = git(['status', '--porcelain']).trim()

  if (!dryRun && !allowDirty && status) {
    console.error('Working tree is not clean. Commit or stash your changes first (or pass --allow-dirty).')
    process.exit(1)
  }

  if (tagExistsLocally(tag)) {
    console.error(`Tag "${tag}" already exists locally. Delete it first (git tag -d ${tag}) or choose a new version.`)
    process.exit(1)
  }

  const updates = new Map()
  updates.set('desktop/src-tauri/tauri.conf.json', updateJsonVersion('desktop/src-tauri/tauri.conf.json', nextVersion))
  updates.set('desktop/package.json', updateJsonVersion('desktop/package.json', nextVersion))
  if (existsSync(join(repo, 'desktop/package-lock.json'))) {
    updates.set(
      'desktop/package-lock.json',
      updateJsonVersion('desktop/package-lock.json', nextVersion, { includeRootPackage: true }),
    )
  }
  updates.set('cli/Cargo.toml', updateCargoTomlVersion('cli/Cargo.toml', nextVersion))
  updates.set('crates/devcove-core/Cargo.toml', updateCargoTomlVersion('crates/devcove-core/Cargo.toml', nextVersion))
  updates.set('desktop/src-tauri/Cargo.toml', updateCargoTomlVersion('desktop/src-tauri/Cargo.toml', nextVersion))
  if (existsSync(join(repo, 'Cargo.lock'))) {
    updates.set('Cargo.lock', updateCargoLockVersion('Cargo.lock', nextVersion))
  }

  console.log(`Release: ${currentVersion} -> ${nextVersion} (tag ${tag}, branch ${branch})`)
  for (const [relPath, nextContent] of updates.entries()) {
    const oldContent = readFileSync(join(repo, relPath), 'utf8')
    const changed = oldContent !== nextContent
    console.log(`  ${changed ? 'update' : 'keep  '} ${relPath}`)
    if (!dryRun && changed) {
      writeFileSync(join(repo, relPath), nextContent)
    }
  }

  if (dryRun) {
    console.log('\n[dry-run] No files modified, no commit or tag created.')
    return
  }

  // Verify the two files checked by .github/workflows/release.yml match.
  const verifyDesktop = JSON.parse(readFileSync(tauriConfPath, 'utf8')).version
  const cliToml = readFileSync(join(repo, 'cli/Cargo.toml'), 'utf8')
  const verifyCli = cliToml.match(/^version\s*=\s*"([^"]+)"/m)?.[1]
  if (verifyDesktop !== nextVersion || verifyCli !== nextVersion) {
    throw new Error(`Version verification failed: desktop=${verifyDesktop}, cli=${verifyCli}, expected=${nextVersion}`)
  }

  const existingFiles = VERSION_FILES.filter((f) => existsSync(join(repo, f)))
  git(['add', '--', ...existingFiles])

  const staged = git(['diff', '--cached', '--name-only']).trim()
  if (staged) {
    git(['commit', '-m', `chore(release): ${tag}`], { inherit: true })
  } else {
    console.log('Version files already match target version; skipping version commit.')
  }

  git(['tag', '-a', tag, '-m', `Release ${tag}`], { inherit: true })
  console.log(`Created tag ${tag}`)

  if (noPush) {
    console.log(`\nSkipped push (--no-push). Push manually when ready:`)
    console.log(`  git push origin ${branch} && git push origin ${tag}`)
    return
  }

  git(['push', 'origin', branch], { inherit: true })
  git(['push', 'origin', tag], { inherit: true })
  console.log(`\nPushed ${branch} and tag ${tag} to origin.`)
}

main()
