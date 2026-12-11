/** Shared document-root prefix for every PHP version. */
export const SOURCE_PREFIX = '/var/www/source'

/** Document-root presets for common PHP frameworks. */

/** @typedef {{ id: string, suffix: string | null }} FrameworkPreset */

/** Relative log path from the project directory. Empty means the user must set one. */
export const LOG_PRESETS = {
  laravel: 'storage/logs',
  symfony: 'var/log',
  codeigniter: 'writable/logs',
  yii: 'runtime/logs',
  cakephp: 'logs',
  wordpress: 'wp-content/debug.log',
  slim: '',
  drupal: '',
  plain: '',
  custom: '',
}

/** Shell command that scaffolds a new project in the (empty) current directory. */
const CREATE_COMMANDS_BASE = {
  laravel: 'composer create-project --no-interaction laravel/laravel .',
  symfony: 'composer create-project --no-interaction symfony/skeleton .',
  wordpress: 'curl -fsSL https://wordpress.org/latest.tar.gz | tar xz --strip-components=1',
  codeigniter: 'composer create-project --no-interaction codeigniter4/appstarter .',
  yii: 'composer create-project --no-interaction yiisoft/yii2-app-basic .',
  cakephp: 'composer create-project --no-interaction cakephp/app .',
  slim: 'composer create-project --no-interaction slim/slim-skeleton .',
  drupal: 'composer create-project --no-interaction drupal/recommended-project .',
}

const RUNTIME_DIRS = {
  laravel: ['storage', 'bootstrap/cache', 'database'],
  symfony: ['var'],
  wordpress: ['wp-content/uploads'],
  codeigniter: ['writable'],
  yii: ['runtime', 'web/assets'],
  cakephp: ['tmp', 'logs'],
  slim: ['var'],
  drupal: ['web/sites/default/files'],
}

const PREPARE_RUNTIME_DIRS = {
  laravel: 'mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache database && touch database/database.sqlite',
  symfony: 'mkdir -p var/cache var/log',
  wordpress: 'mkdir -p wp-content/uploads',
  codeigniter: 'mkdir -p writable/cache writable/logs writable/session writable/uploads',
  yii: 'mkdir -p runtime web/assets',
  cakephp: 'mkdir -p tmp/cache/models tmp/cache/persistent tmp/cache/views logs',
  slim: 'mkdir -p var',
  drupal: 'mkdir -p web/sites/default/files',
}

function grantRuntimePermissions(directories) {
  const list = directories.join(' ')
  return `for dir in ${list}; do if [ -d "$dir" ]; then chown -R www-data:www-data "$dir" 2>/dev/null || true; chmod -R a+rwX "$dir" || exit 1; fi; done`
}

export const CREATE_COMMANDS = Object.fromEntries(
  Object.entries(CREATE_COMMANDS_BASE).map(([framework, command]) => {
    const prepare = PREPARE_RUNTIME_DIRS[framework]
    const permissions = grantRuntimePermissions(RUNTIME_DIRS[framework] || [])
    return [framework, [command, prepare, permissions].filter(Boolean).join(' && ')]
  }),
)

/** @type {FrameworkPreset[]} */
export const FRAMEWORK_PRESETS = [
  { id: 'laravel', suffix: '/public' },
  { id: 'symfony', suffix: '/public' },
  { id: 'wordpress', suffix: '' },
  { id: 'codeigniter', suffix: '/public' },
  { id: 'yii', suffix: '/web' },
  { id: 'cakephp', suffix: '/webroot' },
  { id: 'slim', suffix: '/public' },
  { id: 'drupal', suffix: '/web' },
  { id: 'plain', suffix: '' },
  { id: 'custom', suffix: null },
]

const KNOWN_DOC_ROOTS = ['webroot', 'public', 'web']

export function frameworkById(id) {
  return FRAMEWORK_PRESETS.find((item) => item.id === id) || FRAMEWORK_PRESETS[FRAMEWORK_PRESETS.length - 1]
}

/** App folder name from form app_name (fallback slug). */
export function appFolderName(appName, fallback = 'my-app') {
  const raw = String(appName || '').trim()
  if (!raw) return fallback
  const cleaned = raw
    .replace(/[^a-zA-Z0-9._-]+/g, '-')
    .replace(/^-+|-+$/g, '')
  return cleaned || fallback
}

/**
 * @param {string} sourcePrefix e.g. /var/www/source
 * @param {string} appName
 * @param {string} frameworkId
 */
export function buildServerPath(sourcePrefix, appName, frameworkId) {
  const preset = frameworkById(frameworkId)
  if (preset.suffix === null) return null
  const prefix = String(sourcePrefix || '').replace(/\/+$/, '')
  const app = appFolderName(appName)
  return `${prefix}/${app}${preset.suffix}`
}

/** Project directory only (no document-root suffix). */
export function buildProjectDir(sourcePrefix, appName) {
  const prefix = String(sourcePrefix || '').replace(/\/+$/, '')
  return `${prefix}/${appFolderName(appName)}`
}

/** Relative document-root folder for a framework (`public`, `web`, or ``). */
export function buildDocRoot(frameworkId) {
  const preset = frameworkById(frameworkId)
  if (preset.suffix === null) return ''
  return String(preset.suffix).replace(/^\/+/, '')
}

export function joinServerPath(projectDir, docRoot) {
  const base = String(projectDir || '').replace(/\/+$/, '')
  const root = String(docRoot || '')
    .trim()
    .replace(/^\/+|\/+$/g, '')
  if (!base) return root ? `/${root}` : ''
  return root ? `${base}/${root}` : base
}

/**
 * Split SERVER_PATH into project directory + relative document root.
 * @param {string} serverPath
 */
export function splitServerPath(serverPath) {
  const path = String(serverPath || '').replace(/\/+$/, '')
  if (!path) return { projectDir: '', docRoot: '' }
  for (const root of KNOWN_DOC_ROOTS) {
    if (path.endsWith(`/${root}`)) {
      return {
        projectDir: path.slice(0, -(root.length + 1)),
        docRoot: root,
      }
    }
  }
  return { projectDir: path, docRoot: '' }
}

/**
 * Guess framework from an existing SERVER_PATH.
 * @param {string} serverPath
 * @param {string} sourcePrefix
 */
export function detectFramework(serverPath, sourcePrefix) {
  const path = String(serverPath || '').replace(/\/+$/, '')
  if (!path) return 'laravel'
  const prefix = String(sourcePrefix || '').replace(/\/+$/, '')
  let rel = path
  if (prefix && path.startsWith(prefix + '/')) {
    rel = path.slice(prefix.length)
  }
  if (rel.endsWith('/webroot')) return 'cakephp'
  if (rel.endsWith('/web')) return 'yii'
  if (rel.endsWith('/public')) return 'laravel'
  const parts = rel.replace(/^\/+/, '').split('/').filter(Boolean)
  if (parts.length === 1) return 'plain'
  return 'custom'
}

/** Host-relative hint under the repo: source/my-app/public */
/** Maps a container path under sourcePrefix to the host folder mounted there (SOURCE_DIR). */
export function hostPathFor(containerPath, sourcePrefix, hostSourceDir) {
  const path = String(containerPath || '')
  if (!path || !(path === sourcePrefix || path.startsWith(`${sourcePrefix}/`))) return path
  return String(hostSourceDir || '').replace(/\/+$/, '') + path.slice(sourcePrefix.length)
}
