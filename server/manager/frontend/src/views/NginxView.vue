<script setup>
import { computed, defineAsyncComponent, onMounted, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Column from 'primevue/column'
import InputNumber from 'primevue/inputnumber'
import DataTable from 'primevue/datatable'
import Message from 'primevue/message'
import Tab from 'primevue/tab'
import TabList from 'primevue/tablist'
import TabPanel from 'primevue/tabpanel'
import TabPanels from 'primevue/tabpanels'
import Tabs from 'primevue/tabs'
import Tag from 'primevue/tag'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { confirmPublishedPorts } from '../lib/healthPorts'
import { filterLog, highlightLog } from '../lib/logHighlight'
import { useTabActive } from '../lib/routeTabs'
import PinButton from '../components/PinButton.vue'
import WebServerSwitch from '../components/WebServerSwitch.vue'
import DomainLogsPanel from '../components/DomainLogsPanel.vue'

const MonacoEditor = defineAsyncComponent(() => import('../components/MonacoEditor.vue'))

const { t } = useI18n()
const {
  showToast,
  translateApiError,
  data,
  dockerStatusBusy,
  isServerEnabled,
  phpServiceState,
  stateLabel: serviceStateLabel,
} = useManager()
const tab = ref('control')
const loading = ref(true)
const pending = ref('')
const nginx = ref({
  container: 'nginx_container',
  state: 'not_created',
  reload_status: null,
  logs: {},
})

const templates = ref([])
const templatesLoading = ref(false)
const selectedName = ref('')
const draft = ref('')
const original = ref('')
const templateMeta = ref(null)
const templateLoading = ref(false)

const portDraft = ref({ http: 80, https: 443 })
const portsDirty = computed(
  () =>
    portDraft.value.http !== (nginx.value.http_port ?? 80) ||
    portDraft.value.https !== (nginx.value.https_port ?? 443),
)

const domainLogsPanel = ref(null)
let statusPollTimer = null

const STATUS_POLL_IDLE_MS = 5000
const STATUS_POLL_BUSY_MS = 2000

const stateLabel = computed(() => t(`nginx.state_${nginx.value.state || 'not_created'}`))
const dirty = computed(() => draft.value !== original.value)
const actionLogExcerpt = computed(() => {
  const content = nginx.value.logs?.action?.content || ''
  if (!content) return ''
  const lines = content.split(/\r?\n/).map((l) => l.trim()).filter(Boolean)
  const emerg = [...lines].reverse().find((l) => /\[emerg\]|\[alert\]|\[crit\]|error:/i.test(l))
  return emerg || lines[lines.length - 1] || ''
})
const showStartFailureHint = computed(
  () =>
    !pending.value &&
    (nginx.value.state === 'stopped' || nginx.value.state === 'error') &&
    !!actionLogExcerpt.value &&
    /\[emerg\]|host not found|failed/i.test(actionLogExcerpt.value),
)

const LOG_NAMES = ['action', 'operation', 'error', 'access']
const logName = ref('error')
const logQuery = ref('')
const logHtml = computed(() => {
  const log = nginx.value.logs?.[logName.value]
  if (!log?.available || !log.content) return highlightLog(t('nginx.log_empty'))
  if (!logQuery.value.trim()) return highlightLog(log.content)
  const filtered = filterLog(log.content, { query: logQuery.value })
  return highlightLog(filtered.shown ? filtered.text : t('source_logs.filter_empty'))
})
const logErrorCounts = computed(() =>
  Object.fromEntries(
    LOG_NAMES.map((name) => {
      const log = nginx.value.logs?.[name]
      return [name, log?.available && log.content ? filterLog(log.content, { level: 'error' }).shown : 0]
    }),
  ),
)

// Enabled sites served by Nginx, grouped by the container Nginx proxies them to.
const upstreams = computed(() => {
  const groups = new Map()
  for (const server of Object.values(data.servers || {})) {
    const container = server?.CONTAINER_PHP_VERSION
    if (!container || server.WEB_SERVER === 'apache' || !isServerEnabled(server)) continue
    if (!groups.has(container)) {
      const id = Object.keys(data.php_versions || {}).find((key) => data.php_versions[key]?.container === container)
      groups.set(container, { container, state: id ? phpServiceState(id) : '', domains: [] })
    }
    groups.get(container).domains.push(server.DOMAIN_NAME || server.APP_NAME)
  }
  return [...groups.values()]
})

// A failed start is explained by the start/stop log, so show that one.
watch(showStartFailureHint, (failed) => {
  if (failed) logName.value = 'action'
})

function enabled(action) {
  if (pending.value || nginx.value.state === 'busy') return false
  if (action === 'create') return nginx.value.state === 'not_created' || nginx.value.state === 'error'
  if (action === 'start') return nginx.value.state === 'stopped'
  if (action === 'ports') return portsDirty.value && !!portDraft.value.http && !!portDraft.value.https
  return nginx.value.state === 'running'
}

function formatSize(bytes) {
  if (!bytes && bytes !== 0) return '—'
  if (bytes < 1024) return `${bytes} B`
  return `${(bytes / 1024).toFixed(1)} KB`
}

function formatTime(iso) {
  if (!iso) return '—'
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleString()
}

function applyManagement(next) {
  if (!next || typeof next !== 'object') return
  if (next.http_port && !portsDirty.value) {
    portDraft.value = { http: next.http_port, https: next.https_port }
  }
  nginx.value = {
    ...nginx.value,
    ...next,
    logs: next.logs
      ? {
          ...(nginx.value.logs || {}),
          ...next.logs,
        }
      : nginx.value.logs || {},
    reload_status: next.reload_status !== undefined ? next.reload_status : nginx.value.reload_status,
  }
}

const tabActive = useTabActive()

function stopStatusPoll() {
  if (statusPollTimer) {
    clearInterval(statusPollTimer)
    statusPollTimer = null
  }
}

function startStatusPoll() {
  stopStatusPoll()
  // Control tab is fed by /api/status/stream (full nginx_management). Poll only
  // for templates, which are not in that stream (DomainLogsPanel polls its own tab).
  if (tab.value !== 'templates') return
  const ms = dockerStatusBusy.value || nginx.value.state === 'busy' ? STATUS_POLL_BUSY_MS : STATUS_POLL_IDLE_MS
  statusPollTimer = setInterval(() => {
    if (document.visibilityState !== 'visible' || !tabActive.value) return
    if (tab.value === 'templates' && !pending.value) {
      loadTemplates({ silent: true })
    }
  }, ms)
}

async function load({ silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const result = await apiGet('/api/nginx/management')
    applyManagement(result.nginx_management)
    if (result.nginx_management) {
      data.nginx_management = {
        ...(data.nginx_management || {}),
        ...result.nginx_management,
      }
    }
  } catch (error) {
    if (!silent) showToast('failure', translateApiError(error))
  } finally {
    if (!silent) loading.value = false
  }
}

/** Wait for SSE/bootstrap-driven nginx state instead of re-fetching /management. */
function waitForManagement(predicate, timeoutMs = 45000) {
  return new Promise((resolve) => {
    const started = Date.now()
    let done = false
    const finish = (ok) => {
      if (done) return
      done = true
      stopWatch()
      clearInterval(tick)
      resolve(ok)
    }
    const check = () => {
      if (predicate()) finish(true)
      else if (Date.now() - started > timeoutMs) finish(false)
    }
    const stopWatch = watch(
      () => [
        nginx.value.state,
        nginx.value.reload_status?.updated_at,
        nginx.value.logs?.action?.updated_at,
      ],
      check,
      { flush: 'post' },
    )
    const tick = setInterval(check, 300)
    check()
  })
}

async function loadTemplates({ silent = false } = {}) {
  if (!silent) templatesLoading.value = true
  try {
    const result = await apiGet('/api/nginx/templates')
    templates.value = result.templates || []
    if (selectedName.value && !templates.value.some((item) => item.name === selectedName.value)) {
      selectedName.value = ''
      draft.value = ''
      original.value = ''
      templateMeta.value = null
    }
  } catch (error) {
    if (!silent) showToast('failure', translateApiError(error))
  } finally {
    if (!silent) templatesLoading.value = false
  }
}

async function clearGlobalLog(name) {
  if (!(await confirmDialog(t('nginx.global_log_clear_confirm', { name: t(`nginx.log_${name}`) }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return
  pending.value = `clear-${name}`
  try {
    const result = await apiSend('POST', '/api/nginx/logs/clear', { log: name })
    if (result.nginx_management) nginx.value = result.nginx_management
    showToast('success', t(result.message_key || 'nginx.global_log_cleared'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

async function openTemplate(name) {
  if (dirty.value && !(await confirmDialog(t('nginx.template_discard_confirm'), { acceptLabel: t('action.ok'), rejectLabel: t('action.cancel'), acceptSeverity: 'primary' }))) return
  selectedName.value = name
  templateLoading.value = true
  try {
    const result = await apiGet(`/api/nginx/templates/${encodeURIComponent(name)}`)
    const tpl = result.template
    draft.value = tpl.content || ''
    original.value = draft.value
    templateMeta.value = tpl
  } catch (error) {
    showToast('failure', translateApiError(error))
    selectedName.value = ''
  } finally {
    templateLoading.value = false
  }
}

async function saveTemplate() {
  if (!selectedName.value || !dirty.value) return
  pending.value = 'template-save'
  try {
    const result = await apiSend(
      'PUT',
      `/api/nginx/templates/${encodeURIComponent(selectedName.value)}`,
      { content: draft.value, soft_reload: true },
    )
    original.value = draft.value
    templateMeta.value = { ...(templateMeta.value || {}), ...result.template }
    showToast('success', t(result.message_key || 'nginx.template_saved_reloading'))
    await loadTemplates({ silent: true })
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

async function savePorts() {
  if (!enabled('ports')) return
  const recreate = nginx.value.state !== 'not_created'
  if (recreate && !(await confirmDialog(t('nginx.ports_confirm'), { acceptLabel: t('nginx.ports_save'), rejectLabel: t('action.cancel') }))) return
  await run('ports', '/api/nginx/ports', 'PUT', {
    http_port: portDraft.value.http,
    https_port: portDraft.value.https,
  })
}

async function run(action, path, method = 'POST', body = {}) {
  pending.value = action
  const previousReloadAt = nginx.value.reload_status?.updated_at || ''
  const previousActionAt = nginx.value.logs?.action?.updated_at || ''
  try {
    const result = await apiSend(method, path, body)
    if (action === 'ports') portDraft.value = { http: body.http_port, https: body.https_port }
    if (result.nginx_management) {
      applyManagement(result.nginx_management)
      data.nginx_management = {
        ...(data.nginx_management || {}),
        ...result.nginx_management,
      }
    }
    if (action === 'reload') {
      showToast('success', t('reload.waiting'))
      const okWait = await waitForManagement(() => {
        const rs = nginx.value.reload_status
        return !!(rs && rs.updated_at && rs.updated_at !== previousReloadAt)
      }, 30000)
      if (!okWait) {
        showToast('failure', t('reload.timeout'))
        return
      }
      const rs = nginx.value.reload_status
      const ok = rs?.status === 'success'
      showToast(ok ? 'success' : 'failure', statusText(rs))
      if (ok) loadTemplates({ silent: true }).catch(() => {})
      return
    }
    if (action === 'ports' && !result.request_id) {
      showToast('success', t(result.message_key || 'nginx.ports_saved'))
      return
    }
    if (['start', 'stop', 'restart', 'create', 'ports'].includes(action)) {
      showToast('success', t('nginx.action_requested'))
      const minSettleAt = Date.now() + 900
      const waitMs = action === 'create' ? 600000 : action === 'ports' ? 180000 : 45000
      // start/stop/restart finish inside the request (ContainerControl::apply) and write no action log: settle at once.
      const direct = ['start', 'stop', 'restart'].includes(action)
      const settled = await waitForManagement(() => {
        if (nginx.value.state === 'busy') return false
        if (direct) return true
        if (Date.now() < minSettleAt) return false
        const actionAt = nginx.value.logs?.action?.updated_at || ''
        const logUpdated = !previousActionAt || actionAt !== previousActionAt
        // Prefer updated action log; otherwise accept settled non-busy after a short grace.
        return logUpdated || Date.now() - minSettleAt > 2000
      }, waitMs)
      if (!settled && nginx.value.state === 'busy') {
        showToast('failure', t('nginx.action_timeout'))
        return
      }
      const state = nginx.value.state
      if (action === 'create' && state !== 'stopped' && state !== 'running') {
        const excerpt = actionLogExcerpt.value
        showToast(
          'failure',
          excerpt ? t('nginx.start_failed_detail', { detail: excerpt }) : t('nginx.create_failed'),
        )
      } else if (action === 'ports' && state !== 'running') {
        const excerpt = actionLogExcerpt.value
        showToast(
          'failure',
          excerpt ? t('nginx.ports_failed_detail', { detail: excerpt }) : t('nginx.ports_failed'),
        )
      } else if (action === 'start' && state !== 'running') {
        const excerpt = actionLogExcerpt.value
        showToast(
          'failure',
          excerpt ? t('nginx.start_failed_detail', { detail: excerpt }) : t('nginx.start_failed'),
        )
      } else if (action === 'restart' && state !== 'running') {
        const excerpt = actionLogExcerpt.value
        showToast(
          'failure',
          excerpt
            ? t('nginx.restart_failed_detail', { detail: excerpt })
            : t('nginx.restart_failed'),
        )
      } else if (action === 'stop' && state === 'running') {
        showToast('failure', t('nginx.stop_failed'))
      } else {
        showToast('success', t(`nginx.${action}_ok`))
      }
      return
    }
    showToast('success', t(result.message_key || 'nginx.requested'))
  } catch (error) {
    showToast('failure', translateApiError(error))
    pending.value = ''
  } finally {
    pending.value = ''
  }
}

function statusText(status) {
  if (!status) return t('nginx.no_result')
  return status.message_key ? t(status.message_key) : status.message || t('nginx.no_result')
}

function resultSeverity(status) {
  if (!status) return 'secondary'
  if (status.status === 'success') return 'success'
  if (status.status === 'error' || status.status === 'failure') return 'error'
  if (status.status === 'pending' || status.status === 'busy') return 'info'
  return 'warn'
}

function refreshCurrentTab() {
  if (tab.value === 'templates') return loadTemplates()
  if (tab.value === 'domain-logs') return domainLogsPanel.value?.refresh()
  return load()
}

watch(tab, (next) => {
  if (next === 'templates') loadTemplates()
  startStatusPoll()
})

watch(
  () => data.nginx_management,
  (next) => applyManagement(next),
  { deep: true },
)

watch(
  () => [dockerStatusBusy.value, nginx.value.state],
  () => startStatusPoll(),
)

onMounted(() => {
  // Prefer bootstrap/SSE snapshot; only hit /management when nothing is loaded yet.
  if (data.nginx_management?.state) {
    applyManagement(data.nginx_management)
    loading.value = false
  } else {
    load()
  }
  startStatusPoll()
})

onUnmounted(() => {
  stopStatusPoll()
})
</script>

<template>
  <section class="panel nginx-page" data-tour="nginx-panel">
    <div class="panel-heading nginx-heading">
      <div>
        <WebServerSwitch />
        <h2>{{ t('nginx.title') }}</h2>
        <p>{{ t('nginx.subtitle') }}</p>
      </div>
      <div class="panel-heading-actions nginx-heading-actions">
        <Button
          type="button"
          :label="t('nginx.refresh')"
          :disabled="loading || templatesLoading || domainLogsPanel?.loading || !!pending"
          @click="refreshCurrentTab"
        />
      </div>
    </div>

    <div class="panel-body nginx-tabs-wrap" data-tour="nginx-tabs">
      <Tabs v-model:value="tab">
        <TabList>
          <Tab value="control" data-tour="nginx-control-tab">{{ t('nginx.tab_control') }}</Tab>
          <Tab value="templates" data-tour="nginx-templates-tab">{{ t('nginx.tab_templates') }}</Tab>
          <Tab value="domain-logs" data-tour="nginx-domain-logs-tab">{{ t('nginx.tab_domain_logs') }}</Tab>
        </TabList>
        <TabPanels>
          <TabPanel value="control">
            <div v-if="loading" class="nginx-tab-pad">{{ t('loading') }}</div>
            <template v-else>
              <div class="ws-console">
                <aside class="ws-console-side">
                  <dl class="ws-console-facts">
                    <dt>{{ t('ws.state') }}</dt>
                    <dd><span class="state-word" :class="`is-${nginx.state}`"><span class="state-dot" aria-hidden="true" />{{ stateLabel }}</span></dd>
                    <dt>{{ t('ws.container') }}</dt>
                    <dd><code>{{ nginx.container }}</code></dd>
                    <template v-if="nginx.ip">
                      <dt>IP</dt>
                      <dd><code>{{ nginx.ip }}</code></dd>
                    </template>
                    <dt><label for="nginx-http-port">{{ t('nginx.http_port') }}</label></dt>
                    <dd>
                      <InputNumber
                        v-model="portDraft.http"
                        input-id="nginx-http-port"
                        :min="1"
                        :max="65535"
                        :use-grouping="false"
                        :disabled="!!pending || nginx.state === 'busy'"
                        size="small"
                      />
                    </dd>
                    <dt><label for="nginx-https-port">{{ t('nginx.https_port') }}</label></dt>
                    <dd>
                      <InputNumber
                        v-model="portDraft.https"
                        input-id="nginx-https-port"
                        :min="1"
                        :max="65535"
                        :use-grouping="false"
                        :disabled="!!pending || nginx.state === 'busy'"
                        size="small"
                      />
                    </dd>
                  </dl>
                  <div v-if="upstreams.length" class="ws-console-upstreams">
                    <span class="ws-console-label">{{ t('nginx.upstreams') }}</span>
                    <ul>
                      <li v-for="up in upstreams" :key="up.container">
                        <span class="state-word" :class="`is-${up.state}`">
                          <span v-if="up.state" class="state-dot" aria-hidden="true" />
                          <code>{{ up.container }}</code>
                          <span v-if="up.state && up.state !== 'running'">{{ serviceStateLabel(up.state) }}</span>
                        </span>
                        <span class="ws-console-domains" :title="up.domains.join(', ')">{{ up.domains.join(', ') }}</span>
                      </li>
                    </ul>
                  </div>
                  <Button
                    v-if="portsDirty"
                    type="button"
                    size="small"
                    :label="pending === 'ports' ? t('action.working') : t('nginx.ports_save')"
                    :loading="pending === 'ports'"
                    :disabled="!enabled('ports')"
                    @click="savePorts"
                  />

                  <div class="ws-console-reload">
                    <span class="ws-console-label">{{ t('nginx.reload_result') }}</span>
                    <span v-if="pending === 'reload'" class="state-word is-busy"><span class="state-dot" aria-hidden="true" />{{ t('reload.waiting') }}</span>
                    <span v-else class="state-word" :class="`is-${resultSeverity(nginx.reload_status)}`"><span class="state-dot" aria-hidden="true" />{{ statusText(nginx.reload_status) }}</span>
                  </div>

                  <div class="ws-console-actions" data-tour="nginx-actions">
                    <Button
                      v-if="nginx.state === 'running' || pending === 'reload'"
                      type="button"
                      data-tour="nginx-apply-reload"
                      :label="pending === 'reload' ? t('reload.waiting') : t('nginx.apply_reload')"
                      :loading="pending === 'reload'"
                      :disabled="!enabled('reload')"
                      :title="t('nginx.apply_reload_hint')"
                      @click="run('reload', '/api/nginx/reload')"
                    />
                    <Button
                      v-if="nginx.state === 'not_created' || nginx.state === 'error'"
                      type="button"
                      :label="pending === 'create' ? t('action.working') : t('nginx.create')"
                      :loading="pending === 'create'"
                      :disabled="!enabled('create')"
                      :title="t('nginx.create_hint')"
                      @click="run('create', '/api/nginx/actions/create')"
                    />
                    <Button
                      v-if="nginx.state === 'stopped'"
                      type="button"
                      :label="pending === 'start' ? t('action.working') : t('nginx.start')"
                      :loading="pending === 'start'"
                      :disabled="!enabled('start')"
                      @click="run('start', '/api/nginx/actions/start')"
                    />
                    <Button
                      type="button"
                      severity="secondary"
                      outlined
                      :label="pending === 'restart' ? t('action.working') : t('nginx.restart')"
                      :loading="pending === 'restart'"
                      :disabled="!enabled('restart')"
                      @click="run('restart', '/api/nginx/actions/restart')"
                    />
                    <Button
                      type="button"
                      severity="secondary"
                      outlined
                      :label="pending === 'stop' ? t('action.working') : t('nginx.stop')"
                      :loading="pending === 'stop'"
                      :disabled="!enabled('stop')"
                      @click="run('stop', '/api/nginx/actions/stop')"
                    />
                    <PinButton kind="nginx" id="nginx" />
                  </div>
                </aside>

                <div class="ws-console-main" data-tour="nginx-logs">
                  <Message
                    v-if="showStartFailureHint"
                    severity="error"
                    :closable="false"
                    class="nginx-start-failure"
                  >
                    <strong>{{ t('nginx.start_failed') }}</strong>
                    <div class="nginx-start-failure-detail">{{ actionLogExcerpt }}</div>
                    <div class="nginx-start-failure-hint">{{ t('nginx.start_failed_hint') }}</div>
                  </Message>

                  <div class="ws-console-log">
                    <div class="ws-console-log-bar">
                      <div class="ws-console-log-tabs" role="tablist">
                        <button
                          v-for="name in LOG_NAMES"
                          :key="name"
                          type="button"
                          class="ws-console-log-tab"
                          role="tab"
                          :aria-selected="logName === name"
                          :class="{ 'is-alert': name === 'action' && showStartFailureHint }"
                          @click="logName = name"
                        >
                          {{ t(`nginx.log_${name}`) }}
                          <span
                            v-if="logErrorCounts[name]"
                            class="ws-console-log-count"
                            :title="t('nginx.log_error_count', { n: logErrorCounts[name] })"
                            :aria-label="t('nginx.log_error_count', { n: logErrorCounts[name] })"
                          >{{ logErrorCounts[name] }}</span>
                        </button>
                      </div>
                      <div class="ws-console-log-tools">
                        <input
                          v-model="logQuery"
                          type="search"
                          class="p-inputtext p-inputtext-sm"
                          :placeholder="t('source_logs.search')"
                          :aria-label="t('source_logs.search')"
                        />
                        <Button
                          type="button"
                          size="small"
                          severity="danger"
                          outlined
                          :label="pending === `clear-${logName}` ? t('action.working') : t('nginx.global_log_clear')"
                          :loading="pending === `clear-${logName}`"
                          :disabled="!!pending || loading"
                          @click="clearGlobalLog(logName)"
                        />
                      </div>
                    </div>
                    <pre class="ws-console-log-pre" v-html="logHtml" />
                  </div>
                </div>
              </div>
            </template>
          </TabPanel>

          <TabPanel value="templates">
            <div class="nginx-templates" data-tour="nginx-templates">
              <div class="nginx-tab-pad nginx-templates-hints">
                <Message severity="info" :closable="false">{{ t('nginx.templates_hint') }}</Message>
                <Message severity="warn" :closable="false">{{ t('nginx.templates_warn') }}</Message>
              </div>
              <div v-if="templatesLoading && templates.length === 0" class="nginx-tab-pad">
                {{ t('loading') }}
              </div>
              <div v-else-if="templates.length === 0" class="nginx-tab-pad empty">
                {{ t('nginx.templates_empty') }}
              </div>
              <div v-else class="nginx-templates-layout">
                <DataTable
                  :value="templates"
                  data-key="name"
                  selection-mode="single"
                  :row-class="(row) => (row.name === selectedName ? 'is-selected' : '')"
                  class="nginx-templates-list"
                  @row-click="(e) => openTemplate(e.data.name)"
                >
                  <Column :header="t('nginx.template_name')">
                    <template #body="{ data: item }"><code>{{ item.name }}</code></template>
                  </Column>
                  <Column :header="t('nginx.template_size')">
                    <template #body="{ data: item }">{{ formatSize(item.size) }}</template>
                  </Column>
                  <Column :header="t('nginx.template_updated')">
                    <template #body="{ data: item }">{{ formatTime(item.updated_at) }}</template>
                  </Column>
                </DataTable>
                <div class="nginx-template-editor">
                  <div v-if="!selectedName" class="nginx-pane-empty">{{ t('nginx.template_pick') }}</div>
                  <template v-else>
                    <div class="nginx-template-editor-head">
                      <div class="nginx-template-title">
                        <strong><code>{{ selectedName }}</code></strong>
                        <Tag
                          v-if="dirty"
                          class="home-inline-tag"
                          :value="t('nginx.template_dirty')"
                          severity="warn"
                          rounded
                        />
                        <span v-if="templateMeta" class="nginx-template-meta">
                          {{ formatSize(templateMeta.size) }} · {{ formatTime(templateMeta.updated_at) }}
                        </span>
                      </div>
                      <Button
                        type="button"
                        :label="
                          pending === 'template-save'
                            ? t('action.working')
                            : t('nginx.template_save')
                        "
                        :loading="pending === 'template-save'"
                        :disabled="!dirty || !!pending || templateLoading"
                        @click="saveTemplate"
                      />
                    </div>
                    <MonacoEditor
                      v-model="draft"
                      language="plaintext"
                      min-height="420px"
                      :read-only="templateLoading || pending === 'template-save'"
                    />
                  </template>
                </div>
              </div>
            </div>
          </TabPanel>

          <TabPanel value="domain-logs">
            <DomainLogsPanel
              ref="domainLogsPanel"
              data-tour="nginx-domain-logs"
              api="/api/nginx"
              :hint="t('nginx.domain_logs_hint')"
              :active="tab === 'domain-logs'"
            />
          </TabPanel>
        </TabPanels>
      </Tabs>
    </div>
  </section>
</template>
