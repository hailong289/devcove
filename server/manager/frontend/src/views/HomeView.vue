<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import Button from 'primevue/button'
import Popover from 'primevue/popover'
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
import ServerFormDialog from '../components/ServerFormDialog.vue'
import { useManager } from '../composables/useManager'
import HomePinnedSection from '../components/HomePinnedSection.vue'
import { apiGet, apiSend } from '../api'
import { confirmDialog } from '../lib/confirm'
import { SOURCE_PREFIX } from '../lib/frameworkPaths'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const {
  loading,
  busy,
  fieldErrors,
  data,
  serverEntries,
  showToast,
  deleteServer,
  regenerateSsl,
  toggleServerEnabled,
  setServerTarget,
  setServerEnvFile,
  isServerEnabled,
  reloadNginx,
  nginxStatusText,
  nginxStatusOk,
  isPending,
  phpServiceState,
  stateLabel,
  siteUrl,
  translateApiError,
  applyBootstrap,
} = useManager()

const serverDialog = ref(null)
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

function openTerminal(item) {
  router.push({ name: 'terminal', params: { serverKey: item.key } })
}

function openSiteEnv(item) {
  router.push({ name: 'site-env', params: { serverKey: item.key } })
}

function openSourceLogs(item) {
  router.push({ name: 'logs', params: { serverKey: item.key } })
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

const nginxReloadAvailable = computed(() => data.nginx_management?.state === 'running')

// Local plus each environment that has a URL; empty when none is set up (no switch shown).
function targetOptions(server) {
  const names = Object.keys(server.REMOTES || {})
  return names.length ? [{ value: 'local', label: 'Local' }, ...names.map((name) => ({ value: name, label: name }))] : []
}

// Default .env plus the site's other env files; a saved choice whose file is gone still shows.
function envFileOptions(server) {
  const names = [...(server.env_files || [])]
  if (server.ENV_FILE && !names.includes(server.ENV_FILE)) names.push(server.ENV_FILE)
  return [{ value: '', label: t('form.env_default') }, ...names.map((name) => ({ value: name, label: name }))]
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

function openAdd(prefill = null) {
  serverDialog.value?.openAdd(prefill)
}

watch(
  () => route.query.attach_folder,
  (folder) => {
    if (typeof folder !== 'string' || !folder.trim()) return
    openAdd({ folder: folder.trim() })
    router.replace({ query: {} })
  },
  { immediate: true, flush: 'post' },
)

function openEdit(key) {
  serverDialog.value?.openEdit(key)
}

function isSslEnabled(server) {
  return server?.ssl_enabled === true || server?.SSL_ENABLED === true
}

// Sites, access rules and Supervisor programs as one file for another machine (ConfigTransfer).
async function exportConfig() {
  try {
    const payload = await apiGet('/api/config/export')
    const url = URL.createObjectURL(new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' }))
    const link = document.createElement('a')
    link.href = url
    link.download = `devcove-config-${new Date().toISOString().slice(0, 10)}.json`
    link.click()
    // The desktop app saves downloads asynchronously; keep the blob alive until it has read it.
    setTimeout(() => URL.revokeObjectURL(url), 60000)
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
  if (payload?.format !== 'devcove-config' || !Array.isArray(payload.servers)) {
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
// DNS, web servers and PHP versions with state and IP (GET /api/health/sites).
const stackContainers = ref([])
const STACK_LABELS = { dns_container: 'DNS', nginx_container: 'Nginx', apache_container: 'Apache' }
// Containers never created stay out unless a site needs them (that is why such a site fails).
const stackItems = computed(() => {
  const needed = new Set(['dns_container', 'nginx_container'])
  for (const { server } of serverEntries.value) {
    needed.add(server.CONTAINER_PHP_VERSION)
    needed.add(webServerLabel(server) === 'Apache' ? 'apache_container' : 'nginx_container')
  }
  return stackContainers.value.filter((item) => item.state !== 'not_created' || needed.has(item.name)).map((item) => ({
    ...item,
    label: STACK_LABELS[item.name] || serverPhpLabel({ CONTAINER_PHP_VERSION: item.name }),
    stateText: stateLabel(item.state === 'unknown' ? 'not_created' : item.state),
  }))
})

function webServerLabel(server) {
  return String(server?.WEB_SERVER || '').toLowerCase() === 'apache' ? 'Apache' : 'Nginx'
}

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
    stackContainers.value = payload.containers || []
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

const HOME_VIEW_KEY = 'manager-home-view'
function readHomeView() {
  try {
    return localStorage.getItem(HOME_VIEW_KEY) === 'grid' ? 'grid' : 'list'
  } catch {
    return 'list'
  }
}
const viewMode = ref(readHomeView())
function setViewMode(mode) {
  viewMode.value = mode === 'grid' ? 'grid' : 'list'
  try {
    localStorage.setItem(HOME_VIEW_KEY, viewMode.value)
  } catch {}
}

const statusFilter = ref('all')
const siteQuery = ref('')

/** ok | warn | bad | off (disabled) | unknown (not probed yet). */
function rowTone(item) {
  if (!isServerEnabled(item.server)) return 'off'
  return healthTone(item.key) || 'unknown'
}

const filterOptions = computed(() => {
  const counts = { all: serverEntries.value.length, ok: 0, warn: 0, bad: 0, off: 0 }
  for (const item of serverEntries.value) {
    const tone = rowTone(item)
    if (tone in counts) counts[tone] += 1
  }
  const order = counts.off > 0 ? ['all', 'ok', 'warn', 'bad', 'off'] : ['all', 'ok', 'warn', 'bad']
  return order.map((id) => ({
    id,
    label: id === 'off' ? t('servers.disabled_badge') : t(`servers.filter_${id}`),
    count: counts[id],
  }))
})

const kpi = computed(() => {
  const totalSites = serverEntries.value.length
  let upSites = 0
  let badSites = 0
  for (const item of serverEntries.value) {
    const tone = rowTone(item)
    if (tone === 'ok') upSites += 1
    else if (tone === 'bad') badSites += 1
  }
  const totalContainers = stackItems.value.length
  const runningContainers = stackItems.value.filter((item) => item.state === 'running').length
  const dnsItem = stackItems.value.find((item) => item.name === 'dns_container') || null
  const dnsRunning = dnsState.value ? dnsState.value === 'running' : dnsItem?.state === 'running'
  const dnsDown = Boolean(dnsState.value && dnsState.value !== 'running')
  const nginxErr = Boolean(!loading.value && !isPending('reload') && data.nginx_status && !nginxStatusOk())
  const issues = badSites + (dnsDown ? 1 : 0) + (nginxErr ? 1 : 0)
  return {
    totalSites,
    upSites,
    badSites,
    totalContainers,
    runningContainers,
    dnsIp: dnsItem?.ip || '—',
    dnsRunning,
    issues,
  }
})

function focusIssues() {
  if (kpi.value.badSites > 0) {
    statusFilter.value = statusFilter.value === 'bad' ? 'all' : 'bad'
  }
}

function frameworkBadge(server) {
  const raw = String(server?.FRAMEWORK || '').trim().toLowerCase()
  if (!raw || raw === 'custom' || raw === 'plain') return ''
  const key = `form.framework_${raw}`
  const translated = t(key)
  if (translated === key) return raw
  return translated.replace(/\s*\([^)]*\)\s*$/, '').trim()
}

const visibleEntries = computed(() => {
  const query = siteQuery.value.trim().toLowerCase()
  return serverEntries.value.filter((item) => {
    if (statusFilter.value !== 'all' && rowTone(item) !== statusFilter.value) return false
    if (!query) return true
    const name = String(item.server.APP_NAME || '').toLowerCase()
    const domain = String(item.server.DOMAIN_NAME || '').toLowerCase()
    const fw = frameworkBadge(item.server).toLowerCase()
    return name.includes(query) || domain.includes(query) || fw.includes(query)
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
  <div class="home-page" data-tour="home-panel">
    <!-- 1. Hero Header + Alert Banners + KPI Strip -->
    <div class="home-hero">
      <div class="home-hero-top">
        <div class="home-servers-title">
          <div class="home-hero-title-row">
            <h2>{{ t('servers.title') }}</h2>
            <span v-if="!loading && isPending('reload')" class="home-status-pill is-info">
              <i class="pi pi-spin pi-spinner" aria-hidden="true" />
              {{ t('reload.waiting') }}
            </span>
            <span
              v-else-if="!loading && data.nginx_status && nginxStatusOk()"
              class="home-status-pill is-ok"
              :title="nginxStatusText()"
            >
              <span class="home-status-pill-dot" aria-hidden="true" />
              {{ nginxStatusText() }}
            </span>
          </div>
        </div>

        <div class="panel-heading-actions">
          <Button
            v-if="nginxReloadAvailable"
            type="button"
            data-tour="home-reload"
            severity="secondary"
            outlined
            icon="pi pi-refresh"
            :label="isPending('reload') ? t('reload.waiting') : t('reload.button')"
            :loading="isPending('reload')"
            :disabled="busy || loading"
            @click="reloadNginx"
          />
          <ActionMenu :label="t('transfer.menu')" :items="transferItems" :size="null" />
          <input ref="importInput" type="file" accept=".json,application/json" hidden @change="importConfig" />
          <Button
            type="button"
            severity="secondary"
            outlined
            icon="pi pi-sparkles"
            :label="t('nav.wizard')"
            :disabled="busy || loading"
            @click="router.push({ name: 'project-wizard' })"
          />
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

      <div class="home-kpi-grid">
        <div class="home-kpi-card">
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('home.kpi_sites') }}</span>
            <strong class="home-kpi-value">{{ kpi.upSites }} / {{ kpi.totalSites }}</strong>
          </div>
          <span class="home-kpi-icon is-ok" aria-hidden="true">
            <i class="pi pi-globe" />
          </span>
        </div>

        <div class="home-kpi-card">
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('home.kpi_containers') }}</span>
            <strong class="home-kpi-value">{{ kpi.runningContainers }} / {{ kpi.totalContainers }}</strong>
          </div>
          <span class="home-kpi-icon is-primary" aria-hidden="true">
            <i class="pi pi-box" />
          </span>
        </div>

        <div class="home-kpi-card is-dns">
          <div class="home-kpi-dns-head">
            <span class="home-kpi-label">{{ t('home.kpi_dns') }}</span>
            <span class="home-kpi-pill" :class="kpi.dnsRunning ? 'is-ok' : 'is-bad'">
              {{ kpi.dnsRunning ? stateLabel('running') : stateLabel('stopped') }}
            </span>
          </div>
          <strong class="home-kpi-value is-mono">{{ kpi.dnsIp }}</strong>
        </div>

        <button
          type="button"
          class="home-kpi-card home-kpi-button"
          :class="{ 'is-clickable': kpi.badSites > 0 }"
          :disabled="kpi.badSites === 0"
          @click="focusIssues"
        >
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('home.kpi_attention') }}</span>
            <strong class="home-kpi-value">
              {{ kpi.issues > 0 ? t('home.kpi_issues_count', { count: kpi.issues }) : t('home.kpi_healthy') }}
            </strong>
          </div>
          <span class="home-kpi-icon" :class="kpi.issues > 0 ? 'is-bad' : 'is-ok'" aria-hidden="true">
            <i class="pi" :class="kpi.issues > 0 ? 'pi-exclamation-triangle' : 'pi-check-circle'" />
          </span>
        </button>
      </div>
    </div>

    <!-- 2. Infrastructure Stack Dock -->
    <HomePinnedSection :stack="stackItems" />

    <!-- 3. Sites Workspace -->
    <section class="panel home-sites-card" data-tour="home-table">
      <DataTable
        v-if="loading"
        :value="[{}, {}, {}, {}]"
        :loading="true"
      >
        <Column :header="t('table.app_domain')" />
        <Column :header="t('table.php')" />
        <Column :header="t('table.document_root')" />
      </DataTable>

      <div v-else-if="serverEntries.length === 0" class="home-empty-state">
        <span class="home-empty-icon" aria-hidden="true">
          <i class="pi pi-server" />
        </span>
        <h3>{{ t('servers.empty') }}</h3>
        <p>{{ t('home.empty_desc') }}</p>
        <div class="home-empty-actions">
          <Button
            type="button"
            icon="pi pi-plus"
            :label="t('home.empty_add')"
            :disabled="busy"
            @click="openAdd"
          />
          <Button
            type="button"
            severity="secondary"
            outlined
            icon="pi pi-sparkles"
            :label="t('nav.wizard')"
            :disabled="busy"
            @click="router.push({ name: 'project-wizard' })"
          />
          <Button
            type="button"
            severity="secondary"
            outlined
            icon="pi pi-upload"
            :label="t('transfer.import')"
            :disabled="busy"
            @click="importInput?.click()"
          />
        </div>
      </div>

      <template v-else>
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

          <div class="home-site-tools-right">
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

            <div class="home-view-switch" role="group" :aria-label="t('home.view_mode')">
              <button
                type="button"
                class="home-view-btn"
                :aria-pressed="viewMode === 'list' ? 'true' : 'false'"
                :title="t('home.view_list')"
                :aria-label="t('home.view_list')"
                @click="setViewMode('list')"
              >
                <i class="pi pi-bars" aria-hidden="true" />
              </button>
              <button
                type="button"
                class="home-view-btn"
                :aria-pressed="viewMode === 'grid' ? 'true' : 'false'"
                :title="t('home.view_grid')"
                :aria-label="t('home.view_grid')"
                @click="setViewMode('grid')"
              >
                <i class="pi pi-th-large" aria-hidden="true" />
              </button>
            </div>
          </div>
        </div>

        <div class="home-sites-body">
          <ul class="home-site-list" :class="{ 'is-grid': viewMode === 'grid' }">
            <li
              v-for="item in visibleEntries"
              :key="item.key"
              class="home-site"
              :class="[`is-rail-${rowTone(item)}`, { 'is-disabled': !isServerEnabled(item.server) }]"
            >
              <div class="home-site-left">
                <div class="home-site-tile" :class="`is-${rowTone(item)}`" :title="tileTitle(item)">
                  <strong>{{ tileCode(item) }}</strong>
                  <small>{{ tileSub(item) }}</small>
                </div>

                <div class="home-site-main">
                  <div class="home-site-name">
                    <strong>{{ item.server.APP_NAME }}</strong>
                    <span v-if="frameworkBadge(item.server)" class="home-site-fw">
                      {{ frameworkBadge(item.server) }}
                    </span>
                    <Tag
                      v-if="!isServerEnabled(item.server)"
                      :value="t('servers.disabled_badge')"
                      severity="secondary"
                      rounded
                    />
                    <Tag
                      v-if="item.server.DOMAIN_NAME && isSslEnabled(item.server)"
                      :value="
                        item.server.ssl_mode === 'uploaded'
                          ? `HTTPS · ${t('ssl.badge_uploaded')}`
                          : `HTTPS · ${t('ssl.badge_generated')}`
                      "
                      :severity="item.server.ssl_mode === 'uploaded' ? 'success' : 'info'"
                      rounded
                    />
                    <Select
                      v-if="item.server.env_files?.length || item.server.ENV_FILE"
                      :model-value="item.server.ENV_FILE || ''"
                      :options="envFileOptions(item.server)"
                      option-label="label"
                      option-value="value"
                      :disabled="busy"
                      size="small"
                      class="home-site-env-file"
                      :title="t('form.env_file')"
                      :aria-label="t('form.env_file')"
                      @update:model-value="(value) => setServerEnvFile(item.key, value)"
                    />
                    <Tag
                      v-if="tunnels[item.key]?.state === 'on'"
                      :value="t('tunnel.button_on')"
                      severity="warn"
                      rounded
                    />
                  </div>

                  <div class="home-site-links">
                    <a
                      v-if="item.server.DOMAIN_NAME"
                      :href="siteUrl(item.server.DOMAIN_NAME, isSslEnabled(item.server), item.server)"
                      target="_blank"
                      rel="noreferrer"
                      class="home-site-url"
                    >
                      <i
                        v-if="isSslEnabled(item.server)"
                        class="pi pi-lock home-site-lock"
                        aria-hidden="true"
                      />
                      {{ siteUrl(item.server.DOMAIN_NAME, isSslEnabled(item.server), item.server) }}
                    </a>
                    <span v-else class="home-site-muted">{{ t('servers.no_domain') }}</span>

                    <div class="home-site-path">
                      <i class="pi pi-folder" aria-hidden="true" />
                      <code class="home-doc-root" :title="item.server.SERVER_PATH"><span
                          v-if="docRootParts(item.server.SERVER_PATH).prefix"
                          class="home-doc-root-prefix"
                        >{{ docRootParts(item.server.SERVER_PATH).prefix }}</span>{{ docRootParts(item.server.SERVER_PATH).rest }}</code>
                    </div>
                  </div>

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
                    <a :href="siteUrl(item.server.DOMAIN_NAME, false, item.server)" target="_blank" rel="noreferrer" class="home-site-http-alt">
                      HTTP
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
              </div>

              <div class="home-site-right">
                <!-- The request path: web server, then the site's PHP container -->
                <div class="home-route" :title="item.server.CONTAINER_PHP_VERSION" :aria-label="t('servers.route')">
                  <span class="home-route-node">{{ webServerLabel(item.server) }}</span>
                  <i class="pi pi-arrow-right" aria-hidden="true" />
                  <span class="home-route-node" :class="`is-${serverPhpState(item.server)}`">
                    <span class="home-route-dot" :class="`is-${serverPhpState(item.server)}`" aria-hidden="true" />
                    {{ serverPhpLabel(item.server) }}
                  </span>
                  <span v-if="serverPhpState(item.server) !== 'running'" class="home-route-note">
                    {{ stateLabel(serverPhpState(item.server)) }}
                  </span>
                </div>

                <div class="home-row-toolbar">
                  <Button
                    type="button"
                    severity="secondary"
                    outlined
                    size="small"
                    icon="pi pi-desktop"
                    :label="t('action.terminal')"
                    :title="serverPhpRunning(item.server) ? '' : t('terminal.container_not_running')"
                    :disabled="busy || !serverPhpRunning(item.server)"
                    @click="openTerminal(item)"
                  />
                  <Button
                    type="button"
                    severity="secondary"
                    outlined
                    size="small"
                    icon="pi pi-file"
                    :label="t('action.logs')"
                    :disabled="busy"
                    @click="openSourceLogs(item)"
                  />
                  <Button
                    v-if="item.server.has_env"
                    type="button"
                    severity="secondary"
                    outlined
                    size="small"
                    icon="pi pi-sliders-h"
                    label=".env"
                    :disabled="busy"
                    @click="openSiteEnv(item)"
                  />
                  <Button
                    type="button"
                    text
                    size="small"
                    icon="pi pi-sitemap"
                    :title="t('servers.ip_toggle')"
                    aria-label="IP"
                    aria-haspopup="dialog"
                    @click="toggleIps($event, item)"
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
              </div>
            </li>
          </ul>
          <p v-if="!visibleEntries.length" class="home-site-empty">{{ t('servers.no_match') }}</p>
        </div>

        <SiteTunnelDialog
          :server-key="tunnelKey"
          :domain="data.servers?.[tunnelKey]?.DOMAIN_NAME || ''"
          :tunnel="tunnels[tunnelKey]"
          @close="tunnelKey = ''"
          @refresh="loadTunnels"
        />
      </template>
    </section>
  </div>

  <ServerFormDialog ref="serverDialog" />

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
