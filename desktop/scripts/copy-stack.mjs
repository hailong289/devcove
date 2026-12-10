// Copies the Docker stack (tracked files only) into src-tauri/stack, which the app bundles as a resource.
// Runs before every `tauri build` / `tauri dev` (see tauri.conf.json).
import { execFileSync } from 'node:child_process'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const desktop = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const repo = resolve(desktop, '..')
const bundler = join(repo, 'scripts', 'bundle-stack.mjs')
const out = join(desktop, 'src-tauri', 'stack')

execFileSync(process.execPath, [bundler, '--dir', out], { cwd: repo, stdio: 'inherit' })
