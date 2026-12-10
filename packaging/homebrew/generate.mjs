#!/usr/bin/env node
// Generates Homebrew Formula/devcove.rb (CLI) and Casks/devcove.rb (Desktop App) from a release checksums.txt.
// Usage:
//   node packaging/homebrew/generate.mjs --version 0.1.0 --checksums checksums.txt --out homebrew-tap [--repo hailong289/multi-php-docker]
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join, resolve } from 'node:path'

function parseArgs(argv) {
  const opts = {
    version: '',
    checksums: '',
    out: '',
    repo: 'hailong289/multi-php-docker',
  }
  for (let i = 0; i < argv.length; i++) {
    const arg = argv[i]
    if (arg === '--version' && argv[i + 1]) opts.version = argv[++i].replace(/^v/, '')
    else if (arg === '--checksums' && argv[i + 1]) opts.checksums = resolve(argv[++i])
    else if (arg === '--out' && argv[i + 1]) opts.out = resolve(argv[++i])
    else if (arg === '--repo' && argv[i + 1]) opts.repo = argv[++i]
    else throw new Error(`Unknown argument: ${arg}`)
  }
  if (!opts.version || !opts.checksums || !opts.out) {
    throw new Error('Required arguments: --version <X.Y.Z> --checksums <file> --out <dir>')
  }
  return opts
}

function parseChecksums(file) {
  const map = new Map()
  for (const raw of readFileSync(file, 'utf8').split(/\r?\n/)) {
    const m = raw.trim().match(/^([0-9a-fA-F]{64})\s+\*?(.+)$/)
    if (m) {
      map.set(m[2].trim(), m[1].toLowerCase())
    }
  }
  return map
}

function requireHash(map, name) {
  const hash = map.get(name)
  if (!hash) {
    throw new Error(`Missing SHA256 for asset "${name}" in checksums file`)
  }
  return hash
}

function findDmg(map, suffix) {
  for (const [name, hash] of map.entries()) {
    if (name.endsWith(suffix) && name.endsWith('.dmg')) {
      return { name, hash }
    }
  }
  throw new Error(`Missing macOS DMG matching "*${suffix}" in checksums file`)
}

function renderFormula({ version, repo, hashes }) {
  const base = `https://github.com/${repo}/releases/download/v${version}`
  return `class Devcove < Formula
  desc "Zero-clone local PHP development environment powered by Docker"
  homepage "https://github.com/${repo}"
  version "${version}"
  license "MIT"

  on_macos do
    if Hardware::CPU.arm?
      url "${base}/devcove-aarch64-apple-darwin.tar.gz"
      sha256 "${hashes.macArm}"
    else
      url "${base}/devcove-x86_64-apple-darwin.tar.gz"
      sha256 "${hashes.macX64}"
    end
  end

  on_linux do
    if Hardware::CPU.arm? && Hardware::CPU.is_64_bit?
      url "${base}/devcove-aarch64-unknown-linux-gnu.tar.gz"
      sha256 "${hashes.linuxArm}"
    else
      url "${base}/devcove-x86_64-unknown-linux-gnu.tar.gz"
      sha256 "${hashes.linuxX64}"
    end
  end

  def install
    bin.install "devcove"
  end

  def caveats
    <<~EOS
      Devcove requires Docker (Docker Desktop, OrbStack, Colima, or Docker Engine).
      Initialize your PHP projects folder and start Server Manager:
        devcove init /path/to/your/projects
        devcove up
    EOS
  end

  test do
    assert_match "devcove #{version}", shell_output("#{bin}/devcove version")
  end
end
`
}

function renderCask({ version, repo, dmgArm, dmgX64 }) {
  const base = `https://github.com/${repo}/releases/download/v${version}`
  return `cask "devcove" do
  arch arm: "aarch64", intel: "x64"

  version "${version}"
  sha256 arm:   "${dmgArm.hash}",
         intel: "${dmgX64.hash}"

  url "${base}/Devcove_\#{version}_\#{arch}.dmg",
      verified: "github.com/${repo}/"
  name "Devcove"
  desc "Desktop manager for the Devcove Docker PHP development environment"
  homepage "https://github.com/${repo}"

  app "Devcove.app"

  caveats <<~EOS
    Devcove.app is currently ad-hoc signed (not notarized by Apple).
    If macOS Gatekeeper blocks the first launch, run:
      xattr -dr com.apple.quarantine "/Applications/Devcove.app"
  EOS
end
`
}

const opts = parseArgs(process.argv.slice(2))
const map = parseChecksums(opts.checksums)

const hashes = {
  macArm: requireHash(map, 'devcove-aarch64-apple-darwin.tar.gz'),
  macX64: requireHash(map, 'devcove-x86_64-apple-darwin.tar.gz'),
  linuxX64: requireHash(map, 'devcove-x86_64-unknown-linux-gnu.tar.gz'),
  linuxArm: requireHash(map, 'devcove-aarch64-unknown-linux-gnu.tar.gz'),
}

const dmgArm = findDmg(map, '_aarch64.dmg')
const dmgX64 = findDmg(map, '_x64.dmg')

const formulaDir = join(opts.out, 'Formula')
const caskDir = join(opts.out, 'Casks')
mkdirSync(formulaDir, { recursive: true })
mkdirSync(caskDir, { recursive: true })

writeFileSync(join(formulaDir, 'devcove.rb'), renderFormula({ version: opts.version, repo: opts.repo, hashes }))
writeFileSync(join(caskDir, 'devcove.rb'), renderCask({ version: opts.version, repo: opts.repo, dmgArm, dmgX64 }))

console.log(`Generated Homebrew Formula & Cask for v${opts.version} → ${opts.out}`)
