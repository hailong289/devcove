import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiGet, apiRelativeUrl, apiSend, setCsrfToken } from '../api'
import { applySessionPayload, authState } from '../lib/authState'
import { hostsSetupCommand, launchHostsWriteProtocol, newHostsWriteToken } from '../lib/hostsProtocol'
import { HOSTS_WRITE_TIMEOUT_MS, hostsWritePollState } from '../lib/hostsWriteWait'
import { composeLocalDomain, parseLocalDomain } from '../lib/localDomain'
import { addToast, toastSeverityFromType } from '../lib/toast'
import { confirmDialog } from '../lib/confirm'
import { SOURCE_PREFIX } from '../lib/frameworkPaths'
import { setInfraHostPorts } from '../lib/infraConnectionDetails'

const STATUS_STREAM_PATH = '/api/status/stream'
const STATUS_STREAM_EVENTS = ['servers', 'nginx', 'hosts', 'php', 'infra', 'supervisor']
const STATUS_FALLBACK_MS = 5000

/** @type {EventSource|null} */
let statusStreamSource = null
let statusStreamsWanted = false
let statusStreamScope = 'all'
let statusFallbackTimer = null
/** @type {Set<(payload: object) => void>} */
const hostsStreamWaiters = new Set()

const reloadMessageKeys = {
  'Nginx templates were generated and reloaded successfully.': 'reload.status.generated',
  'Nginx templates were synced and reloaded successfully.': 'reload.status.synced',
  'Could not generate Nginx templates. See runtime/nginx.reload.log.': 'reload.status.generate_failed',
  'Nginx configuration is invalid. Previous configuration was restored.': 'reload.status.invalid',
  'Nginx could not reload. Previous configuration was restored.': 'reload.status.failed',
}

const loading = ref(true)
const fatalError = ref('')
const editingKey = ref(null)
// Site just saved: SiteReadinessDialog (App.vue) follows it until it answers.
const readinessKey = ref('')
const fieldErrors = ref({})
const busy = ref(false)
const pendingAction = ref(null)
const modalOpen = ref(false)
const bootstrapped = ref(false)
const fullLoaded = ref(false)
const phpScreenLoaded = ref(false)
const infraScreenLoaded = ref(false)

const data = reactive({
  servers: {},
  php_versions: {},
  apply_command: '',
  nginx_status: null,
  nginx_management: null,
  hosts_status: null,
  hosts_extras: [],
  hosts_proxies: {},
  hosts_write_enabled: true,
  hosts_wildcard_tlds: [],
  host_project_path: '',
  pending_sync: false,
  php_controllers: { targets: {}, statuses: {} },
  infra_services: { targets: {}, statuses: {}, compose_files: [] },
  supervisor_services: { targets: {}, statuses: {} },
  apache_ports: { http_port: 8081, https_port: 8443 },
  source_dir: './server/source',
  host_project_path: '',
})

watch(() => data.infra_services?.targets, setInfraHostPorts, { immediate: true })

const form = reactive({
  app_name: '',
  domain_name: '',
  server_path: `${SOURCE_PREFIX}/`,
  php_version: 'php-8.5',
  web_server: 'nginx',
  env_file: '',
  enabled: true,
  ssl_enabled: false,
  ssl_certificate: '',
  ssl_private_key: '',
})

const domainForm = reactive({
  domain_label: '',
  domain_tld: '.test',
  domain_custom: '',
  proxy_url: '',
  // Opened from the forwards list: a URL is required.
  forward: false,
})
const domainModalOpen = ref(false)
const domainModalMode = ref('add')
const domainEditingKey = ref(null)
const domainFieldErrors = ref({})
/** Domains just removed. Hides a row if a stale status payload puts the name back. */
const suppressedDomains = ref({})
const DOMAIN_SUPPRESS_MS = 8000
/** Domain delete waiting on the admin password. Cancel restores this name. */
let domainDeleteRollback = null
/** Keeps the domain row on screen, with a loading state, until hosts write finishes. */
const domainDeleteHold = ref(null)

function hostsStatusMatchesRollback(status) {
  if (!domainDeleteRollback || !status) return false
  const want = String(domainDeleteRollback.requestId || '').toLowerCase()
  const got = String(status.request_id || '').toLowerCase()
  if (!want || !got) return false
  return want === got
}

function keepHeldServerDomain(servers) {
  const hold = domainDeleteHold.value
  if (!hold?.serverKey || !servers?.[hold.serverKey]) return servers
  const current = servers[hold.serverKey]
  if (String(current?.DOMAIN_NAME || '').trim()) return servers
  return {
    ...servers,
    [hold.serverKey]: { ...current, DOMAIN_NAME: hold.domain_name },
  }
}

function keepHeldHostsExtra(extras) {
  const hold = domainDeleteHold.value
  if (!hold || hold.serverKey || !hold.domain_name) return extras
  const list = Array.isArray(extras) ? extras : []
  if (list.some((item) => String(item).toLowerCase() === hold.domain_name)) return list
  return [...list, hold.domain_name]
}

function releaseHeldDomain() {
  const hold = domainDeleteHold.value
  if (!hold) return
  domainDeleteHold.value = null
  if (hold.serverKey && data.servers?.[hold.serverKey]) {
    data.servers = {
      ...data.servers,
      [hold.serverKey]: { ...data.servers[hold.serverKey], DOMAIN_NAME: '' },
    }
  }
  if (!hold.serverKey && Array.isArray(data.hosts_extras)) {
    data.hosts_extras = data.hosts_extras.filter(
      (item) => String(item).toLowerCase() !== hold.domain_name,
    )
  }
  suppressDomain(hold.domain_name)
}

function suppressDomain(name) {
  const key = String(name || '').trim().toLowerCase()
  if (!key) return
  const token = (suppressedDomains.value[key] || 0) + 1
  suppressedDomains.value = { ...suppressedDomains.value, [key]: token }
  setTimeout(() => {
    if (suppressedDomains.value[key] !== token) return
    const next = { ...suppressedDomains.value }
    delete next[key]
    suppressedDomains.value = next
  }, DOMAIN_SUPPRESS_MS)
}

function releaseDomain(name) {
  const key = String(name || '').trim().toLowerCase()
  if (!key || !Object.prototype.hasOwnProperty.call(suppressedDomains.value, key)) return
  const next = { ...suppressedDomains.value }
  delete next[key]
  suppressedDomains.value = next
}

const hostsManualOpen = ref(false)
const hostsManual = ref(null)
const hostsProgress = ref(null)
const pullProgress = ref(null)
let pullProgressTimer = null
let pullPollInFlight = null
let bootstrapInFlight = null
let phpScreenInFlight = null
let infraScreenInFlight = null

const PULL_TRACKED_ACTIONS = new Set(['create', 'pull-recreate', 'recreate', 'install-version', 'install-ext', 'uninstall-ext'])
const PULL_PROGRESS_POLL_MS = 2000

export function useManager() {
  const { t } = useI18n()

  const serverEntries = computed(() =>
    Object.entries(data.servers).map(([key, server]) => ({ key, server })),
  )

  const domainEntries = computed(() => {
    const states = data.hosts_status?.domains || {}
    const hidden = suppressedDomains.value
    const rows = []
    const seen = new Set()

    for (const [key, server] of Object.entries(data.servers)) {
      const domainName = (server.DOMAIN_NAME || '').toLowerCase()
      if (!domainName || hidden[domainName]) continue
      seen.add(domainName)
      rows.push({
        key,
        source: 'server',
        app_name: server.APP_NAME || '',
        domain_name: domainName,
        server,
        hosts_state: data.hosts_status
          ? states[domainName] || 'missing'
          : 'unknown',
      })
    }

    for (const domainName of data.hosts_extras || []) {
      const normalized = String(domainName || '').toLowerCase()
      if (!normalized || seen.has(normalized) || hidden[normalized]) continue
      seen.add(normalized)
      rows.push({
        key: `hosts:${normalized}`,
        source: 'hosts',
        app_name: '',
        domain_name: normalized,
        proxy_url: data.hosts_proxies?.[normalized] || '',
        hosts_state: data.hosts_status
          ? states[normalized] || 'missing'
          : 'unknown',
      })
    }

    const hold = domainDeleteHold.value
    if (
      hold?.domain_name
      && !seen.has(hold.domain_name)
      && !rows.some((row) => row.key === hold.key)
    ) {
      rows.push({
        key: hold.key,
        source: hold.source,
        app_name: hold.app_name,
        domain_name: hold.domain_name,
        hosts_state: data.hosts_status
          ? states[hold.domain_name] || 'missing'
          : 'unknown',
      })
    }

    return rows
  })

  function isDomainDeleteHolding(key) {
    return !!key && domainDeleteHold.value?.key === key
  }

  function trKey(key, params = {}) {
    if (!key) return ''
    return t(key, params)
  }

  /** Site URL including the host port of the site's web server (Nginx or Apache) when it is not the scheme default. */
  function siteUrl(domain, secure = false, server = null) {
    const ports = server?.WEB_SERVER === 'apache' ? data.apache_ports : data.nginx_management
    const port = Number(secure ? ports?.https_port : ports?.http_port)
    const fallback = secure ? 443 : 80
    const suffix = port && port !== fallback ? `:${port}` : ''
    return `${secure ? 'https' : 'http'}://${domain}${suffix}`
  }

  function translateApiError(error) {
    const payload = error?.payload?.error
    if (!payload?.key) return error?.message || t('error.load')
    return trKey(payload.key, payload.parameters || {})
  }

  function showToast(type, text) {
    if (!text) return
    addToast({
      severity: toastSeverityFromType(type),
      summary: text,
      life: 4200,
    })
  }

  function toastFromResult(result) {
    if (!result?.message_key) return
    const params = { ...(result.message_parameters || {}) }
    if (params.action) params.action = trKey(params.action)
    showToast('success', trKey(result.message_key, params))
  }

  function isPending(kind, meta = {}) {
    const current = pendingAction.value
    if (!current || current.kind !== kind) return false
    if (meta.key != null && current.key !== meta.key) return false
    if (meta.service != null && current.service !== meta.service) return false
    if (meta.action != null && current.action !== meta.action) return false
    if (meta.domain != null && current.domain !== meta.domain) return false
    if (meta.name != null && current.name !== meta.name) return false
    return true
  }

  function versionLabel(cfg) {
    if (!cfg) return ''
    return cfg.default ? `${cfg.label} (${t('php.default')})` : cfg.label
  }

  function applyBootstrap(payload) {
    applySubsystem('servers', payload)
    applySubsystem('nginx', payload)
    applySubsystem('hosts', payload)
    applySubsystem('php', payload)
    applySubsystem('infra', payload)
    applySubsystem('supervisor', payload)
    if (payload.profiles !== undefined) data.profiles = payload.profiles
    if (payload.host_project_path !== undefined) data.host_project_path = payload.host_project_path || ''
    if (payload.csrf_token) setCsrfToken(payload.csrf_token)
  }

  function applySubsystem(id, payload) {
    if (!payload || typeof payload !== 'object') return
    switch (id) {
      case 'servers':
        if (payload.servers) data.servers = keepHeldServerDomain(payload.servers)
        if (payload.php_versions) data.php_versions = payload.php_versions
        if (payload.profiles !== undefined) data.profiles = payload.profiles
        if (payload.apply_command !== undefined) data.apply_command = payload.apply_command || ''
        if (payload.apache_ports) data.apache_ports = payload.apache_ports
        if (payload.source_dir) data.source_dir = payload.source_dir
        break
      case 'nginx':
        if (payload.nginx_status !== undefined) data.nginx_status = payload.nginx_status
        if (payload.nginx_management !== undefined) {
          const next = payload.nginx_management
          data.nginx_management = {
            ...(data.nginx_management || {}),
            ...next,
            logs: next.logs
              ? {
                  ...(data.nginx_management?.logs || {}),
                  ...next.logs,
                }
              : data.nginx_management?.logs,
          }
        }
        break
      case 'hosts':
        if (payload.hosts_status !== undefined) data.hosts_status = payload.hosts_status
        if (payload.hosts_extras !== undefined) data.hosts_extras = keepHeldHostsExtra(payload.hosts_extras)
        if (payload.hosts_proxies !== undefined) data.hosts_proxies = payload.hosts_proxies || {}
        if (payload.hosts_write_enabled !== undefined) {
          data.hosts_write_enabled = payload.hosts_write_enabled !== false
        }
        if (payload.hosts_wildcard_tlds !== undefined) data.hosts_wildcard_tlds = payload.hosts_wildcard_tlds || []
        if (payload.host_project_path !== undefined) data.host_project_path = payload.host_project_path || ''
        if (payload.pending_sync !== undefined) data.pending_sync = !!payload.pending_sync
        if (hostsStatusMatchesRollback(payload.hosts_status)) {
          if (payload.hosts_status.status === 'success') {
            releaseHeldDomain()
            domainDeleteRollback = null
          } else if (
            payload.hosts_status.status === 'error'
            && payload.hosts_status.message_key === 'hosts.elevation_denied'
          ) {
            void restoreCancelledDomainDelete()
          }
        }
        for (const waiter of hostsStreamWaiters) waiter(payload)
        break
      case 'php':
        if (payload.php_controllers) data.php_controllers = payload.php_controllers
        break
      case 'infra':
        if (payload.infra_services) data.infra_services = payload.infra_services
        break
      case 'supervisor':
        if (payload.supervisor_services) data.supervisor_services = payload.supervisor_services
        break
      default:
        break
    }
  }

  function stopStatusFallback() {
    if (statusFallbackTimer) {
      clearInterval(statusFallbackTimer)
      statusFallbackTimer = null
    }
  }

  function startStatusFallback() {
    if (statusFallbackTimer || !statusStreamsWanted) return
    statusFallbackTimer = setInterval(() => {
      if (!statusStreamsWanted) return
      if (statusStreamScope === 'php') loadPhpScreen({ silent: true })
      else if (statusStreamScope === 'infra') loadInfraScreen({ silent: true })
      else loadBootstrap({ silent: true })
    }, STATUS_FALLBACK_MS)
  }

  function closeStatusStream() {
    if (statusStreamSource) {
      statusStreamSource.close()
      statusStreamSource = null
    }
  }

  function openStatusStream() {
    closeStatusStream()
    if (!statusStreamsWanted) return
    const path = statusStreamScope === 'php'
      ? '/api/status/php/stream'
      : statusStreamScope === 'infra'
        ? '/api/status/infra/stream'
        : STATUS_STREAM_PATH
    const es = new EventSource(apiRelativeUrl(path), { withCredentials: true })
    if (statusStreamScope === 'all') {
      for (const id of STATUS_STREAM_EVENTS) {
        es.addEventListener(id, (ev) => {
          try {
            applySubsystem(id, JSON.parse(ev.data))
            stopStatusFallback()
          } catch (_) {}
        })
      }
    } else {
      const scope = statusStreamScope
      es.onmessage = (ev) => {
        try {
          applySubsystem(scope, JSON.parse(ev.data))
          stopStatusFallback()
        } catch (_) {}
      }
    }
    es.addEventListener('reconnect', () => {
      closeStatusStream()
      if (statusStreamsWanted) openStatusStream()
    })
    es.onerror = () => {
      startStatusFallback()
    }
    statusStreamSource = es
  }

  function startStatusStreams(scope = 'all') {
    if (statusStreamsWanted && statusStreamScope === scope) return
    statusStreamScope = scope
    statusStreamsWanted = true
    stopStatusFallback()
    openStatusStream()
  }

  function stopStatusStreams() {
    statusStreamsWanted = false
    closeStatusStream()
    stopStatusFallback()
  }

  function versionFromContainer(container) {
    for (const [id, config] of Object.entries(data.php_versions)) {
      if (config.container === container) return id
    }
    return 'php-8.5'
  }

  function isServerEnabled(server) {
    return server?.ENABLED !== false && server?.ENABLED !== 0 && server?.ENABLED !== 'false' && server?.ENABLED !== '0'
  }

  function resetForm() {
    editingKey.value = null
    fieldErrors.value = {}
    form.app_name = ''
    form.domain_name = ''
    form.server_path = `${SOURCE_PREFIX}/`
    form.php_version = 'php-8.5'
    form.web_server = 'nginx'
    form.env_file = ''
    form.enabled = true
    form.ssl_enabled = false
    form.ssl_certificate = ''
    form.ssl_private_key = ''
  }

  function openAddModal() {
    resetForm()
    modalOpen.value = true
  }

  function closeModal() {
    modalOpen.value = false
    resetForm()
  }

  function startEdit(key) {
    const server = data.servers[key]
    if (!server) return
    editingKey.value = key
    fieldErrors.value = {}
    form.app_name = server.APP_NAME || ''
    form.domain_name = server.DOMAIN_NAME || ''
    form.server_path = server.SERVER_PATH || ''
    form.php_version = versionFromContainer(server.CONTAINER_PHP_VERSION || '')
    form.web_server = server.WEB_SERVER === 'apache' ? 'apache' : 'nginx'
    form.env_file = server.ENV_FILE || ''
    form.enabled = isServerEnabled(server)
    form.ssl_enabled = server.ssl_enabled === true || server.SSL_ENABLED === true
    form.ssl_certificate = ''
    form.ssl_private_key = ''
    modalOpen.value = true
  }

  async function loadBootstrap({ silent = false } = {}) {
    if (bootstrapInFlight) return bootstrapInFlight
    if (!silent) {
      loading.value = true
      fatalError.value = ''
    }
    bootstrapInFlight = (async () => {
      try {
        const payload = await apiGet('/api/bootstrap')
        applyBootstrap(payload)
        bootstrapped.value = true
        fullLoaded.value = true
        phpScreenLoaded.value = true
        infraScreenLoaded.value = true
      } catch (error) {
        if (!silent) {
          fatalError.value = translateApiError(error)
        }
      } finally {
        bootstrapInFlight = null
        if (!silent) {
          loading.value = false
        }
      }
    })()
    return bootstrapInFlight
  }

  function screenScope(routeName) {
    if (routeName === 'php-versions') return 'php'
    if (routeName === 'services') return 'infra'
    return 'all'
  }

  async function loadPhpScreen({ silent = false } = {}) {
    if (phpScreenInFlight) return phpScreenInFlight
    if (!silent) {
      loading.value = true
      fatalError.value = ''
    }
    phpScreenInFlight = (async () => {
      try {
        applySubsystem('php', await apiGet('/api/php-controllers'))
        bootstrapped.value = true
        phpScreenLoaded.value = true
      } catch (error) {
        if (!silent) fatalError.value = translateApiError(error)
      } finally {
        phpScreenInFlight = null
        if (!silent) loading.value = false
      }
    })()
    return phpScreenInFlight
  }

  async function loadInfraScreen({ silent = false } = {}) {
    if (infraScreenInFlight) return infraScreenInFlight
    if (!silent) {
      loading.value = true
      fatalError.value = ''
    }
    infraScreenInFlight = (async () => {
      try {
        const payload = await apiGet('/api/infra-services')
        applySubsystem('infra', payload)
        bootstrapped.value = true
        infraScreenLoaded.value = true
      } catch (error) {
        if (!silent) fatalError.value = translateApiError(error)
      } finally {
        infraScreenInFlight = null
        if (!silent) loading.value = false
      }
    })()
    return infraScreenInFlight
  }

  async function loadForRoute(routeName) {
    const scope = screenScope(routeName)
    if (scope === 'php') {
      return loadPhpScreen({ silent: phpScreenLoaded.value || fullLoaded.value })
    }
    if (scope === 'infra') {
      return loadInfraScreen({ silent: infraScreenLoaded.value || fullLoaded.value })
    }
    if (!fullLoaded.value) return loadBootstrap()
  }

  async function refreshForRoute(routeName) {
    const scope = screenScope(routeName)
    if (scope === 'php') return loadPhpScreen({ silent: true })
    if (scope === 'infra') return loadInfraScreen({ silent: true })
    return loadBootstrap({ silent: true })
  }

  async function saveServer(extra = {}) {
    busy.value = true
    pendingAction.value = { kind: 'save' }
    fieldErrors.value = {}
    try {
      const body = {
        app_name: form.app_name,
        domain_name: form.domain_name,
        server_path: form.server_path,
        php_version: form.php_version,
        web_server: form.web_server,
        env_file: form.env_file,
        enabled: form.enabled,
        ssl_enabled: !!form.ssl_enabled,
      }
      if (!editingKey.value && extra.framework) {
        body.framework = extra.framework
      }
      if (form.ssl_certificate) body.ssl_certificate = form.ssl_certificate
      if (form.ssl_private_key) body.ssl_private_key = form.ssl_private_key
      const result = editingKey.value
        ? await apiSend('PUT', `/api/servers/${editingKey.value}`, body)
        : await apiSend('POST', '/api/servers', body)
      if (result.bootstrap) applyBootstrap(result.bootstrap)
      toastFromResult(result)
      closeModal()
      if (result.key) readinessKey.value = result.key
      return result.key || ''
    } catch (error) {
      const fields = error.payload?.error?.fields || {}
      fieldErrors.value = Object.fromEntries(
        Object.entries(fields).map(([k, v]) => [k, trKey(v.key, v.parameters || {})]),
      )
      showToast('failure', translateApiError(error))
    } finally {
      busy.value = false
      pendingAction.value = null
    }
  }

  async function deleteServer(key, confirmKey = 'confirm.delete') {
    if (!(await confirmDialog(t(confirmKey), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return
    busy.value = true
    pendingAction.value = { kind: 'delete', key }
    try {
      const result = await apiSend('DELETE', `/api/servers/${key}`)
      if (result.bootstrap) applyBootstrap(result.bootstrap)
      toastFromResult(result)
      if (editingKey.value === key) closeModal()
      if (domainEditingKey.value === key) closeDomainModal()
    } catch (error) {
      showToast('failure', translateApiError(error))
    } finally {
      busy.value = false
      pendingAction.value = null
    }
  }

  async function regenerateSsl(key) {
    const server = data.servers[key]
    if (!server) return
    busy.value = true
    pendingAction.value = { kind: 'ssl-regenerate', key }
    try {
      const body = {
        app_name: server.APP_NAME || '',
        domain_name: server.DOMAIN_NAME || '',
        server_path: server.SERVER_PATH || '',
        php_version: versionFromContainer(server.CONTAINER_PHP_VERSION || ''),
        enabled: isServerEnabled(server),
        ssl_enabled: true,
      }
      const result = await apiSend('PUT', `/api/servers/${key}`, body)
      if (result.bootstrap) applyBootstrap(result.bootstrap)
      showToast('success', t('flash.ssl_regenerated'))
    } catch (error) {
      showToast('failure', translateApiError(error))
    } finally {
      busy.value = false
      pendingAction.value = null
    }
  }

  // Env file switch on the site list; the server keeps every field it is not sent and regenerates the vhost.
  async function setServerEnvFile(key, envFile) {
    const server = data.servers[key]
    if (!server || (server.ENV_FILE || '') === envFile) return
    busy.value = true
    pendingAction.value = { kind: 'env-file', key }
    try {
      const body = {
        app_name: server.APP_NAME || '',
        domain_name: server.DOMAIN_NAME || '',
        server_path: server.SERVER_PATH || '',
        php_version: versionFromContainer(server.CONTAINER_PHP_VERSION || ''),
        enabled: isServerEnabled(server),
        env_file: envFile,
      }
      const result = await apiSend('PUT', `/api/servers/${key}`, body)
      if (result.bootstrap) applyBootstrap(result.bootstrap)
      showToast('success', t('flash.env_file_switched', { file: envFile || '.env' }))
    } catch (error) {
      showToast('failure', translateApiError(error))
    } finally {
      busy.value = false
      pendingAction.value = null
    }
  }

  // Environment switch (site list) and environment dialog; omitted remotes are kept by the server,
  // which also reloads nginx itself. Returns true on success.
  async function setServerTarget(key, target, remotes) {
    const server = data.servers[key]
    if (!server || (!remotes && (server.TARGET || 'local') === target)) return true
    busy.value = true
    pendingAction.value = { kind: 'target', key }
    fieldErrors.value = {}
    try {
      const body = {
        app_name: server.APP_NAME || '',
        domain_name: server.DOMAIN_NAME || '',
        server_path: server.SERVER_PATH || '',
        php_version: versionFromContainer(server.CONTAINER_PHP_VERSION || ''),
        enabled: isServerEnabled(server),
        target,
      }
      if (remotes) body.remotes = remotes
      const result = await apiSend('PUT', `/api/servers/${key}`, body)
      if (result.bootstrap) applyBootstrap(result.bootstrap)
      showToast('success', remotes ? t('flash.env_saved') : t('flash.target_switched', { target: target === 'local' ? 'Local' : target }))
      return true
    } catch (error) {
      const fields = error.payload?.error?.fields || {}
      fieldErrors.value = Object.fromEntries(
        Object.entries(fields).map(([k, v]) => [k, trKey(v.key, v.parameters || {})]),
      )
      showToast('failure', translateApiError(error))
      return false
    } finally {
      busy.value = false
      pendingAction.value = null
    }
  }

  async function toggleServerEnabled(key) {
    const server = data.servers[key]
    if (!server) return
    const currentlyEnabled = isServerEnabled(server)
    busy.value = true
    pendingAction.value = { kind: 'toggle', key }
    try {
      const body = {
        app_name: server.APP_NAME || '',
        domain_name: server.DOMAIN_NAME || '',
        server_path: server.SERVER_PATH || '',
        php_version: versionFromContainer(server.CONTAINER_PHP_VERSION || ''),
        enabled: !currentlyEnabled,
      }
      const result = await apiSend('PUT', `/api/servers/${key}`, body)
      if (result.bootstrap) applyBootstrap(result.bootstrap)
      showToast(
        'success',
        t(currentlyEnabled ? 'flash.server_disabled' : 'flash.server_enabled'),
      )
      try {
        await apiSend('POST', '/api/nginx/reload', {})
      } catch (reloadError) {
        showToast('failure', translateApiError(reloadError))
      }
    } catch (error) {
      showToast('failure', translateApiError(error))
    } finally {
      busy.value = false
      pendingAction.value = null
    }
  }

  async function restoreCancelledDomainDelete() {
    const pending = domainDeleteRollback
    if (!pending || pending.restoring) return
    pending.restoring = true
    domainDeleteRollback = null
    try {
      const result = await apiSend('POST', '/api/domains/restore', {
        domain_name: pending.domain,
        server_key: pending.serverKey || '',
      })
      if (result.bootstrap) applyBootstrap(result.bootstrap)
      else await loadBootstrap({ silent: true })
      domainDeleteHold.value = null
      showToast('failure', t('hosts.domain_delete_cancelled'))
    } catch (error) {
      showToast('failure', translateApiError(error))
    }
  }

  function armDomainDeleteRollback(domain, serverKey, requestId) {
    const name = String(domain || '').trim().toLowerCase()
    if (!name || !data.hosts_write_enabled) {
      domainDeleteRollback = null
      domainDeleteHold.value = null
      return
    }
    domainDeleteRollback = {
      domain: name,
      serverKey: serverKey || '',
      requestId: requestId || '',
      restoring: false,
    }
    domainDeleteHold.value = {
      key: serverKey || `hosts:${name}`,
      source: serverKey ? 'server' : 'hosts',
      app_name: serverKey ? (data.servers?.[serverKey]?.APP_NAME || '') : '',
      domain_name: name,
      serverKey: serverKey || '',
    }
  }

  async function deleteDomain(key) {
    if (!String(key).startsWith('hosts:')) {
      showToast('failure', t('error.hosts_only_delete'))
      return
    }
    const domain = String(key).slice('hosts:'.length)
    busy.value = true
    pendingAction.value = { kind: 'delete', key }
    const write = beginHostsWrite(domain)
    armDomainDeleteRollback(domain, '', write.token)
    try {
      const result = await apiSend('DELETE', `/api/domains/extra/${encodeURIComponent(domain)}`, {
        hosts_write_token: write.token,
      })
      if (domainEditingKey.value === key) closeDomainModal()
      if (result.bootstrap) applyBootstrap(result.bootstrap)
      else await loadBootstrap({ silent: true })
      if (data.hosts_write_enabled && !write.skip) {
        const outcome = await finishHostsWrite(result, { ...write, quietDeny: true })
        if (!outcome?.denied && outcome?.status?.status === 'success') {
          releaseHeldDomain()
          showToast('success', trKey(result.message_key || 'hosts.domain_removed'))
        }
      } else {
        domainDeleteRollback = null
        domainDeleteHold.value = null
        showToast('success', trKey(result.message_key || 'hosts.domain_removed'))
      }
    } catch (error) {
      domainDeleteRollback = null
      domainDeleteHold.value = null
      showToast('failure', translateApiError(error))
    } finally {
      busy.value = false
      pendingAction.value = null
    }
  }

  async function detachServerDomain(key) {
    const domainName = String(data.servers[key]?.DOMAIN_NAME || '').toLowerCase()
    busy.value = true
    pendingAction.value = { kind: 'delete', key }
    const write = beginHostsWrite(domainName)
    armDomainDeleteRollback(domainName, key, write.token)
    try {
      const result = await apiSend('DELETE', `/api/domains/${key}`, {
        hosts_write_token: write.token,
      })
      if (domainEditingKey.value === key) closeDomainModal()
      if (result.bootstrap) applyBootstrap(result.bootstrap)
      else await loadBootstrap({ silent: true })
      if (data.hosts_write_enabled && !write.skip) {
        const outcome = await finishHostsWrite(result, { ...write, quietDeny: true })
        if (!outcome?.denied && outcome?.status?.status === 'success') {
          releaseHeldDomain()
          showToast('success', trKey(result.message_key || 'hosts.domain_removed_keep_server'))
        }
      } else {
        domainDeleteRollback = null
        domainDeleteHold.value = null
        showToast('success', trKey(result.message_key || 'hosts.domain_removed_keep_server'))
      }
    } catch (error) {
      domainDeleteRollback = null
      domainDeleteHold.value = null
      showToast('failure', translateApiError(error))
    } finally {
      busy.value = false
      pendingAction.value = null
    }
  }

  async function removeDomainEntry(item) {
    if (!item?.key) return
    if (item.source === 'hosts') {
      await deleteDomain(item.key)
      return
    }
    await detachServerDomain(item.key)
  }

  async function reloadNginx() {
    busy.value = true
    pendingAction.value = { kind: 'reload' }
    const previousUpdatedAt = data.nginx_status?.updated_at || ''
    try {
      await apiSend('POST', '/api/nginx/reload', {})
      showToast('success', t('reload.waiting'))

      // The status stream (or its bootstrap fallback) brings the new nginx_status; no extra polling.
      let stop = null
      let timer = null
      const finish = () => {
        stop?.()
        clearTimeout(timer)
        busy.value = false
        pendingAction.value = null
      }
      const check = (updatedAt) => {
        if (!updatedAt || updatedAt === previousUpdatedAt) return false
        finish()
        const status = data.nginx_status
        const ok = status.status === 'success' || status.ok === true
        const raw = status.message || ''
        const key = reloadMessageKeys[raw]
        showToast(ok ? 'success' : 'failure', key ? t(key) : raw || t('reload.unknown'))
        return true
      }
      // The stream may already have delivered the result while the POST was in flight.
      if (check(data.nginx_status?.updated_at)) return
      stop = watch(() => data.nginx_status?.updated_at, check)
      timer = setTimeout(() => {
        finish()
        showToast('failure', t('reload.timeout'))
      }, 30000)
    } catch (error) {
      showToast('failure', translateApiError(error))
      busy.value = false
      pendingAction.value = null
    }
  }

  /** Queue a PHP container lifecycle action; status updates via bootstrap poll. */
  async function phpAction(service, action) {
    const target = data.php_controllers?.targets?.[service]
    if (action === 'delete') {
      if (!(await confirmDialog(t('services.delete_confirm', {
            service: target?.label || service,
            container: target?.container || service,
          }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return false
    }
    if (action === 'delete-image') {
      if (!(await confirmDialog(t('services.delete_image_confirm', {
            service: target?.label || service,
            image: target?.image || service,
          }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return false
    }
    pendingAction.value = { kind: 'php', service, action }
    try {
      const result = await apiSend('POST', `/api/php-controllers/${service}/${action}`, {})
      toastFromResult(result)
      if (result.php_controllers) data.php_controllers = result.php_controllers
      if (action === 'delete' || action === 'delete-image') {
        await loadPhpScreen({ silent: true })
        return true
      }
      await waitForPullProgress({
        runtime: 'php',
        service,
        action,
        label: target?.label || service,
      })
      return action === 'start' || (pullProgress.value?.state !== 'error' && !pullProgress.value?.failed)
    } catch (error) {
      showToast('failure', translateApiError(error))
      return false
    } finally {
      pendingAction.value = null
    }
  }

  /** Remove a catalog-added PHP version (compose files, container, and image). */
  async function removePhpVersion(service) {
    const target = data.php_controllers?.targets?.[service]
    if (!(await confirmDialog(t('php_controller.delete_version_confirm', {
      version: target?.label || service,
    }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return false
    pendingAction.value = { kind: 'php', service, action: 'delete-version' }
    try {
      const result = await apiSend('DELETE', `/api/php-controllers/${service}/version`, {})
      toastFromResult(result)
      if (result.php_controllers) data.php_controllers = result.php_controllers
      await loadPhpScreen({ silent: true })
      return true
    } catch (error) {
      showToast('failure', translateApiError(error))
      return false
    } finally {
      pendingAction.value = null
    }
  }

  /** Queue an infra container lifecycle action; status updates via bootstrap poll. */
  async function infraAction(service, action) {
    const target = data.infra_services?.targets?.[service]
    if (action === 'delete') {
      if (!(await confirmDialog(t('services.delete_confirm', {
            service: target?.label || service,
            container: target?.container || service,
          }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return
    }
    if (action === 'delete-image') {
      if (!(await confirmDialog(t('services.delete_image_confirm', {
            service: target?.label || service,
            image: target?.image || service,
          }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return
    }
    pendingAction.value = { kind: 'infra', service, action }
    try {
      const result = await apiSend('POST', `/api/infra-services/${service}/${action}`, {})
      toastFromResult(result)
      if (result.infra_services) data.infra_services = result.infra_services
      if (action === 'delete' || action === 'delete-image') return
      await waitForPullProgress({
        runtime: 'infra',
        service,
        action,
        label: target?.label || service,
      })
    } catch (error) {
      showToast('failure', translateApiError(error))
    } finally {
      pendingAction.value = null
    }
  }

  /** Queue a Supervisor container lifecycle action; status updates via bootstrap poll. */
  async function supervisorAction(service, action) {
    const target = data.supervisor_services?.targets?.[service]
    pendingAction.value = { kind: 'supervisor', service, action }
    try {
      const result = await apiSend('POST', `/api/supervisor/${service}/${action}`, {})
      toastFromResult(result)
      if (result.supervisor_services) data.supervisor_services = result.supervisor_services
      await waitForPullProgress({
        runtime: 'supervisor',
        service,
        action,
        label: target?.label || service,
      })
    } catch (error) {
      showToast('failure', translateApiError(error))
    } finally {
      pendingAction.value = null
    }
  }

  function openHostsDomainAdd({ forward = false } = {}) {
    domainForm.forward = forward === true
    domainModalMode.value = 'add'
    domainEditingKey.value = null
    domainFieldErrors.value = {}
    domainForm.domain_label = ''
    domainForm.domain_tld = '.test'
    domainForm.domain_custom = ''
    domainForm.proxy_url = ''
    domainModalOpen.value = true
  }

  function openDomainEdit(key) {
    const row = domainEntries.value.find((item) => item.key === key)
    if (!row) return
    domainModalMode.value = 'edit'
    domainEditingKey.value = key
    domainFieldErrors.value = {}
    const parsed = parseLocalDomain(row.domain_name || '')
    domainForm.domain_label = parsed.name
    domainForm.domain_tld = parsed.tld
    domainForm.domain_custom = parsed.custom
    domainForm.proxy_url = row.proxy_url || ''
    domainForm.forward = false
    domainModalOpen.value = true
  }

  function closeDomainModal() {
    domainModalOpen.value = false
    domainModalMode.value = 'add'
    domainEditingKey.value = null
    domainFieldErrors.value = {}
    domainForm.domain_label = ''
    domainForm.domain_tld = '.test'
    domainForm.domain_custom = ''
    domainForm.proxy_url = ''
    domainForm.forward = false
  }

  function closeHostsManual() {
    hostsManualOpen.value = false
  }

  function showHostsManual(manual) {
    if (!manual?.lines?.length) return
    hostsManual.value = manual
    hostsManualOpen.value = true
  }

  function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms))
  }

  function pullProgressLabel(runtime, service, composeFile) {
    if (runtime === 'compose') return composeFile || service
    if (runtime === 'infra') return data.infra_services?.targets?.[service]?.label || service
    if (runtime === 'php') return data.php_controllers?.targets?.[service]?.label || service
    if (runtime === 'supervisor') return data.supervisor_services?.targets?.[service]?.label || service
    return service
  }

  function pullProgressBootstrapState(job) {
    if (job.runtime === 'compose') {
      const row = data.infra_services?.compose_files?.find((file) => file.name === job.composeFile)
      return row?.state || 'busy'
    }
    if (job.runtime === 'infra') return infraServiceState(job.service)
    if (job.runtime === 'php') return phpServiceState(job.service)
    if (job.runtime === 'supervisor') return supervisorServiceState(job.service)
    return job.state || 'busy'
  }

  function pullProgressLogsUrl(job) {
    if (job.runtime === 'compose') {
      return `/api/infra-services/compose-files/${encodeURIComponent(job.composeFile)}/action-logs`
    }
    if (job.runtime === 'infra') {
      return `/api/infra-services/${job.service}/action-logs`
    }
    if (job.runtime === 'php') {
      return `/api/php-controllers/${job.service}/action-logs`
    }
    if (job.runtime === 'supervisor') {
      return `/api/supervisor/${job.service}/action-logs`
    }
    return null
  }

  function stopPullProgressTimer() {
    if (pullProgressTimer) {
      clearTimeout(pullProgressTimer)
      pullProgressTimer = null
    }
  }

  function resolvePullProgressState(job, liveState, logState) {
    if (liveState === 'busy' || logState === 'busy') {
      job.sawBusy = true
      return 'busy'
    }
    if (liveState === 'error' || logState === 'error') return 'error'
    const pending =
      (job.runtime === 'compose' &&
        pendingAction.value?.kind === 'compose-file' &&
        pendingAction.value?.name === job.composeFile) ||
      (job.runtime !== 'compose' &&
        pendingAction.value?.kind === job.runtime &&
        pendingAction.value?.service === job.service)
    if (pending && !job.sawBusy) return 'busy'
    return logState || liveState || 'busy'
  }

  async function refreshPullSubsystem(job, { full = false } = {}) {
    if (full) {
      await loadBootstrap({ silent: true })
      return
    }
    if (job.runtime === 'php') {
      await loadPhpScreen({ silent: true })
    } else if (job.runtime === 'infra' || job.runtime === 'compose') {
      await loadInfraScreen({ silent: true })
    } else if (statusFallbackTimer) {
      // Only fall back to full bootstrap if SSE is down and runtime has no dedicated light endpoint.
      await loadBootstrap({ silent: true })
    }
  }

  async function pollPullProgress({ refreshState = false } = {}) {
    if (pullPollInFlight) return pullPollInFlight
    const job = pullProgress.value
    if (!job) return

    pullPollInFlight = (async () => {
      try {
        if (refreshState) {
          await refreshPullSubsystem(job, { full: false })
        }
        const liveState = pullProgressBootstrapState(job)

        const url = pullProgressLogsUrl(job)
        let logState = ''
        if (url) {
          try {
            const result = await apiGet(url)
            const logs = result.logs || {}
            if (job.action === 'install-ext') {
              job.content = logs.extension_install_log || ''
            } else if (job.action === 'uninstall-ext') {
              job.content = logs.extension_uninstall_log || ''
            } else {
              job.content = logs.content || logs.recreate_log || logs.create_log || ''
            }
            if (logs.message_key === 'php_controller.action_failed') job.failed = true
            logState = logs.state || ''
          } catch (_) {
            // keep previous output
          }
        }

        const nextState = resolvePullProgressState(job, liveState, logState)
        job.state = nextState
        job.loading = false

        if (nextState !== 'busy' && job.finishedAt == null) {
          job.finishedAt = Date.now()
          // Extension callers toast their own result.
          if (job.minimized && job.action !== 'install-ext' && job.action !== 'uninstall-ext') {
            const failed = job.failed || nextState === 'error'
            showToast(
              failed ? 'failure' : 'success',
              t(failed ? 'progress.toast_failed' : 'progress.toast_done', { service: job.label }),
            )
          }
        }

        if (nextState !== 'busy') {
          stopPullProgressTimer()
        }
      } finally {
        pullPollInFlight = null
      }
    })()

    return pullPollInFlight
  }

  function schedulePullProgressPoll() {
    stopPullProgressTimer()
    const job = pullProgress.value
    if (!job || job.state !== 'busy' || job.dismissed) return
    pullProgressTimer = setTimeout(async () => {
      pullProgressTimer = null
      await pollPullProgress({ refreshState: Boolean(statusFallbackTimer) })
      schedulePullProgressPoll()
    }, PULL_PROGRESS_POLL_MS)
  }

  function startPullProgress({ runtime, service = '', action, label, composeFile = '', extension = '' }) {
    stopPullProgressTimer()
    pullProgress.value = {
      runtime,
      service,
      composeFile,
      action,
      extension,
      label: label || pullProgressLabel(runtime, service, composeFile),
      dismissed: false,
      minimized: false,
      startedAt: Date.now(),
      finishedAt: null,
      state: 'busy',
      content: '',
      loading: true,
      sawBusy: false,
    }
    pollPullProgress().then(() => schedulePullProgressPoll())
  }

  function dismissPullProgress() {
    const job = pullProgress.value
    if (!job) return
    // Closing a running job only minimizes it; polling keeps feeding the pill.
    if (job.state === 'busy' && !job.timedOut) {
      job.minimized = true
      return
    }
    job.dismissed = true
    stopPullProgressTimer()
  }

  function restorePullProgress() {
    if (pullProgress.value) pullProgress.value.minimized = false
  }

  async function waitForPullProgress(job) {
    if (!PULL_TRACKED_ACTIONS.has(job.action)) return

    startPullProgress(job)

    const deadline = Date.now() + 15 * 60_000
    while (Date.now() < deadline) {
      const current = pullProgress.value
      if (!current || current.state !== 'busy') break
      await sleep(PULL_PROGRESS_POLL_MS)
      // If dismissed, keep checking lightweight logs without hammering /api/bootstrap.
      if (current.dismissed) {
        await pollPullProgress({ refreshState: false })
      }
    }
    stopPullProgressTimer()
    await refreshPullSubsystem(job, { full: true })
    await pollPullProgress({ refreshState: false })
    // Gave up while still busy: nothing polls any more, so let the user close it.
    const last = pullProgress.value
    if (last?.state === 'busy') {
      last.timedOut = true
      last.finishedAt ??= Date.now()
    }
  }

  function waitForHostsStream({ previousUpdatedAt, requestId }) {
    if (!statusStreamsWanted) startStatusStreams()
    return new Promise((resolve) => {
      let settled = false
      let timer = null
      const finish = (outcome) => {
        if (settled) return
        settled = true
        hostsStreamWaiters.delete(onHosts)
        if (timer) clearTimeout(timer)
        resolve(outcome)
      }
      const onHosts = (payload) => {
        const status = payload?.hosts_status || null
        const pendingSync = !!payload?.pending_sync
        if (status?.message_key) {
          hostsProgress.value = {
            attempt: 0,
            maxAttempts: 0,
            message_key: status.message_key,
          }
        }
        const state = hostsWritePollState({
          status,
          pendingSync,
          previousUpdatedAt,
          requestId,
        })
        if (state === 'done') finish({ status, pendingSync: false })
      }
      hostsStreamWaiters.add(onHosts)
      timer = setTimeout(() => {
        finish({ status: data.hosts_status, pendingSync: !!data.pending_sync })
      }, HOSTS_WRITE_TIMEOUT_MS)
      onHosts({
        hosts_status: data.hosts_status,
        pending_sync: data.pending_sync,
      })
    })
  }

  // The host resolves these TLDs via the dns container (scripts/hosts/wildcard_dns.sh): no hosts line needed.
  function coveredByWildcard(domain) {
    const name = String(domain || '').toLowerCase()
    return name.includes('.') && (data.hosts_wildcard_tlds || []).includes(name.split('.').pop())
  }

  function beginHostsWrite(domain = '') {
    const previousUpdatedAt = data.hosts_status?.updated_at || null
    const token = newHostsWriteToken()
    const skip = coveredByWildcard(domain)
    const launched = data.hosts_write_enabled && !skip ? launchHostsWriteProtocol(window, token) : false
    return { token, launched, previousUpdatedAt, skip }
  }

  async function finishHostsWrite(result, write = {}) {
    const previousUpdatedAt = write.previousUpdatedAt || data.hosts_status?.updated_at || null
    const launched = !!write.launched
    if (result?.bootstrap) applyBootstrap(result.bootstrap)
    else if (result?.hosts_status) data.hosts_status = result.hosts_status

    hostsProgress.value = {
      attempt: 0,
      maxAttempts: 0,
      message_key: launched ? 'hosts.progress_protocol' : 'hosts.progress_starting',
    }

    try {
      const outcome = await waitForHostsStream({
        previousUpdatedAt,
        requestId: write.token,
      })
      const status = outcome?.status || null
      await loadBootstrap({ silent: true })
      data.pending_sync = !!outcome?.pendingSync || !!data.pending_sync

      if (status?.status === 'success') {
        data.pending_sync = false
        if (hostsStatusMatchesRollback(status)) domainDeleteRollback = null
        showToast('success', trKey(status.message_key || 'hosts.sync_success'))
        return { status, pendingSync: false }
      }

      if (status?.status === 'error' && status?.message_key === 'hosts.elevation_denied') {
        if (domainDeleteRollback) await restoreCancelledDomainDelete()
        else if (!write.quietDeny) showToast('failure', t('hosts.elevation_denied'))
        return { status, pendingSync: false, denied: true }
      }

      if (outcome?.pendingSync || data.pending_sync) {
        data.pending_sync = true
        showToast(
          'failure',
          launched
            ? t('hosts.protocol_pending')
            : t('hosts.protocol_required', { cmd: hostsSetupCommand(window, data.host_project_path) }),
        )
      }

      const manual = status?.manual || result?.manual || null
      if (manual?.lines?.length) {
        if (!(outcome?.pendingSync || data.pending_sync)) {
          showToast('failure', trKey(status?.message_key || 'hosts.manual_required'))
        }
        showHostsManual(manual)
        return
      }

      if (!(outcome?.pendingSync || data.pending_sync)) {
        showToast('failure', t('hosts.manual_required'))
      }
      if (result?.manual) showHostsManual(result.manual)
    } finally {
      hostsProgress.value = null
    }
  }

  async function saveDomain() {
    if (domainForm.forward && !domainForm.proxy_url.trim()) {
      domainFieldErrors.value = { proxy_url: t('domains.proxy_required') }
      return
    }
    busy.value = true
    pendingAction.value = { kind: 'domain-save' }
    domainFieldErrors.value = {}
    const mode = domainModalMode.value
    const editingKeySnapshot = domainEditingKey.value
    const domainName = composeLocalDomain(
      domainForm.domain_label,
      domainForm.domain_tld,
      domainForm.domain_custom,
    )
    const write = beginHostsWrite(domainName)
    try {
      let result
      const body = {
        domain_name: domainName,
        hosts_write_token: write.token,
      }
      // Only hosts-only domains proxy; a server's domain follows its own target.
      if (mode === 'add' || String(editingKeySnapshot).startsWith('hosts:')) body.proxy_url = domainForm.proxy_url.trim()
      if (mode === 'add') {
        result = await apiSend('POST', '/api/domains', body)
      } else if (String(editingKeySnapshot).startsWith('hosts:')) {
        const current = String(editingKeySnapshot).slice('hosts:'.length)
        result = await apiSend('PUT', `/api/domains/extra/${encodeURIComponent(current)}`, body)
      } else {
        result = await apiSend('PUT', `/api/domains/${editingKeySnapshot}`, body)
      }
      closeDomainModal()
      releaseDomain(body.domain_name)
      if (result.bootstrap) applyBootstrap(result.bootstrap)
      else await loadBootstrap({ silent: true })
      showToast('success', trKey(result.message_key || 'hosts.domain_added'))
      if (data.hosts_write_enabled && !write.skip) {
        await finishHostsWrite(result, write)
      }
    } catch (error) {
      const fields = error.payload?.error?.fields || {}
      domainFieldErrors.value = Object.fromEntries(
        Object.entries(fields).map(([k, v]) => [k, trKey(v.key, v.parameters || {})]),
      )
      showToast('failure', translateApiError(error))
    } finally {
      busy.value = false
      pendingAction.value = null
    }
  }

  async function writeDomainHostsAdmin(domainName) {
    const domain = String(domainName || '').toLowerCase()
    if (!domain) return
    busy.value = true
    pendingAction.value = { kind: 'hosts-admin', domain }
    const write = beginHostsWrite()
    try {
      const result = await apiSend('POST', '/api/hosts/sync', {
        force_admin: true,
        domain_name: domain,
        hosts_write_token: write.token,
      })
      data.pending_sync = !!result.pending_sync
      await finishHostsWrite(
        {
          ...result,
          manual: result.manual || data.hosts_status?.manual || null,
        },
        write,
      )
    } catch (error) {
      showToast('failure', translateApiError(error))
    } finally {
      busy.value = false
      pendingAction.value = null
    }
  }

  function hostsStateLabel(state) {
    const map = {
      synced: 'domains.state.synced',
      wildcard: 'domains.state.wildcard',
      missing: 'domains.state.missing',
      stale: 'domains.state.stale',
      unknown: 'domains.state.unknown',
    }
    return t(map[state] || 'domains.state.unknown')
  }

  function hostsStateClass(state) {
    if (state === 'synced') return 'state-running'
    if (state === 'missing' || state === 'stale') return 'state-busy'
    return ''
  }

  function hostsStatusText() {
    const status = data.hosts_status
    if (!status) return t('hosts.controller_unavailable')
    if (status.message_key) return trKey(status.message_key)
    return t('hosts.controller_unavailable')
  }

  function nginxStatusText() {
    const status = data.nginx_status
    if (!status) return ''
    const raw = status.message || ''
    const key = reloadMessageKeys[raw]
    return key ? t(key) : raw || t('reload.unknown')
  }

  function nginxStatusOk() {
    const status = data.nginx_status
    if (!status) return false
    if (typeof status.ok === 'boolean') return status.ok
    return status.status === 'success'
  }

  function stateClass(state) {
    if (state === 'running') return 'state-running'
    if (state === 'stopped') return 'state-stopped'
    if (state === 'error' || state === 'busy') return `state-${state}`
    if (state === 'not_created') return 'state-idle'
    return ''
  }

  function stateLabel(state) {
    const map = {
      running: 'php_controller.state_running',
      stopped: 'php_controller.state_stopped',
      not_created: 'php_controller.state_not_created',
      busy: 'php_controller.state_busy',
      error: 'php_controller.state_error',
    }
    return t(map[state] || 'php_controller.state_not_created')
  }

  /** True while any Docker-managed service reports busy (drives faster status polling). */
  const dockerStatusBusy = computed(() => {
    const groups = [data.php_controllers?.statuses, data.infra_services?.statuses, data.supervisor_services?.statuses]
    for (const statuses of groups) {
      if (!statuses) continue
      for (const row of Object.values(statuses)) {
        if (row?.state === 'busy') return true
      }
    }
    for (const file of data.infra_services?.compose_files || []) {
      if (file.state === 'busy') return true
    }
    const nginx = data.nginx_management
    if (nginx?.state === 'busy') return true
    return false
  })

  function phpServiceState(service) {
    return data.php_controllers.statuses[service]?.state || 'not_created'
  }

  function phpActionEnabled(service, action) {
    if (isPending('php', { service })) return false
    const state = phpServiceState(service)
    const target = data.php_controllers.targets[service]
    if (action === 'create') {
      return (state === 'not_created' || state === 'error') && target?.profile != null
    }
    if (action === 'recreate') {
      return (state === 'running' || state === 'stopped' || state === 'error') && target?.profile != null
    }
    if (action === 'delete') {
      return state === 'running' || state === 'stopped'
    }
    if (action === 'delete-image') {
      return (state === 'not_created' || state === 'error') && !!target?.image_present
    }
    if (state === 'busy' || state === 'error' || state === 'not_created') return false
    if (action === 'start') return state === 'stopped'
    if (action === 'stop' || action === 'restart') return state === 'running'
    return false
  }

  function showCreateHint(service, target) {
    const state = phpServiceState(service)
    return (state === 'not_created' || state === 'error') && target.profile !== null
  }

  function infraServiceState(service) {
    return data.infra_services.statuses[service]?.state || 'not_created'
  }

  function infraActionEnabled(service, action) {
    if (isPending('infra', { service })) return false
    const state = infraServiceState(service)
    const target = data.infra_services.targets[service]
    if (action === 'create') {
      return (state === 'not_created' || state === 'error') && target?.profile != null
    }
    if (action === 'pull-recreate') {
      return state === 'running' || state === 'stopped'
    }
    if (action === 'delete') {
      return state === 'running' || state === 'stopped'
    }
    if (action === 'delete-image') {
      return (state === 'not_created' || state === 'error') && !!target?.image_present
    }
    if (state === 'busy' || state === 'error' || state === 'not_created') return false
    if (action === 'start') return state === 'stopped'
    if (action === 'stop' || action === 'restart') return state === 'running'
    return false
  }

  function showInfraCreateHint(service, target) {
    const state = infraServiceState(service)
    return (state === 'not_created' || state === 'error') && target.profile !== null
  }

  function supervisorServiceState(service) {
    return data.supervisor_services.statuses[service]?.state || 'not_created'
  }

  function supervisorActionEnabled(service, action) {
    if (isPending('supervisor', { service })) return false
    const state = supervisorServiceState(service)
    if (action === 'create') return state === 'not_created' || state === 'error'
    if (state === 'busy' || state === 'error' || state === 'not_created') return false
    if (action === 'start') return state === 'stopped'
    if (action === 'stop' || action === 'restart') return state === 'running'
    return false
  }

  function composeYamlActionEnabled(item, action) {
    if (item?.runtime !== 'compose') return false
    if (isPending('compose-file', { name: item.name, action })) return false
    const state = item.state || 'not_created'
    if (action === 'create') return state === 'not_created' || state === 'error'
    if (action === 'recreate') return state === 'running' || state === 'stopped' || state === 'error'
    if (action === 'delete') return state === 'running' || state === 'stopped'
    if (action === 'delete-image') {
      return (state === 'not_created' || state === 'error') && !!item.image_present
    }
    if (state === 'busy' || state === 'error' || state === 'not_created') return false
    if (action === 'start') return state === 'stopped'
    if (action === 'stop' || action === 'restart') return state === 'running'
    return false
  }

  async function composeYamlAction(item, action) {
    if (item?.runtime !== 'compose') return
    const label = item.compose_services?.[0]?.name || item.name.replace(/\.ya?ml$/i, '')
    const container = item.container || item.compose_services?.[0]?.container || label
    if (action === 'delete') {
      if (!(await confirmDialog(t('services.delete_confirm', {
            service: label,
            container,
          }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return
    }
    if (action === 'delete-image') {
      if (!(await confirmDialog(t('services.delete_image_confirm', {
            service: label,
            image: item.image || label,
          }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return
    }
    pendingAction.value = { kind: 'compose-file', name: item.name, action }
    try {
      const result = await apiSend(
        'POST',
        `/api/infra-services/compose-files/${encodeURIComponent(item.name)}/${action}`,
        {},
      )
      toastFromResult(result)
      if (result.infra_services) data.infra_services = result.infra_services
      if (action === 'delete' || action === 'delete-image' || action === 'stop' || action === 'restart') {
        await loadInfraScreen({ silent: true })
        return result
      }
      await waitForPullProgress({
        runtime: 'compose',
        composeFile: item.name,
        action,
        label: item.name,
      })
      const deadline = Date.now() + 90_000
      while (Date.now() < deadline) {
        await loadInfraScreen({ silent: true })
        const row = data.infra_services?.compose_files?.find((file) => file.name === item.name)
        if ((row?.state || 'busy') !== 'busy') break
        await sleep(1500)
      }
      await loadInfraScreen({ silent: true })
      return result
    } catch (error) {
      showToast('failure', translateApiError(error))
    } finally {
      pendingAction.value = null
    }
  }

  function composeTabActionEnabled(item, action) {
    if (!item?.runtime) return false
    if (item.runtime === 'compose') {
      if (action === 'recreate') return composeYamlActionEnabled(item, 'recreate')
      return composeYamlActionEnabled(item, action)
    }
    if (!item.service) return false
    if (action === 'create') {
      if (item.runtime === 'infra') return infraActionEnabled(item.service, 'create')
      if (item.runtime === 'php') return phpActionEnabled(item.service, 'create')
      if (item.runtime === 'supervisor') return supervisorActionEnabled(item.service, 'create')
    }
    if (action === 'recreate') {
      if (item.runtime === 'php') return phpActionEnabled(item.service, 'recreate')
    }
    if (action === 'delete' || action === 'delete-image') {
      if (item.runtime === 'php') return phpActionEnabled(item.service, action)
    }
    if (action === 'start') {
      if (item.runtime === 'infra') return infraActionEnabled(item.service, 'start')
      if (item.runtime === 'supervisor') return supervisorActionEnabled(item.service, 'start')
    }
    if (action === 'pull-recreate' && item.runtime === 'infra' && item.pull_recreate) {
      return infraActionEnabled(item.service, 'pull-recreate')
    }
    return false
  }

  async function composeTabAction(item, action) {
    if (item.runtime === 'compose') return composeYamlAction(item, action)
    if (!item?.runtime || !item.service) return
    if (item.runtime === 'infra') return infraAction(item.service, action)
    if (item.runtime === 'php') return phpAction(item.service, action)
    if (item.runtime === 'supervisor') return supervisorAction(item.service, action)
  }

  function composeFileState(itemOrRuntime, service) {
    if (itemOrRuntime && typeof itemOrRuntime === 'object') {
      const item = itemOrRuntime
      if (item.runtime === 'compose') return item.state || 'not_created'
      if (!item.runtime || !item.service) return 'not_created'
      return composeFileState(item.runtime, item.service)
    }
    const runtime = itemOrRuntime
    if (runtime === 'infra') return infraServiceState(service)
    if (runtime === 'php') return phpServiceState(service)
    if (runtime === 'supervisor') return supervisorServiceState(service)
    return 'not_created'
  }

  function composeFileActionEnabled(item, action) {
    return composeTabActionEnabled(item, action)
  }

  async function composeFileAction(item, action) {
    return composeTabAction(item, action)
  }

  function showComposeCreateHint(item) {
    if (!item?.runtime) return false
    if (item.runtime === 'compose') {
      const state = item.state || 'not_created'
      return state === 'not_created' || state === 'error'
    }
    if (!item.service) return false
    const state = composeFileState(item)
    return state === 'not_created' || state === 'error'
  }

  return {
    siteUrl,
    loading,
    fatalError,
    editingKey,
    readinessKey,
    fieldErrors,
    busy,
    pendingAction,
    dockerStatusBusy,
    modalOpen,
    bootstrapped,
    data,
    form,
    domainForm,
    domainModalOpen,
    domainModalMode,
    domainEditingKey,
    domainFieldErrors,
    hostsManualOpen,
    hostsManual,
    hostsProgress,
    pullProgress,
    dismissPullProgress,
    restorePullProgress,
    serverEntries,
    domainEntries,
    isDomainDeleteHolding,
    versionLabel,
    loadBootstrap,
    loadForRoute,
    refreshForRoute,
    screenScope,
    startStatusStreams,
    stopStatusStreams,
    openAddModal,
    openHostsDomainAdd,
    closeModal,
    startEdit,
    saveServer,
    deleteServer,
    regenerateSsl,
    toggleServerEnabled,
    setServerTarget,
    setServerEnvFile,
    isServerEnabled,
    deleteDomain,
    removeDomainEntry,
    reloadNginx,
    phpAction,
    infraAction,
    supervisorAction,
    openDomainEdit,
    closeDomainModal,
    saveDomain,
    writeDomainHostsAdmin,
    closeHostsManual,
    showHostsManual,
    hostsStateLabel,
    hostsStateClass,
    hostsStatusText,
    nginxStatusText,
    nginxStatusOk,
    stateClass,
    stateLabel,
    phpServiceState,
    phpActionEnabled,
    removePhpVersion,
    waitForPullProgress,
    showCreateHint,
    infraServiceState,
    infraActionEnabled,
    showInfraCreateHint,
    supervisorServiceState,
    supervisorActionEnabled,
    composeFileState,
    composeFileActionEnabled,
    composeFileAction,
    composeYamlAction,
    composeYamlActionEnabled,
    composeTabAction,
    composeTabActionEnabled,
    showComposeCreateHint,
    isPending,
    showToast,
    translateApiError,
    applyBootstrap,
  }
}
