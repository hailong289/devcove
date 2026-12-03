<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import Button from 'primevue/button'
import Popover from 'primevue/popover'
import Checkbox from 'primevue/checkbox'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Select from 'primevue/select'
import SelectButton from 'primevue/selectbutton'
import Tag from 'primevue/tag'
import ActionMenu from '../components/ActionMenu.vue'
import SiteTunnelDialog from '../components/SiteTunnelDialog.vue'
import { useManager } from '../composables/useManager'
import HomePinnedSection from '../components/HomePinnedSection.vue'
import DomainNameCombobox from '../components/DomainNameCombobox.vue'
import { apiGet, apiSend } from '../api'
import { confirmDialog } from '../lib/confirm'
import {
  FRAMEWORK_PRESETS,
  SOURCE_PREFIX,
  buildDocRoot,
  buildProjectDir,
  buildServerPath,
  detectFramework,
  joinServerPath,
  splitServerPath,
} from '../lib/frameworkPaths'

const { t } = useI18n()
const router = useRouter()
const {
  loading,
  busy,
  modalOpen,
  editingKey,
  fieldErrors,
  data,
  form,
  serverEntries,
  versionLabel,
  openAddModal,
  closeModal,
  startEdit,
  saveServer,
  showToast,
  deleteServer,
  regenerateSsl,
  toggleServerEnabled,
  setServerTarget,
  isServerEnabled,
  reloadNginx,
  nginxStatusText,
  nginxStatusOk,
  isPending,
  phpServiceState,
  stateLabel,
  siteUrl,
  readinessKey,
  translateApiError,
  applyBootstrap,
} = useManager()

const frameworkId = ref('laravel')
const siteHealth = ref({})
// One shared popover for the "IP" toolbar button; ipItem is the row it was opened from.
const ipPopover = ref(null)
const ipItem = ref(null)
const ipList = computed(() => {
  const item = ipItem.value
  const row = item ? siteHealth.value[item.key] : null
  if (!row) return []
  const web = String(item.server.WEB_SERVER).toLowerCase() === 'apache' ? 'apache_container' : 'nginx_container'
  return [
    { label: web, ip: row.web_ip },
    { label: item.server.CONTAINER_PHP_VERSION, ip: row.php_ip },
  ].filter((entry) => entry.ip)
})

function toggleIps(event, item) {
  ipItem.value = item
  ipPopover.value?.toggle(event)
}

async function copyIp(ip) {
  try {
    await navigator.clipboard.writeText(ip)
    showToast('success', t('servers.ip_copied', { ip }))
  } catch {
    showToast('failure', t('tunnel.copy_failed'))
  }
}
let healthTimer = 0
const pathTouched = ref(false)
const projectDir = ref('')
const docRoot = ref('public')

function openTerminal(item) {
  router.push({ name: 'terminal', params: { serverKey: item.key } })
}

function openSourceLogs(item) {
  router.push({ name: 'source-logs', params: { serverKey: item.key } })
}

function serverPhpState(server) {
  const container = server?.CONTAINER_PHP_VERSION || ''
  if (!container) return 'not_created'
  const match = Object.entries(data.php_versions || {}).find(
    ([, config]) => config?.container === container,
  )
  if (!match) return 'not_created'
  return phpServiceState(match[0])
}

function serverPhpRunning(server) {
  return serverPhpState(server) === 'running'
}

const sourcePrefix = computed(() => SOURCE_PREFIX)

const nginxReloadAvailable = computed(() => data.nginx_management?.state === 'running')

const frameworkHint = computed(() => {
  const key = `form.framework_hint.${frameworkId.value}`
  const translated = t(key)
  return translated === key ? t('form.framework_hint.custom') : translated
})

const pathExample = computed(() => {
  const joined = joinServerPath(projectDir.value, docRoot.value)
  if (joined) return joined
  if (frameworkId.value === 'custom') return form.server_path || '—'
  return buildServerPath(sourcePrefix.value, form.app_name, frameworkId.value) || '—'
})

const hostExample = computed(() => {
  const joined = joinServerPath(projectDir.value, docRoot.value)
  const container =
    joined ||
    (frameworkId.value === 'custom'
      ? form.server_path
      : buildServerPath(sourcePrefix.value, form.app_name, frameworkId.value)) ||
    ''
  return String(container).replace(/^\/var\/www\//, '') || '—'
})

const webServerOptions = [
  { label: 'Nginx', value: 'nginx' },
  { label: 'Apache', value: 'apache' },
]

const phpOptions = computed(() =>
  Object.entries(data.php_versions || {}).map(([id, cfg]) => ({
    label: versionLabel(cfg),
    value: id,
  })),
)

// Local plus each environment that has a URL; empty when none is set up (no switch shown).
function targetOptions(server) {
  const names = Object.keys(server.REMOTES || {})
  return names.length ? [{ value: 'local', label: 'Local' }, ...names.map((name) => ({ value: name, label: name }))] : []
}

function remoteUrl(server) {
  return (server.TARGET && server.REMOTES?.[server.TARGET]) || ''
}

// Environment dialog: its own copy of the site's remotes, saved with setServerTarget.
const envKey = ref(null)
const envForm = reactive({ target: 'local', remotes: [] })
const envServer = computed(() => (envKey.value ? data.servers[envKey.value] : null))

function openEnv(key) {
  const server = data.servers[key]
  if (!server) return
  fieldErrors.value = {}
  envForm.target = server.TARGET || 'local'
  envForm.remotes = Object.entries(server.REMOTES || {}).map(([name, url]) => ({ name, url }))
  if (!envForm.remotes.length) envForm.remotes.push({ name: '', url: '' })
  envKey.value = key
}

async function saveEnv() {
  if (await setServerTarget(envKey.value, envForm.target, envForm.remotes)) envKey.value = null
}

function addRemote() {
  envForm.remotes.push({ name: '', url: '' })
}

// Same normalization as EnvConfig.
const remoteName = (name) => name.trim().toLowerCase()

const activeRemote = computed(() =>
  envForm.target === 'local' ? null : envForm.remotes.find((r) => remoteName(r.name) === envForm.target) || null,
)

// Renaming or removing the selected environment keeps the selection on that row (or falls back to Local).
function renameRemote(remote, name) {
  if (remote === activeRemote.value) envForm.target = remoteName(name) || 'local'
  remote.name = name
}

function removeRemote(index) {
  if (envForm.remotes[index] === activeRemote.value) envForm.target = 'local'
  envForm.remotes.splice(index, 1)
}

const frameworkOptions = computed(() =>
  FRAMEWORK_PRESETS.map((item) => ({
    label: t(`form.framework_${item.id}`),
    value: item.id,
  })),
)

function syncServerPathFromParts() {
  form.server_path = joinServerPath(projectDir.value, docRoot.value)
}

function applyFrameworkPath({ force = false } = {}) {
  if (frameworkId.value === 'custom') return
  if (pathTouched.value && !force) return
  projectDir.value = buildProjectDir(sourcePrefix.value, form.app_name)
  docRoot.value = buildDocRoot(frameworkId.value)
  syncServerPathFromParts()
}

function onFrameworkChange() {
  pathTouched.value = false
  applyFrameworkPath({ force: true })
}

function onPathPartsInput() {
  pathTouched.value = true
  frameworkId.value = 'custom'
  syncServerPathFromParts()
}

function openAdd() {
  frameworkId.value = 'laravel'
  pathTouched.value = false
  openAddModal()
  applyFrameworkPath({ force: true })
}

function openEdit(key) {
  startEdit(key)
  frameworkId.value = detectFramework(form.server_path, sourcePrefix.value)
  pathTouched.value = frameworkId.value === 'custom'
  const parts = splitServerPath(form.server_path)
  projectDir.value = parts.projectDir
  docRoot.value = parts.docRoot
}

watch(modalOpen, (open) => {
  if (!open) {
    frameworkId.value = 'laravel'
    pathTouched.value = false
    projectDir.value = ''
    docRoot.value = 'public'
    gitUrl.value = ''
    gitBranch.value = ''
    advancedOpen.value = false
    appNameTouched.value = false
  }
})

watch(
  [() => form.app_name, () => form.php_version, frameworkId],
  () => {
    if (!modalOpen.value) return
    applyFrameworkPath()
  },
)

function isSslEnabled(server) {
  return server?.ssl_enabled === true || server?.SSL_ENABLED === true
}

async function onSslFile(kind, event) {
  const file = event.target.files?.[0]
  const text = file ? await file.text() : ''
  if (kind === 'cert') form.ssl_certificate = text
  else form.ssl_private_key = text
}

// Optional repo cloned into the new site's folder through its terminal (git and composer live in the PHP image).
const gitUrl = ref('')
const gitBranch = ref('')
const GIT_URL = /^(https?:\/\/|ssh:\/\/|git@[\w.-]+:)\S+$/
const shellQuote = (value) => `'${value.replace(/'/g, `'\\''`)}'`

function cloneCommand() {
  const branch = gitBranch.value.trim()
  return `git clone ${branch ? `--branch ${shellQuote(branch)} ` : ''}-- ${shellQuote(gitUrl.value.trim())} . && if [ -f composer.json ]; then composer install; fi`
}

// Site type cards: the common frameworks; "other" opens a select with the rest (and custom paths).
const MAIN_TYPES = [
  { id: 'laravel', icon: 'pi pi-box', label: 'Laravel' },
  { id: 'symfony', icon: 'pi pi-th-large', label: 'Symfony' },
  { id: 'wordpress', icon: 'pi pi-pencil', label: 'WordPress' },
  { id: 'plain', icon: 'pi pi-code', labelKey: 'form.site_type_plain' },
]
const siteTypeCards = computed(() => [
  ...MAIN_TYPES.map((card) => ({ ...card, label: card.label || t(card.labelKey) })),
  { id: 'other', icon: 'pi pi-ellipsis-h', label: t('form.site_type_other') },
])
const siteType = computed(() => (MAIN_TYPES.some((card) => card.id === frameworkId.value) ? frameworkId.value : 'other'))
const otherFrameworkOptions = computed(() =>
  frameworkOptions.value.filter((option) => !MAIN_TYPES.some((card) => card.id === option.value)),
)

function setSiteType(id) {
  frameworkId.value = id === 'other' ? 'custom' : id
  onFrameworkChange()
  if (id === 'other') advancedOpen.value = true
}

// The app name follows the domain's first label until the user types one.
const appNameTouched = ref(false)
watch(
  () => form.domain_name,
  (domain) => {
    if (!modalOpen.value || editingKey.value || appNameTouched.value) return
    form.app_name = String(domain || '').trim().toLowerCase().split('.')[0].replace(/[^a-z0-9_-]+/g, '-').replace(/^[-_]+/, '').slice(0, 64)
  },
)

// Name, domain, PHP and framework cover most sites; the rest stays folded until needed.
const advancedOpen = ref(false)
const ADVANCED_FIELDS = ['web_server', 'server_path', 'ssl_certificate', 'ssl_private_key']
watch(fieldErrors, (errors) => {
  if (ADVANCED_FIELDS.some((field) => errors?.[field])) advancedOpen.value = true
})

async function onSubmit() {
  form.domain_name = String(form.domain_name || '').trim().toLowerCase()
  syncServerPathFromParts()
  const url = editingKey.value ? '' : gitUrl.value.trim()
  if (url && !GIT_URL.test(url)) {
    fieldErrors.value = { ...fieldErrors.value, git_url: t('git.invalid_url') }
    return
  }
  const run = url ? cloneCommand() : ''
  const phpId = form.php_version
  const key = await saveServer(editingKey.value ? {} : { framework: frameworkId.value })
  if (!key || !run) return
  if (phpServiceState(phpId) !== 'running') {
    // The readiness dialog stays open with its Start PHP button; the clone needs the PHP container.
    showToast('failure', t('git.php_not_running', { command: run }))
    return
  }
  readinessKey.value = ''
  router.push({ name: 'terminal', params: { serverKey: key }, query: { run } })
}

// Sites, access rules and Supervisor programs as one file for another machine (ConfigTransfer).
async function exportConfig() {
  try {
    const payload = await apiGet('/api/config/export')
    const url = URL.createObjectURL(new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' }))
    const link = document.createElement('a')
    link.href = url
    link.download = `multi-php-config-${new Date().toISOString().slice(0, 10)}.json`
    link.click()
    URL.revokeObjectURL(url)
  } catch (error) {
    showToast('failure', translateApiError(error))
  }
}

async function importConfig(event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file) return
  let payload = null
  try {
    payload = JSON.parse(await file.text())
  } catch {}
  if (payload?.format !== 'multi-php-config' || !Array.isArray(payload.servers)) {
    showToast('failure', t('transfer.invalid_file'))
    return
  }
  const confirmed = await confirmDialog(t('transfer.import_confirm', { count: payload.servers.length }), {
    acceptLabel: t('transfer.import'),
    rejectLabel: t('action.cancel'),
  })
  if (!confirmed) return
  try {
    const result = await apiSend('POST', '/api/config/import', payload)
    if (result.bootstrap) applyBootstrap(result.bootstrap)
    showToast('success', t('transfer.imported', { added: result.added.length, supervisor: result.supervisor }))
    if (result.skipped.length) {
      const list = result.skipped.map((row) => `${row.name || '?'}: ${t(row.reason)}`).join('; ')
      showToast('failure', t('transfer.skipped', { list }))
    }
  } catch (error) {
    showToast('failure', translateApiError(error))
  }
}

const importInput = ref(null)
const transferItems = computed(() => [
  { label: t('transfer.export'), disabled: busy.value, run: exportConfig },
  { label: t('transfer.import'), disabled: busy.value, run: () => importInput.value?.click() },
])

// null = Docker unreachable or not checked yet: no DNS warning then.
const dnsState = ref(null)

const tunnels = ref({})
const tunnelKey = ref('')

async function loadTunnels() {
  try {
    tunnels.value = (await apiGet('/api/tunnels')).tunnels || {}
  } catch {
    tunnels.value = {}
  }
}

let healthBusy = false
async function loadHealth() {
  // Probes run one site after another (3 s timeout each); never stack a second pass on a slow one.
  if (healthBusy) return
  healthBusy = true
  loadTunnels()
  try {
    const payload = await apiGet('/api/health/sites')
    const next = {}
    for (const row of payload.sites || []) next[row.key] = row
    siteHealth.value = next
    dnsState.value = payload.dns_state ?? null
  } catch {
    siteHealth.value = {}
  } finally {
    healthBusy = false
  }
}

async function trustSsl(key) {
  try {
    const result = await apiSend('POST', '/api/ssl/trust', { server_key: key })
    window.location.href = result.url
  } catch (error) {
    const keyName = error?.payload?.error?.key
    if (keyName === 'ssl.trust_requires_generated') {
      showToast('failure', t('ssl.trust_requires_generated'))
      return
    }
    showToast('failure', t('ssl.mkcert_missing'))
  }
}

function openHttps(domain) {
  window.open('https://' + domain)
}

/** ok | warn | bad, or '' before the first probe. Drives the row rail and the HTTP number. */
function healthTone(key) {
  const row = siteHealth.value[key]
  if (!row) return ''
  const status = Number(row.status)
  if (row.state === 'up' && status < 300) return 'ok'
  if ((row.state === 'up' || row.state === 'down') && status < 500) return 'warn'
  return 'bad'
}

const statusFilter = ref('all')
const siteQuery = ref('')

/** ok | warn | bad | off (disabled) | unknown (not probed yet). */
function rowTone(item) {
  if (!isServerEnabled(item.server)) return 'off'
  return healthTone(item.key) || 'unknown'
}

const filterOptions = computed(() => {
  const counts = { all: serverEntries.value.length, bad: 0, warn: 0, ok: 0 }
  for (const item of serverEntries.value) {
    const tone = rowTone(item)
    if (tone in counts) counts[tone] += 1
  }
  return ['all', 'bad', 'warn', 'ok'].map((id) => ({
    id,
    label: t(`servers.filter_${id}`),
    count: counts[id],
  }))
})

const visibleEntries = computed(() => {
  const query = siteQuery.value.trim().toLowerCase()
  return serverEntries.value.filter((item) => {
    if (statusFilter.value !== 'all' && rowTone(item) !== statusFilter.value) return false
    if (!query) return true
    const name = String(item.server.APP_NAME || '').toLowerCase()
    const domain = String(item.server.DOMAIN_NAME || '').toLowerCase()
    return name.includes(query) || domain.includes(query)
  })
})

function tileCode(item) {
  if (!isServerEnabled(item.server)) return t('servers.tile_off')
  const row = siteHealth.value[item.key]
  if (!row) return '…'
  if (row.state === 'up' || row.state === 'down') return String(row.status ?? '—')
  return '—'
}

function tileSub(item) {
  if (!isServerEnabled(item.server)) return 'Nginx'
  const row = siteHealth.value[item.key]
  if (!row) return ''
  if (row.state === 'up') return `${row.ms} ms`
  if (row.state === 'down') return t(`servers.filter_${rowTone(item)}`)
  return t('servers.tile_down')
}

function tileTitle(item) {
  if (!isServerEnabled(item.server)) return t('action.enable_hint')
  const row = siteHealth.value[item.key]
  if (!row) return ''
  return row.state === 'up' || row.state === 'down' ? `HTTP ${row.status}` : t('health.unreachable')
}

function serverPhpLabel(server) {
  const container = server?.CONTAINER_PHP_VERSION || ''
  const match = Object.values(data.php_versions || {}).find((config) => config?.container === container)
  return match?.label || container
}

function docRootParts(path) {
  const value = String(path || '')
  const prefix = `${SOURCE_PREFIX}/`
  return value.startsWith(prefix) ? { prefix, rest: value.slice(prefix.length) } : { prefix: '', rest: value }
}

function serverMenuItems(item) {
  const enabled = isServerEnabled(item.server)
  return [
    {
      label: enabled ? t('action.disable') : t('action.enable'),
      loading: isPending('toggle', { key: item.key }),
      disabled: busy.value,
      run: () => toggleServerEnabled(item.key),
    },
    {
      label: t('env.menu'),
      disabled: busy.value || !item.server.DOMAIN_NAME,
      run: () => openEnv(item.key),
    },
    {
      label: t('action.delete'),
      danger: true,
      loading: isPending('delete', { key: item.key }),
      disabled: busy.value,
      run: () => deleteServer(item.key),
    },
  ]
}

onMounted(() => {
  loadHealth()
  // Each pass sends a real request to every site, so skip it while the tab is hidden.
  healthTimer = window.setInterval(() => document.visibilityState === 'visible' && loadHealth(), 15000)
})
onUnmounted(() => window.clearInterval(healthTimer))
</script>

<template>
  <HomePinnedSection />
  <section class="panel" data-tour="home-panel">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div class="home-servers-title">
          <h2>{{ t('servers.title') }}</h2>
          <p v-if="!loading && isPending('reload')" class="status-line">
            {{ t('reload.waiting') }}
          </p>
          <p v-else-if="!loading && data.nginx_status && nginxStatusOk()" class="home-nginx-ok">
            <i class="pi pi-check" aria-hidden="true" />
            {{ nginxStatusText() }}
          </p>
        </div>
        <div class="panel-heading-actions">
          <Button
            v-if="nginxReloadAvailable"
            type="button"
            data-tour="home-reload"
            severity="secondary"
            outlined
            :label="isPending('reload') ? t('reload.waiting') : t('reload.button')"
            :loading="isPending('reload')"
            :disabled="busy || loading"
            @click="reloadNginx"
          />
          <ActionMenu :label="t('transfer.menu')" :items="transferItems" />
          <input ref="importInput" type="file" accept=".json,application/json" hidden @change="importConfig" />
          <Button
            type="button"
            data-tour="home-add"
            icon="pi pi-plus"
            :label="t('form.add')"
            :disabled="busy || loading"
            @click="openAdd"
          />
        </div>
      </div>
      <Message
        v-if="!loading && !isPending('reload') && data.nginx_status && !nginxStatusOk()"
        severity="error"
        :closable="false"
        class="home-status-msg"
      >
        <strong>{{ t('reload.error') }}:</strong>
        {{ nginxStatusText() }}
      </Message>
      <Message
        v-if="dnsState && dnsState !== 'running'"
        severity="error"
        :closable="false"
        class="home-status-msg"
      >
        {{ t('dns.home_down') }}
        <a href="#" @click.prevent="router.push({ name: 'domains' })">{{ t('dns.home_open') }}</a>
      </Message>
    </div>

    <DataTable
      v-if="loading"
      data-tour="home-table"
      :value="[{}, {}, {}, {}]"
      :loading="true"
    >
      <Column :header="t('table.app_domain')" />
      <Column :header="t('table.php')" />
      <Column :header="t('table.document_root')" />
    </DataTable>
    <div v-else-if="serverEntries.length === 0" class="empty" data-tour="home-table">
      {{ t('servers.empty') }}
    </div>
    <div v-else data-tour="home-table">
      <div class="home-site-tools">
        <div class="home-site-filters" role="group" :aria-label="t('servers.filter_label')">
          <button
            v-for="option in filterOptions"
            :key="option.id"
            type="button"
            class="home-site-filter"
            :class="`is-${option.id}`"
            :aria-pressed="statusFilter === option.id ? 'true' : 'false'"
            @click="statusFilter = option.id"
          >
            <span class="home-site-filter-dot" aria-hidden="true" />
            {{ option.label }}
            <span class="home-site-filter-count">{{ option.count }}</span>
          </button>
        </div>
        <span class="home-site-search">
          <i class="pi pi-search" aria-hidden="true" />
          <InputText
            v-model="siteQuery"
            type="search"
            size="small"
            :placeholder="t('servers.search')"
            :aria-label="t('servers.search')"
            autocomplete="off"
          />
        </span>
      </div>

      <ul class="home-site-list">
        <li
          v-for="item in visibleEntries"
          :key="item.key"
          class="home-site"
          :class="{ 'is-disabled': !isServerEnabled(item.server) }"
        >
          <div class="home-site-tile" :class="`is-${rowTone(item)}`" :title="tileTitle(item)">
            <strong>{{ tileCode(item) }}</strong>
            <small>{{ tileSub(item) }}</small>
          </div>

          <div class="home-site-main">
            <div class="home-site-name">
              <strong>{{ item.server.APP_NAME }}</strong>
              <Tag
                v-if="!isServerEnabled(item.server)"
                :value="t('servers.disabled_badge')"
                severity="secondary"
                rounded
              />
            </div>
            <a
              v-if="item.server.DOMAIN_NAME"
              :href="siteUrl(item.server.DOMAIN_NAME, false, item.server)"
              target="_blank"
              rel="noreferrer"
            >{{ siteUrl(item.server.DOMAIN_NAME, false, item.server) }}</a>
            <span v-else class="home-site-muted">{{ t('servers.no_domain') }}</span>
            <div v-if="item.server.DOMAIN_NAME && targetOptions(item.server).length" class="home-site-target">
              <SelectButton
                :model-value="item.server.TARGET || 'local'"
                :options="targetOptions(item.server)"
                option-label="label"
                option-value="value"
                :allow-empty="false"
                :disabled="busy"
                size="small"
                :aria-label="t('form.target')"
                @update:model-value="(value) => setServerTarget(item.key, value)"
              />
              <Button type="button" link size="small" :label="t('env.edit')" :disabled="busy" @click="openEnv(item.key)" />
              <span v-if="remoteUrl(item.server)" class="home-site-remote">
                <i class="pi pi-arrow-right" aria-hidden="true" />
                {{ t('servers.remote_to', { url: remoteUrl(item.server) }) }}
              </span>
            </div>
            <div v-if="item.server.DOMAIN_NAME && isSslEnabled(item.server)" class="home-site-ssl">
              <a :href="siteUrl(item.server.DOMAIN_NAME, true, item.server)" target="_blank" rel="noreferrer">
                {{ siteUrl(item.server.DOMAIN_NAME, true, item.server) }}
              </a>
              <Button
                type="button"
                link
                size="small"
                :label="t('ssl.open')"
                @click="openHttps(item.server.DOMAIN_NAME)"
              />
              <Button
                v-if="item.server.ssl_mode !== 'uploaded'"
                type="button"
                link
                size="small"
                :label="t('ssl.trust')"
                :disabled="busy"
                @click="trustSsl(item.key)"
              />
              <Tag
                :value="
                  item.server.ssl_mode === 'uploaded'
                    ? t('ssl.badge_uploaded')
                    : t('ssl.badge_generated')
                "
                :severity="item.server.ssl_mode === 'uploaded' ? 'success' : 'info'"
                rounded
              />
              <p v-if="item.server.ssl_files_present === false" class="ssl-warn">
                {{ t('ssl.files_missing') }}
                <Button
                  v-if="item.server.ssl_mode !== 'uploaded'"
                  type="button"
                  link
                  size="small"
                  :label="t('action.ssl_regenerate')"
                  :loading="isPending('ssl-regenerate', { key: item.key })"
                  :disabled="busy"
                  @click="regenerateSsl(item.key)"
                />
              </p>
              <p v-else-if="item.server.ssl_names_match === false" class="ssl-warn">
                {{ t('ssl.names_mismatch') }}
              </p>
            </div>
          </div>

          <div class="home-php-cell" :title="item.server.CONTAINER_PHP_VERSION">
            <span class="home-php-name">{{ serverPhpLabel(item.server) }}</span>
            <span class="home-php-state" :class="`is-${serverPhpState(item.server)}`">
              {{ stateLabel(serverPhpState(item.server)) }}
            </span>
          </div>

          <div class="home-site-path">
            <i class="pi pi-folder" aria-hidden="true" />
            <code class="home-doc-root" :title="item.server.SERVER_PATH"><span
                v-if="docRootParts(item.server.SERVER_PATH).prefix"
                class="home-doc-root-prefix"
              >{{ docRootParts(item.server.SERVER_PATH).prefix }}</span>{{ docRootParts(item.server.SERVER_PATH).rest }}</code>
          </div>
          <div class="home-row-toolbar">
            <Button
              type="button"
              text
              size="small"
              icon="pi pi-sitemap"
              label="IP"
              :title="t('servers.ip_toggle')"
              aria-haspopup="dialog"
              @click="toggleIps($event, item)"
            />
            <Button
              type="button"
              text
              size="small"
              icon="pi pi-desktop"
              :label="t('action.terminal')"
              :title="serverPhpRunning(item.server) ? '' : t('terminal.container_not_running')"
              :disabled="busy || !serverPhpRunning(item.server)"
              @click="openTerminal(item)"
            />
            <Button
              type="button"
              text
              size="small"
              icon="pi pi-file"
              :label="t('action.logs')"
              :disabled="busy"
              @click="openSourceLogs(item)"
            />
            <Button
              type="button"
              text
              size="small"
              icon="pi pi-pencil"
              :label="t('action.edit')"
              :disabled="busy"
              @click="openEdit(item.key)"
            />
            <Button
              v-if="item.server.DOMAIN_NAME"
              type="button"
              text
              size="small"
              icon="pi pi-globe"
              :severity="tunnels[item.key]?.state === 'on' ? 'warn' : undefined"
              :label="tunnels[item.key]?.state === 'on' ? t('tunnel.button_on') : t('tunnel.button')"
              :disabled="busy"
              @click="tunnelKey = item.key"
            />
            <ActionMenu compact :label="t('action.more')" :items="serverMenuItems(item)" />
          </div>
        </li>
      </ul>
      <p v-if="!visibleEntries.length" class="home-site-empty">{{ t('servers.no_match') }}</p>
      <SiteTunnelDialog
        :server-key="tunnelKey"
        :domain="data.servers?.[tunnelKey]?.DOMAIN_NAME || ''"
        :tunnel="tunnels[tunnelKey]"
        @close="tunnelKey = ''"
        @refresh="loadTunnels"
      />
    </div>
  </section>

  <Dialog
    :visible="modalOpen"
    modal
    :header="editingKey ? t('form.edit_title') : t('form.add_title')"
    :closable="!busy"
    :dismissable-mask="!busy"
    :style="{ width: 'min(640px, 100%)' }"
    @update:visible="(v) => { if (!v) closeModal() }"
  >
    <form class="home-modal-form" @submit.prevent="onSubmit">
      <fieldset :disabled="busy" class="modal-fieldset">
        <fieldset class="site-type">
          <legend>{{ t('form.site_type') }}</legend>
          <div class="site-type-cards" data-tour="home-framework">
            <label
              v-for="card in siteTypeCards"
              :key="card.id"
              class="site-type-card"
              :class="{ 'is-active': siteType === card.id }"
            >
              <input
                type="radio"
                name="mgr-site-type"
                class="site-type-radio"
                :value="card.id"
                :checked="siteType === card.id"
                @change="setSiteType(card.id)"
              />
              <i :class="card.icon" aria-hidden="true" />
              <span>{{ card.label }}</span>
            </label>
          </div>
          <Select
            v-if="siteType === 'other'"
            v-model="frameworkId"
            :options="otherFrameworkOptions"
            option-label="label"
            option-value="value"
            :aria-label="t('form.framework')"
            fluid
            @update:model-value="onFrameworkChange"
          />
        </fieldset>

        <label for="mgr-domain">{{ t('form.domain') }}</label>
        <DomainNameCombobox input-id="mgr-domain" v-model="form.domain_name" />
        <small v-if="fieldErrors.domain_name" class="p-error">{{ fieldErrors.domain_name }}</small>

        <label for="mgr-app-name">{{ t('form.app_name') }}</label>
        <InputText
          id="mgr-app-name"
          v-model="form.app_name"
          :placeholder="t('form.app_placeholder')"
          required
          fluid
          @update:model-value="appNameTouched = true"
        />
        <small v-if="fieldErrors.app_name" class="p-error">{{ fieldErrors.app_name }}</small>

        <div class="site-form-row">
          <div>
            <label for="mgr-php">{{ t('form.php_version') }}</label>
            <Select
              v-model="form.php_version"
              input-id="mgr-php"
              :options="phpOptions"
              option-label="label"
              option-value="value"
              fluid
            />
          </div>
          <div class="follow-toggle form-ssl-toggle">
            <Checkbox v-model="form.ssl_enabled" binary input-id="form-ssl-enabled" />
            <label for="form-ssl-enabled">HTTPS</label>
          </div>
        </div>
        <small v-if="fieldErrors.php_version" class="p-error">{{ fieldErrors.php_version }}</small>

        <template v-if="!editingKey">
          <label for="mgr-git-url">{{ t('git.url') }}</label>
          <InputText
            id="mgr-git-url"
            v-model="gitUrl"
            placeholder="https://github.com/user/repo.git"
            autocomplete="off"
            :invalid="!!fieldErrors.git_url"
            fluid
          />
          <small v-if="fieldErrors.git_url" class="p-error">{{ fieldErrors.git_url }}</small>
          <p v-else-if="gitUrl.trim()" class="form-path-hint">{{ t('git.hint') }}</p>
        </template>

        <p class="site-form-path" :title="pathExample">
          <i class="pi pi-folder" aria-hidden="true" />
          <code>{{ hostExample }}</code>
        </p>

        <Button
          type="button"
          text
          size="small"
          class="form-advanced-toggle"
          :icon="advancedOpen ? 'pi pi-chevron-up' : 'pi pi-chevron-down'"
          :label="t('form.advanced')"
          :aria-expanded="advancedOpen"
          aria-controls="mgr-advanced"
          @click="advancedOpen = !advancedOpen"
        />
        <div v-show="advancedOpen" id="mgr-advanced" class="form-advanced">
          <label>{{ t('form.web_server') }}</label>
          <Select
            v-model="form.web_server"
            :options="webServerOptions"
            option-label="label"
            option-value="value"
            fluid
          />
          <small v-if="fieldErrors.web_server" class="p-error">{{ fieldErrors.web_server }}</small>

          <label for="mgr-project-dir">{{ t('form.project_dir') }}</label>
          <InputText
            id="mgr-project-dir"
            v-model="projectDir"
            :placeholder="t('form.project_dir_placeholder')"
            autocomplete="off"
            fluid
            @update:model-value="onPathPartsInput"
          />

          <label for="mgr-doc-root">{{ t('form.doc_root') }}</label>
          <InputText
            id="mgr-doc-root"
            v-model="docRoot"
            :placeholder="t('form.doc_root_placeholder')"
            autocomplete="off"
            fluid
            @update:model-value="onPathPartsInput"
          />
          <p class="form-path-hint">{{ frameworkHint }}</p>
          <small v-if="fieldErrors.server_path" class="p-error">{{ fieldErrors.server_path }}</small>
          <div class="form-path-guide" data-tour="home-path-guide">
            <div>
              <span class="form-path-guide-label">{{ t('form.path_in_container') }}</span>
              <code>{{ pathExample }}</code>
            </div>
            <div>
              <span class="form-path-guide-label">{{ t('form.path_on_host') }}</span>
              <code>{{ hostExample }}</code>
            </div>
          </div>

          <template v-if="!editingKey && gitUrl.trim()">
            <label for="mgr-git-branch">{{ t('git.branch') }}</label>
            <InputText
              id="mgr-git-branch"
              v-model="gitBranch"
              :placeholder="t('git.branch_placeholder')"
              autocomplete="off"
              fluid
            />
          </template>

          <template v-if="form.ssl_enabled">
            <label>{{ t('form.ssl_cert') }}</label>
            <input
              type="file"
              accept=".crt,.pem,.cer,application/x-pem-file,application/x-x509-ca-cert"
              @change="onSslFile('cert', $event)"
            />
            <small v-if="fieldErrors.ssl_certificate" class="p-error">{{ fieldErrors.ssl_certificate }}</small>
            <label>{{ t('form.ssl_key') }}</label>
            <input
              type="file"
              accept=".key,.pem,application/x-pem-file"
              @change="onSslFile('key', $event)"
            />
            <small v-if="fieldErrors.ssl_private_key" class="p-error">{{ fieldErrors.ssl_private_key }}</small>
            <p class="form-path-hint">{{ t('form.ssl_upload_hint') }}</p>
          </template>

        </div>
      </fieldset>

      <div class="form-actions">
        <Button
          type="submit"
          :label="
            isPending('save')
              ? t('action.working')
              : editingKey
                ? t('form.save')
                : t('form.add')
          "
          :loading="isPending('save')"
          :disabled="busy"
        />
        <Button
          type="button"
          severity="secondary"
          outlined
          :label="t('action.cancel')"
          :disabled="busy"
          @click="closeModal"
        />
      </div>
    </form>
  </Dialog>

  <Dialog
    :visible="envKey !== null"
    modal
    :header="t('env.title', { name: envServer?.APP_NAME || '' })"
    :closable="!busy"
    :dismissable-mask="!busy"
    :style="{ width: 'min(640px, 100%)' }"
    @update:visible="(v) => { if (!v) envKey = null }"
  >
    <form @submit.prevent="saveEnv">
      <fieldset :disabled="busy" class="modal-fieldset">
        <div class="env-box" :class="{ 'is-remote': activeRemote }">
          <p class="env-route" aria-live="polite">
            <span class="env-route-domain">{{ envServer?.DOMAIN_NAME || t('form.remote_route_domain') }}</span>
            <i class="pi pi-arrow-right" aria-hidden="true" />
            <span class="env-route-dest">{{ activeRemote ? activeRemote.url || '…' : t('form.remote_route_local') }}</span>
          </p>
          <div role="radiogroup" :aria-label="t('form.target')">
            <label class="env-row" :class="{ 'is-active': !activeRemote }">
              <input v-model="envForm.target" type="radio" name="mgr-target" value="local" />
              <span class="env-row-name">Local</span>
              <span class="env-row-desc">{{ t('form.remote_local_desc') }}</span>
            </label>
            <div
              v-for="(remote, index) in envForm.remotes"
              :key="index"
              class="env-row"
              :class="{ 'is-active': remote === activeRemote }"
            >
              <input
                type="radio"
                name="mgr-target"
                :checked="remote === activeRemote"
                :disabled="!remoteName(remote.name)"
                :aria-label="remoteName(remote.name) || t('form.remote_name')"
                @change="envForm.target = remoteName(remote.name)"
              />
              <InputText
                :model-value="remote.name"
                :placeholder="t('form.remote_name_placeholder')"
                :aria-label="t('form.remote_name')"
                autocomplete="off"
                size="small"
                class="env-row-name-input"
                @update:model-value="(value) => renameRemote(remote, value)"
              />
              <InputText
                v-model="remote.url"
                placeholder="https://staging.example.com"
                :aria-label="t('form.remote_url')"
                autocomplete="off"
                size="small"
                class="env-row-url"
              />
              <Button
                type="button"
                text
                rounded
                size="small"
                severity="danger"
                icon="pi pi-trash"
                :aria-label="t('action.delete')"
                @click="removeRemote(index)"
              />
            </div>
            <Button type="button" text icon="pi pi-plus" :label="t('form.remote_add')" class="env-add" @click="addRemote" />
          </div>
        </div>
        <small v-if="fieldErrors.remotes" class="p-error">{{ fieldErrors.remotes }}</small>
        <p class="form-path-hint">{{ t('form.remote_hint') }}</p>
      </fieldset>
      <div class="form-actions">
        <Button type="submit" :label="isPending('target') ? t('action.working') : t('form.save')" :loading="isPending('target')" />
        <Button type="button" severity="secondary" outlined :label="t('action.cancel')" :disabled="busy" @click="envKey = null" />
      </div>
    </form>
  </Dialog>
  <Popover ref="ipPopover" class="home-ip-popover" @hide="ipItem = null">
    <p class="home-ip-title">{{ t('servers.ip_title') }}</p>
    <p v-if="!ipList.length" class="home-ip-empty">{{ t('servers.ip_none') }}</p>
    <ul v-else>
      <li v-for="entry in ipList" :key="entry.label">
        <span>{{ entry.label }}</span>
        <code>{{ entry.ip }}</code>
        <Button
          type="button"
          icon="pi pi-copy"
          text
          rounded
          size="small"
          severity="secondary"
          :aria-label="t('tunnel.copy')"
          :title="t('tunnel.copy')"
          @click="copyIp(entry.ip)"
        />
      </li>
    </ul>
  </Popover>
</template>
