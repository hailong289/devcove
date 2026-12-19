<script setup>
import { computed, onActivated, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Checkbox from 'primevue/checkbox'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Tag from 'primevue/tag'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'

const INFRA_LIST = ['mysql', 'postgres', 'redis', 'rabbitmq', 'kafka', 'mailpit', 'minio']
const INFRA_ICONS = {
  mysql: 'pi-database',
  postgres: 'pi-database',
  redis: 'pi-bolt',
  rabbitmq: 'pi-send',
  kafka: 'pi-sitemap',
  mailpit: 'pi-envelope',
  minio: 'pi-cloud',
}
const KIND_META = {
  infra: { label: 'workspaces.infra_label', icon: 'pi-database' },
  php: { label: 'workspaces.php_label', icon: 'pi-code' },
  supervisor: { label: 'workspaces.workers_label', icon: 'pi-cog' },
  nginx: { label: 'workspaces.web_label', icon: 'pi-server' },
}
const STATUS_SEVERITY = { running: 'success', partial: 'warn', stopped: 'secondary' }
const PROGRESS_POLL_MS = 800

const { t, te, locale } = useI18n()
const { data, showToast, translateApiError, siteUrl } = useManager()

const workspaces = ref([])
const loading = ref(true)
const runningId = ref('')
const dialogOpen = ref(false)
const saving = ref(false)
const editingId = ref('')
const serviceBusy = ref('')
const suggestNote = ref('')
const searchQuery = ref('')
const statusFilter = ref('all')
const showSafetyGuide = ref(false)

const form = ref(emptyForm())

function emptyForm() {
  return {
    name: '',
    description: '',
    sites: [],
    php_services: [],
    infra_services: [],
    supervisor_services: [],
    include_nginx: true,
  }
}

const phpByContainer = computed(() =>
  Object.fromEntries(
    Object.entries(data.php_controllers?.targets || {}).map(([service, target]) => [target?.container, service]),
  ),
)

const siteOptions = computed(() =>
  Object.entries(data.servers || {}).map(([key, srv]) => ({
    key,
    label: srv?.DOMAIN_NAME || srv?.APP_NAME || key,
    app: srv?.APP_NAME || key,
    php: phpByContainer.value[srv?.CONTAINER_PHP_VERSION] || '',
    ssl: srv?.SSL_ENABLED === true || srv?.ssl_enabled === true,
  })),
)

const phpOptions = computed(() =>
  Object.entries(data.php_controllers?.targets || {}).map(([service, target]) => ({
    service,
    label: target?.label || service,
  })),
)

const supervisorOptions = computed(() =>
  Object.entries(data.supervisor_services?.targets || {}).map(([service, target]) => ({
    service,
    label: target?.label || service,
  })),
)

// PHP the backend adds on its own for each picked site (WorkspaceStore::memberSteps).
const sitePhp = computed(() =>
  form.value.sites
    .map((key) => ({ site: siteName(key), php: phpByContainer.value[data.servers?.[key]?.CONTAINER_PHP_VERSION] }))
    .filter((item) => item.php && !form.value.php_services.includes(item.php)),
)

const autoPhpMap = computed(() => {
  const map = new Map()
  for (const item of sitePhp.value) {
    if (!map.has(item.php)) map.set(item.php, [])
    map.get(item.php).push(item.site)
  }
  return map
})

const previewSteps = computed(() => {
  const steps = []
  for (const svc of form.value.infra_services) {
    steps.push({ kind: 'infra', service: svc })
  }
  const phpSet = new Set(form.value.php_services)
  for (const item of sitePhp.value) phpSet.add(item.php)
  for (const svc of phpSet) {
    steps.push({ kind: 'php', service: svc })
  }
  for (const svc of form.value.supervisor_services) {
    steps.push({ kind: 'supervisor', service: svc })
  }
  if (form.value.include_nginx) {
    steps.push({ kind: 'nginx', service: 'nginx' })
  }
  return steps
})

const kpi = computed(() => {
  const list = workspaces.value
  let running = 0
  let partial = 0
  let stopped = 0
  const serviceStates = new Map()
  for (const ws of list) {
    if (ws.status === 'running') running += 1
    else if (ws.status === 'partial') partial += 1
    else stopped += 1
    for (const comp of ws.components || []) {
      if (!serviceStates.has(comp.service) || comp.state === 'running') {
        serviceStates.set(comp.service, comp.state)
      }
    }
  }
  let activeServices = 0
  for (const state of serviceStates.values()) {
    if (state === 'running') activeServices += 1
  }
  return {
    total: list.length,
    running,
    partial,
    stopped,
    activeServices,
    totalServices: serviceStates.size,
  }
})

const filterOptions = computed(() => [
  { key: 'all', label: t('workspaces.filter_all'), count: kpi.value.total, tone: 'is-all' },
  { key: 'running', label: t('workspaces.filter_running'), count: kpi.value.running, tone: 'is-ok' },
  { key: 'partial', label: t('workspaces.filter_partial'), count: kpi.value.partial, tone: 'is-warn' },
  { key: 'stopped', label: t('workspaces.filter_stopped'), count: kpi.value.stopped, tone: 'is-muted' },
])

const filteredWorkspaces = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  return workspaces.value.filter((ws) => {
    if (statusFilter.value !== 'all' && ws.status !== statusFilter.value) return false
    if (!q) return true
    const haystack = [
      ws.name,
      ws.description,
      ...(ws.sites || []).map(siteName),
      ...(ws.components || []).map((c) => c.service),
    ]
      .filter(Boolean)
      .join(' ')
      .toLowerCase()
    return haystack.includes(q)
  })
})

const hasActiveFilter = computed(() => searchQuery.value.trim() !== '' || statusFilter.value !== 'all')

function clearFilters() {
  searchQuery.value = ''
  statusFilter.value = 'all'
}

function siteName(key) {
  const srv = data.servers?.[key]
  return srv?.DOMAIN_NAME || srv?.APP_NAME || key
}

function siteSsl(key) {
  const srv = data.servers?.[key]
  return srv?.SSL_ENABLED === true || srv?.ssl_enabled === true
}

function siteHref(key) {
  const srv = data.servers?.[key]
  return srv?.DOMAIN_NAME ? siteUrl(srv.DOMAIN_NAME, siteSsl(key), srv) : ''
}

function componentGroups(ws) {
  return Object.keys(KIND_META)
    .map((kind) => {
      const items = (ws.components || []).filter((c) => c.kind === kind)
      const running = items.filter((c) => c.state === 'running').length
      return { kind, items, running, total: items.length }
    })
    .filter((group) => group.items.length)
}

function ratioPercent(ws) {
  if (!ws.total_count) return 0
  return Math.round((ws.running_count / ws.total_count) * 100)
}

function stateLabel(state) {
  return te(`workspaces.container_state.${state}`) ? t(`workspaces.container_state.${state}`) : state
}

function stepLabel(step) {
  const key = `workspaces.step_${step.reason || step.status}`
  return te(key) ? t(key) : step.reason || step.status
}

function toggleArray(field, value, checked) {
  const set = new Set(form.value[field])
  if (checked) set.add(value)
  else set.delete(value)
  form.value[field] = [...set]
}

function stateSeverity(state) {
  if (state === 'running') return 'success'
  if (state === 'stopped') return 'secondary'
  if (state === 'error') return 'danger'
  return 'warn'
}

function stepSeverity(status) {
  if (status === 'ok' || status === 'already_ok') return 'success'
  if (status === 'skipped') return 'info'
  return 'danger'
}

// Picking a site pre-fills the infra and worker its env file points at; PHP is added by the backend.
async function toggleSite(key, checked) {
  toggleArray('sites', key, checked)
  if (!checked) return
  try {
    const { suggestion } = await apiGet(`/api/workspaces/suggest?site=${encodeURIComponent(key)}`)
    const workers = new Set(supervisorOptions.value.map((o) => o.service))
    const added = []
    for (const svc of suggestion.infra_services || []) {
      if (INFRA_LIST.includes(svc) && !form.value.infra_services.includes(svc)) {
        form.value.infra_services.push(svc)
        added.push(svc)
      }
    }
    for (const svc of suggestion.supervisor_services || []) {
      if (workers.has(svc) && !form.value.supervisor_services.includes(svc)) {
        form.value.supervisor_services.push(svc)
        added.push(svc)
      }
    }
    suggestNote.value = added.length
      ? t('workspaces.suggest_added', { site: siteName(key), list: added.join(', ') })
      : suggestion.env_found
        ? ''
        : t('workspaces.suggest_no_env', { site: siteName(key) })
  } catch {
    // Suggestions are a convenience; the site is still selected.
  }
}

function formatTime(iso) {
  if (!iso) return ''
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? iso : date.toLocaleString(locale.value)
}

async function load({ silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const res = await apiGet('/api/workspaces')
    workspaces.value = res.workspaces || []
  } catch (error) {
    if (!silent) showToast('failure', translateApiError(error))
  } finally {
    loading.value = false
  }
}

function openCreate() {
  editingId.value = ''
  suggestNote.value = ''
  form.value = emptyForm()
  dialogOpen.value = true
}

function openEdit(ws) {
  editingId.value = ws.id
  suggestNote.value = ''
  form.value = {
    name: ws.name || '',
    description: ws.description || '',
    sites: [...(ws.sites || [])],
    php_services: [...(ws.php_services || [])],
    infra_services: [...(ws.infra_services || [])],
    supervisor_services: [...(ws.supervisor_services || [])],
    include_nginx: ws.include_nginx !== false,
  }
  dialogOpen.value = true
}

async function saveWorkspace() {
  saving.value = true
  try {
    const method = editingId.value ? 'PUT' : 'POST'
    const url = editingId.value ? `/api/workspaces/${editingId.value}` : '/api/workspaces'
    const res = await apiSend(method, url, form.value)
    workspaces.value = res.workspaces || []
    dialogOpen.value = false
    showToast('success', t(res.message_key, res.message_parameters || {}))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    saving.value = false
  }
}

// Mirrors WorkspaceStore::planSteps: components come in start order; stop reverses it and keeps services another active workspace uses.
function planMessage(ws, action) {
  const comps = ws.components || []
  const names = (list) => list.map((c) => c.service).join(' → ') || t('workspaces.plan_none')
  if (action === 'start') {
    return [t('workspaces.start_confirm', { name: ws.name }), t('workspaces.plan_start', { list: names(comps) })].join('\n\n')
  }
  const kept = comps.filter((c) => c.used_by?.length)
  const lines = [t('workspaces.plan_stop', { list: names([...comps].reverse().filter((c) => !c.used_by?.length)) })]
  for (const c of kept) lines.push(t('workspaces.plan_keep', { service: c.service, list: c.used_by.join(', ') }))
  return [t('workspaces.stop_confirm', { name: ws.name }), lines.join('\n'), t('workspaces.plan_safe')].join('\n\n')
}

async function runWorkspace(ws, action) {
  const confirmed = await confirmDialog(planMessage(ws, action), {
    acceptLabel: t(action === 'start' ? 'workspaces.start' : 'workspaces.stop'),
    rejectLabel: t('action.cancel'),
    acceptSeverity: action === 'stop' ? 'warn' : 'primary',
  })
  if (!confirmed) return

  runningId.value = `${ws.id}:${action}`
  // The backend records each step as it goes; polling the list shows them live.
  const poll = setInterval(() => load({ silent: true }), PROGRESS_POLL_MS)
  try {
    const res = await apiSend('POST', `/api/workspaces/${ws.id}/${action}`, {})
    clearInterval(poll)
    workspaces.value = res.workspaces || []
    const sev = res.run?.failed > 0 ? 'failure' : 'success'
    showToast(sev, t(res.message_key, res.message_parameters || {}))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    clearInterval(poll)
    runningId.value = ''
  }
}

async function runService(ws, comp, action) {
  if (action === 'stop' && comp.used_by?.length) {
    const confirmed = await confirmDialog(
      t('workspaces.service_stop_shared', { service: comp.service, list: comp.used_by.join(', ') }),
      {
        acceptLabel: t('workspaces.service_stop'),
        rejectLabel: t('action.cancel'),
        acceptSeverity: 'warn',
      },
    )
    if (!confirmed) return
  }
  serviceBusy.value = `${ws.id}:${comp.service}`
  try {
    const res = await apiSend('POST', `/api/workspaces/${ws.id}/services/${encodeURIComponent(comp.service)}/${action}`, {})
    workspaces.value = res.workspaces || []
    showToast('success', t(res.message_key, res.message_parameters || {}))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    serviceBusy.value = ''
  }
}

async function deleteWorkspace(ws) {
  const confirmed = await confirmDialog(t('workspaces.delete_confirm', { name: ws.name }), {
    acceptLabel: t('action.delete'),
    rejectLabel: t('action.cancel'),
    acceptSeverity: 'danger',
  })
  if (!confirmed) return

  try {
    const res = await apiSend('DELETE', `/api/workspaces/${ws.id}`, {})
    workspaces.value = res.workspaces || []
    showToast('success', t(res.message_key || 'workspaces.deleted'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  }
}

onMounted(() => load())
onActivated(() => load({ silent: true }))
</script>

<template>
  <section class="panel workspaces-page">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <h2>{{ t('workspaces.title') }}</h2>
          <p class="workspaces-subtitle">{{ t('workspaces.subtitle') }}</p>
        </div>
        <div class="panel-heading-actions">
          <Button
            type="button"
            icon="pi pi-info-circle"
            severity="secondary"
            text
            size="small"
            :label="t('workspaces.how_it_works')"
            :aria-expanded="showSafetyGuide"
            @click="showSafetyGuide = !showSafetyGuide"
          />
          <Button
            type="button"
            icon="pi pi-refresh"
            severity="secondary"
            outlined
            size="small"
            :label="t('activity.refresh')"
            :loading="loading"
            @click="load()"
          />
          <Button
            type="button"
            icon="pi pi-plus"
            size="small"
            :label="t('workspaces.create')"
            @click="openCreate"
          />
        </div>
      </div>
    </div>

    <div class="panel-body workspaces-body">
      <Message v-if="showSafetyGuide" severity="info" :closable="true" @close="showSafetyGuide = false">
        {{ t('workspaces.safety_notice') }}
      </Message>

      <div v-if="workspaces.length > 0" class="workspaces-kpi-grid">
        <div class="home-kpi-card">
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('workspaces.kpi_total') }}</span>
            <strong class="home-kpi-value">{{ kpi.total }}</strong>
          </div>
          <span class="home-kpi-icon is-primary" aria-hidden="true">
            <i class="pi pi-th-large" />
          </span>
        </div>

        <div class="home-kpi-card">
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('workspaces.kpi_running') }}</span>
            <strong class="home-kpi-value">{{ kpi.running }} / {{ kpi.total }}</strong>
          </div>
          <span class="home-kpi-icon is-ok" aria-hidden="true">
            <i class="pi pi-play-circle" />
          </span>
        </div>

        <div class="home-kpi-card">
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('workspaces.kpi_partial') }}</span>
            <strong class="home-kpi-value">{{ kpi.partial }}</strong>
          </div>
          <span class="home-kpi-icon" :class="kpi.partial > 0 ? 'is-warn' : 'is-primary'" aria-hidden="true">
            <i class="pi pi-sliders-h" />
          </span>
        </div>

        <div class="home-kpi-card">
          <div class="home-kpi-copy">
            <span class="home-kpi-label">{{ t('workspaces.kpi_services') }}</span>
            <strong class="home-kpi-value">{{ kpi.activeServices }} / {{ kpi.totalServices }}</strong>
          </div>
          <span class="home-kpi-icon is-primary" aria-hidden="true">
            <i class="pi pi-box" />
          </span>
        </div>
      </div>

      <div v-if="workspaces.length > 0" class="workspaces-toolbar">
        <div class="workspaces-search">
          <i class="pi pi-search workspaces-search-icon" aria-hidden="true" />
          <InputText
            v-model="searchQuery"
            :placeholder="t('workspaces.search_placeholder')"
            size="small"
            fluid
          />
          <Button
            v-if="searchQuery"
            type="button"
            icon="pi pi-times"
            severity="secondary"
            text
            rounded
            size="small"
            class="workspaces-search-clear"
            :aria-label="t('workspaces.clear_filters')"
            @click="searchQuery = ''"
          />
        </div>

        <div class="workspaces-filters" role="group" :aria-label="t('workspaces.title')">
          <button
            v-for="opt in filterOptions"
            :key="opt.key"
            type="button"
            class="home-site-filter"
            :class="opt.tone"
            :aria-pressed="statusFilter === opt.key"
            @click="statusFilter = opt.key"
          >
            <span class="home-site-filter-dot" aria-hidden="true" />
            <span>{{ opt.label }}</span>
            <span class="home-site-filter-count">{{ opt.count }}</span>
          </button>
        </div>
      </div>

      <div v-if="loading && workspaces.length === 0" class="workspace-grid" aria-busy="true">
        <div v-for="n in 2" :key="n" class="workspace-card workspace-card-skeleton">
          <div class="workspace-skel-line is-title" />
          <div class="workspace-skel-line is-sub" />
          <div class="workspace-skel-bar" />
          <div class="workspace-skel-row" />
          <div class="workspace-skel-row" />
          <div class="workspace-skel-row" />
        </div>
      </div>

      <div v-else-if="workspaces.length === 0" class="home-empty-state workspace-empty-state">
        <span class="home-empty-icon" aria-hidden="true">
          <i class="pi pi-th-large" />
        </span>
        <h3>{{ t('workspaces.empty_title') }}</h3>
        <p>{{ t('workspaces.empty') }}</p>
        <div class="home-empty-actions">
          <Button
            type="button"
            icon="pi pi-plus"
            :label="t('workspaces.create')"
            @click="openCreate"
          />
        </div>
      </div>

      <div v-else-if="filteredWorkspaces.length === 0" class="home-empty-state workspace-empty-state">
        <span class="home-empty-icon" aria-hidden="true">
          <i class="pi pi-filter-slash" />
        </span>
        <h3>{{ t('workspaces.no_match') }}</h3>
        <div v-if="hasActiveFilter" class="home-empty-actions">
          <Button
            type="button"
            severity="secondary"
            outlined
            size="small"
            icon="pi pi-times"
            :label="t('workspaces.clear_filters')"
            @click="clearFilters"
          />
        </div>
      </div>

      <div v-else class="workspace-grid">
        <article
          v-for="ws in filteredWorkspaces"
          :key="ws.id"
          class="workspace-card"
          :class="`is-${ws.status}`"
        >
          <header class="workspace-card-head">
            <div class="workspace-card-title">
              <div class="workspace-title-row">
                <span class="workspace-status-dot" :class="`is-${ws.status}`" aria-hidden="true" />
                <h3>{{ ws.name }}</h3>
              </div>
              <p v-if="ws.description" class="workspace-desc">{{ ws.description }}</p>
            </div>
            <div class="workspace-head-tags">
              <Tag
                :value="t(`workspaces.status_${ws.status}`, { running: ws.running_count, total: ws.total_count })"
                :severity="STATUS_SEVERITY[ws.status]"
                rounded
              />
            </div>
          </header>

          <div v-if="ws.total_count > 0" class="workspace-health-bar" :title="t('workspaces.services_ratio', { running: ws.running_count, total: ws.total_count })">
            <span
              class="workspace-health-fill"
              :class="`is-${ws.status}`"
              :style="{ width: `${ratioPercent(ws)}%` }"
            />
          </div>

          <div v-if="ws.sites?.length" class="workspace-sites">
            <a
              v-for="siteKey in ws.sites"
              :key="siteKey"
              class="workspace-chip"
              :href="siteHref(siteKey) || undefined"
              target="_blank"
              rel="noreferrer"
            >
              <i
                :class="['pi', siteSsl(siteKey) ? 'pi-lock' : 'pi-globe', 'workspace-chip-lead']"
                aria-hidden="true"
              />
              <span>{{ siteName(siteKey) }}</span>
              <i v-if="siteHref(siteKey)" class="pi pi-external-link workspace-chip-ext" aria-hidden="true" />
            </a>
          </div>

          <div class="workspace-groups-wrap">
            <div v-for="group in componentGroups(ws)" :key="group.kind" class="workspace-group-block">
              <div class="workspace-group-head">
                <span class="workspace-group-title">
                  <i :class="['pi', KIND_META[group.kind].icon]" aria-hidden="true" />
                  {{ t(KIND_META[group.kind].label) }}
                </span>
                <span class="workspace-group-ratio">{{ group.running }}/{{ group.total }}</span>
              </div>
              <ul class="workspace-components">
                <li v-for="comp in group.items" :key="comp.service" :class="`is-${comp.state}`">
                  <div class="workspace-comp-info">
                    <div class="workspace-comp-name">
                      <span class="workspace-comp-dot" :class="`is-${comp.state}`" aria-hidden="true" />
                      <code>{{ comp.service }}</code>
                    </div>
                    <div v-if="comp.via_sites?.length || comp.used_by?.length" class="workspace-comp-meta">
                      <span
                        v-if="comp.via_sites?.length"
                        class="workspace-meta-pill is-site"
                        :title="t('workspaces.via_sites', { list: comp.via_sites.map(siteName).join(', ') })"
                      >
                        <i class="pi pi-link" aria-hidden="true" />
                        {{ comp.via_sites.map(siteName).join(', ') }}
                      </span>
                      <span
                        v-if="comp.used_by?.length"
                        class="workspace-meta-pill is-shared"
                        :title="t('workspaces.used_by', { list: comp.used_by.join(', ') })"
                      >
                        <i class="pi pi-share-alt" aria-hidden="true" />
                        {{ comp.used_by.join(', ') }}
                      </span>
                    </div>
                  </div>
                  <div class="workspace-comp-side">
                    <Tag :value="stateLabel(comp.state)" :severity="stateSeverity(comp.state)" rounded />
                    <Button
                      v-if="comp.state !== 'not_created'"
                      type="button"
                      size="small"
                      text
                      rounded
                      :severity="comp.state === 'running' ? 'warn' : 'success'"
                      :icon="comp.state === 'running' ? 'pi pi-stop' : 'pi pi-play'"
                      :aria-label="t(comp.state === 'running' ? 'workspaces.service_stop' : 'workspaces.service_start') + ' ' + comp.service"
                      :title="t(comp.state === 'running' ? 'workspaces.service_stop' : 'workspaces.service_start')"
                      :loading="serviceBusy === `${ws.id}:${comp.service}`"
                      :disabled="!!serviceBusy || !!runningId"
                      @click="runService(ws, comp, comp.state === 'running' ? 'stop' : 'start')"
                    />
                    <span v-else class="workspace-comp-btn-spacer" aria-hidden="true" />
                  </div>
                </li>
              </ul>
            </div>
          </div>

          <div v-if="ws.last_run?.status === 'running'" class="workspace-progress" role="status">
            <div class="workspace-last-run-head">
              <i class="pi pi-spin pi-spinner" aria-hidden="true" />
              <strong>
                {{ t(ws.last_run.action === 'start' ? 'workspaces.progress_start' : 'workspaces.progress_stop', { service: ws.last_run.current }) }}
              </strong>
              <small>{{ ws.last_run.steps.length }}/{{ ws.last_run.total }}</small>
            </div>
            <div class="workspace-progress-bar">
              <span :style="{ width: `${(ws.last_run.steps.length / Math.max(ws.last_run.total, 1)) * 100}%` }" />
            </div>
          </div>

          <details v-else-if="ws.last_run" class="workspace-last-run" :open="ws.last_run.failed > 0">
            <summary class="workspace-last-run-head">
              <i class="pi pi-chevron-right workspace-last-run-chevron" aria-hidden="true" />
              <strong>{{ t('workspaces.last_run', { action: t(`workspaces.${ws.last_run.action}`) }) }}</strong>
              <Tag
                v-if="ws.last_run.failed > 0"
                :value="t('workspaces.failed_count', { count: ws.last_run.failed }, ws.last_run.failed)"
                severity="danger"
                rounded
              />
              <small>{{ formatTime(ws.last_run.ran_at) }}</small>
            </summary>
            <ul class="workspace-step-list">
              <li v-for="(step, idx) in ws.last_run.steps" :key="idx">
                <code>{{ step.service }}</code>
                <Tag :value="stepLabel(step)" :severity="stepSeverity(step.status)" rounded />
                <small v-if="step.used_by?.length">{{ step.used_by.join(', ') }}</small>
                <small v-else-if="step.detail" class="p-error">{{ step.detail }}</small>
              </li>
            </ul>
          </details>

          <footer class="workspace-card-actions">
            <div class="workspace-card-actions-primary">
              <Button
                type="button"
                size="small"
                icon="pi pi-play"
                :label="t('workspaces.start')"
                :loading="runningId === `${ws.id}:start`"
                :disabled="!!runningId || ws.status === 'running'"
                @click="runWorkspace(ws, 'start')"
              />
              <Button
                type="button"
                size="small"
                severity="warn"
                outlined
                icon="pi pi-stop"
                :label="t('workspaces.stop')"
                :loading="runningId === `${ws.id}:stop`"
                :disabled="!!runningId || ws.status === 'stopped'"
                @click="runWorkspace(ws, 'stop')"
              />
            </div>
            <div class="workspace-card-actions-manage">
              <Button
                type="button"
                size="small"
                severity="secondary"
                outlined
                icon="pi pi-pencil"
                :title="t('action.edit')"
                :aria-label="t('action.edit')"
                @click="openEdit(ws)"
              />
              <Button
                type="button"
                size="small"
                severity="danger"
                text
                icon="pi pi-trash"
                :title="t('action.delete')"
                :aria-label="t('action.delete')"
                @click="deleteWorkspace(ws)"
              />
            </div>
          </footer>
        </article>
      </div>
    </div>

    <Dialog
      v-model:visible="dialogOpen"
      modal
      dismissable-mask
      :header="editingId ? t('workspaces.edit_title') : t('workspaces.create_title')"
      :style="{ width: 'min(760px, 95vw)' }"
    >
      <div class="workspace-form">
        <div class="workspace-form-grid">
          <label class="workspace-field">
            <span>{{ t('workspaces.field_name') }}</span>
            <InputText v-model="form.name" :placeholder="t('workspaces.name_placeholder')" fluid />
          </label>
          <label class="workspace-field">
            <span>{{ t('workspaces.field_description') }}</span>
            <InputText v-model="form.description" :placeholder="t('workspaces.desc_placeholder')" fluid />
          </label>
        </div>

        <div class="workspace-form-section">
          <div class="workspace-section-head">
            <strong>
              <i class="pi pi-globe" aria-hidden="true" />
              {{ t('workspaces.sites_label') }}
            </strong>
            <span v-if="form.sites.length" class="workspace-section-count">{{ form.sites.length }}</span>
          </div>
          <div v-if="siteOptions.length" class="workspace-tiles">
            <label
              v-for="site in siteOptions"
              :key="site.key"
              class="workspace-tile"
              :class="{ 'is-selected': form.sites.includes(site.key) }"
            >
              <Checkbox
                :model-value="form.sites.includes(site.key)"
                binary
                @update:model-value="(v) => toggleSite(site.key, v)"
              />
              <span class="workspace-tile-copy">
                <span class="workspace-tile-label">{{ site.label }}</span>
                <small v-if="site.php" class="workspace-tile-sub">{{ site.php }}</small>
              </span>
            </label>
          </div>
          <small v-else class="workspace-form-note">{{ t('workspaces.sites_empty') }}</small>
          <small class="workspace-form-note">{{ t('workspaces.sites_hint') }}</small>
          <Message v-if="suggestNote" severity="success" size="small" :closable="true" @close="suggestNote = ''">
            {{ suggestNote }}
          </Message>
        </div>

        <div class="workspace-form-section">
          <div class="workspace-section-head">
            <strong>
              <i class="pi pi-code" aria-hidden="true" />
              {{ t('workspaces.php_label') }}
            </strong>
            <span v-if="form.php_services.length + autoPhpMap.size" class="workspace-section-count">
              {{ form.php_services.length + autoPhpMap.size }}
            </span>
          </div>
          <div class="workspace-tiles">
            <label
              v-for="php in phpOptions"
              :key="php.service"
              class="workspace-tile"
              :class="{
                'is-selected': form.php_services.includes(php.service),
                'is-auto': !form.php_services.includes(php.service) && autoPhpMap.has(php.service),
              }"
              :title="
                autoPhpMap.has(php.service)
                  ? t('workspaces.php_from_site', { php: php.service, site: autoPhpMap.get(php.service).join(', ') })
                  : undefined
              "
            >
              <Checkbox
                :model-value="form.php_services.includes(php.service)"
                binary
                @update:model-value="(v) => toggleArray('php_services', php.service, v)"
              />
              <span class="workspace-tile-label">{{ php.label }}</span>
              <span v-if="autoPhpMap.has(php.service)" class="workspace-auto-tag">
                <i class="pi pi-link" aria-hidden="true" />
                {{ t('workspaces.auto_badge') }}
              </span>
            </label>
          </div>
        </div>

        <div class="workspace-form-section">
          <div class="workspace-section-head">
            <strong>
              <i class="pi pi-database" aria-hidden="true" />
              {{ t('workspaces.infra_label') }}
            </strong>
            <span v-if="form.infra_services.length" class="workspace-section-count">{{ form.infra_services.length }}</span>
          </div>
          <div class="workspace-tiles">
            <label
              v-for="svc in INFRA_LIST"
              :key="svc"
              class="workspace-tile"
              :class="{ 'is-selected': form.infra_services.includes(svc) }"
            >
              <Checkbox
                :model-value="form.infra_services.includes(svc)"
                binary
                @update:model-value="(v) => toggleArray('infra_services', svc, v)"
              />
              <i :class="['pi', INFRA_ICONS[svc] || 'pi-box', 'workspace-tile-icon']" aria-hidden="true" />
              <span class="workspace-tile-label">{{ svc }}</span>
            </label>
          </div>
        </div>

        <div v-if="supervisorOptions.length" class="workspace-form-section">
          <div class="workspace-section-head">
            <strong>
              <i class="pi pi-cog" aria-hidden="true" />
              {{ t('workspaces.workers_label') }}
            </strong>
            <span v-if="form.supervisor_services.length" class="workspace-section-count">
              {{ form.supervisor_services.length }}
            </span>
          </div>
          <div class="workspace-tiles">
            <label
              v-for="sup in supervisorOptions"
              :key="sup.service"
              class="workspace-tile"
              :class="{ 'is-selected': form.supervisor_services.includes(sup.service) }"
            >
              <Checkbox
                :model-value="form.supervisor_services.includes(sup.service)"
                binary
                @update:model-value="(v) => toggleArray('supervisor_services', sup.service, v)"
              />
              <span class="workspace-tile-label">{{ sup.label }}</span>
            </label>
          </div>
        </div>

        <label class="workspace-nginx-toggle" :class="{ 'is-selected': form.include_nginx }">
          <Checkbox v-model="form.include_nginx" binary />
          <span class="workspace-tile-copy">
            <strong>{{ t('workspaces.include_nginx') }}</strong>
            <small>{{ t('workspaces.include_nginx_desc') }}</small>
          </span>
        </label>

        <div class="workspace-order-preview">
          <small class="workspace-group-title">{{ t('workspaces.preview_order') }}</small>
          <div v-if="previewSteps.length" class="workspace-order-chain">
            <template v-for="(step, idx) in previewSteps" :key="step.kind + step.service">
              <span class="workspace-order-node" :class="`is-${step.kind}`">
                <i :class="['pi', KIND_META[step.kind].icon]" aria-hidden="true" />
                {{ step.service }}
              </span>
              <i v-if="idx < previewSteps.length - 1" class="pi pi-arrow-right workspace-order-arrow" aria-hidden="true" />
            </template>
          </div>
          <small v-else class="workspace-form-note">{{ t('workspaces.preview_empty') }}</small>
        </div>
      </div>

      <template #footer>
        <Button type="button" severity="secondary" outlined :label="t('action.cancel')" @click="dialogOpen = false" />
        <Button type="button" :label="t('action.save')" :loading="saving" :disabled="!form.name.trim() || saving" @click="saveWorkspace" />
      </template>
    </Dialog>
  </section>
</template>
