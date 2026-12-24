import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { fileURLToPath, URL } from 'node:url'
import { readFileSync, readdirSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { gzipSync } from 'node:zlib'

// No gzip in front of router.php; write .gz next to each text asset and router.php sends it to gzip-capable browsers.
const gzipAssets = {
  name: 'gzip-assets',
  apply: 'build',
  closeBundle() {
    const dir = fileURLToPath(new URL('../public/assets', import.meta.url))
    for (const file of readdirSync(dir)) {
      if (!/\.(js|css|svg|json)$/.test(file)) continue
      const raw = readFileSync(join(dir, file))
      if (raw.length > 1024) writeFileSync(join(dir, file) + '.gz', gzipSync(raw, { level: 9 }))
    }
  },
}

export default defineConfig({
  base: '/server-manage/',
  plugins: [vue(), gzipAssets],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  server: {
    proxy: {
      '/server-manage/api': {
        target: 'http://127.0.0.1:8080',
        rewrite: (path) => path.replace(/^\/server-manage/, ''),
        timeout: 0,
        proxyTimeout: 0,
      },
      '/api': 'http://127.0.0.1:8080',
    },
  },
  optimizeDeps: {
    include: ['monaco-editor/esm/vs/editor/editor.api'],
  },
  worker: {
    format: 'es',
  },
  build: {
    outDir: '../public',
    emptyOutDir: true,
    assetsDir: 'assets',
    chunkSizeWarningLimit: 2000,
  },
})
