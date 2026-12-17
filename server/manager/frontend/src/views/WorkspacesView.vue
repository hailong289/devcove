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
const KIND_LABELS = { infra: 'workspaces.infra_label', php: 'workspaces.php_label', supervisor: 'workspaces.workers_label', nginx: 'workspaces.web_label' }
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

const siteOptions = computed(() =>
  Object.entries(data.servers || {}).map(([key, srv]) => ({
    key,
    label: srv?.DOMAIN_NAME || srv?.APP_NAME || key,
    app: srv?.APP_NAME || key,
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
const sitePhp = computed(() => {
  const byContainer = Object.fromEntries(Object.entries(data.php_controllers?.targets || {}).map(([service, target]) => [target?.container, service]))
  return form.value.sites
    .map((key) => ({ site: siteName(key), php: byContainer[data.servers?.[key]?.CONTAINER_PHP_VERSION] }))
    .filter((item) => item.php && !form.value.php_services.includes(item.php))
})

function siteName(key) {
  const srv = data.servers?.[key]
  return srv?.DOMAIN_NAME || srv?.APP_NAME || key
}

function siteHref(key) {
  const srv = data.servers?.[key]
  return srv?.DOMAIN_NAME ? siteUrl(srv.DOMAIN_NAME, srv.SSL_ENABLED === true || srv.ssl_enabled === true, srv) : ''
}

function componentGroups(ws) {
  return Object.keys(KIND_LABELS)
    .map((kind) => ({ kind, items: (ws.components || []).filter((c) => c.kind === kind) }))
    .filter((group) => group.items.length)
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
      : suggestion.env_found ? '' : t('workspaces.suggest_no_env', { site: siteName(key) })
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
  const confirmed = await confirmDialog(
    planMessage(ws, action),
    {
      acceptLabel: t(action === 'start' ? 'workspaces.start' : 'workspaces.stop'),
      rejectLabel: t('action.cancel'),
      acceptSeverity: action === 'stop' ? 'warn' : 'primary',
    },
  )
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
    const confirmed = await confirmDialog(t('workspaces.service_stop_shared', { service: comp.service, list: comp.used_by.join(', ') }), {
      acceptLabel: t('workspaces.service_stop'),
      rejectLabel: t('action.cancel'),
      acceptSeverity: 'warn',
    })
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
        </div>
        <div class="panel-heading-actions">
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
      <Message severity="info" :closable="false">
        {{ t('workspaces.safety_notice') }}
      </Message>

      <p v-if="loading && workspaces.length === 0" class="status-line">{{ t('workspaces.loading') }}</p>
      <p v-else-if="workspaces.length === 0" class="status-line">{{ t('workspaces.empty') }}</p>

      <div v-else class="workspace-grid">
        <article v-for="ws in workspaces" :key="ws.id" class="workspace-card">
          <header class="workspace-card-head">
            <div>
              <h3>{{ ws.name }}</h3>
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

          <div v-if="ws.sites?.length" class="workspace-sites">
            <strong>{{ t('workspaces.sites_label') }}:</strong>
            <a
              v-for="siteKey in ws.sites"
              :key="siteKey"
              class="workspace-chip"
              :href="siteHref(siteKey) || undefined"
              target="_blank"
              rel="noreferrer"
            >
              {{ siteName(siteKey) }}
              <i v-if="siteHref(siteKey)" class="pi pi-external-link" aria-hidden="true" />
            </a>
          </div>

          <div v-for="group in componentGroups(ws)" :key="group.kind" class="workspace-group-block">
            <small class="workspace-group-title">{{ t(KIND_LABELS[group.kind]) }}</small>
            <ul class="workspace-components">
              <li v-for="comp in group.items" :key="comp.service">
                <div class="workspace-comp-name">
                  <code>{{ comp.service }}</code>
                  <small v-if="comp.via_sites?.length" class="workspace-used-by">
                    {{ t('workspaces.via_sites', { list: comp.via_sites.map(siteName).join(', ') }) }}
                  </small>
                  <small v-if="comp.used_by?.length" class="workspace-used-by">
                    {{ t('workspaces.used_by', { list: comp.used_by.join(', ') }) }}
                  </small>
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
                </div>
              </li>
            </ul>
          </div>

          <div v-if="ws.last_run?.status === 'running'" class="workspace-progress" role="status">
            <div class="workspace-last-run-head">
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
            <Button
              type="button"
              size="small"
              severity="secondary"
              outlined
              icon="pi pi-pencil"
              :aria-label="t('action.edit')"
              @click="openEdit(ws)"
            />
            <Button
              type="button"
              size="small"
              severity="danger"
              text
              icon="pi pi-trash"
              :aria-label="t('action.delete')"
              @click="deleteWorkspace(ws)"
            />
          </footer>
        </article>
      </div>
    </div>

    <Dialog
      v-model:visible="dialogOpen"
      modal
      dismissable-mask
      :header="editingId ? t('workspaces.edit_title') : t('workspaces.create_title')"
      :style="{ width: 'min(700px, 95vw)' }"
    >
      <div class="workspace-form">
        <label class="workspace-field">
          <span>{{ t('workspaces.field_name') }}</span>
          <InputText v-model="form.name" :placeholder="t('workspaces.name_placeholder')" fluid />
        </label>
        <label class="workspace-field">
          <span>{{ t('workspaces.field_description') }}</span>
          <InputText v-model="form.description" :placeholder="t('workspaces.desc_placeholder')" fluid />
        </label>

        <div class="workspace-group">
          <strong>{{ t('workspaces.sites_label') }}</strong>
          <div class="workspace-checks">
            <label v-for="site in siteOptions" :key="site.key" class="workspace-check">
              <Checkbox
                :model-value="form.sites.includes(site.key)"
                binary
                @update:model-value="(v) => toggleSite(site.key, v)"
              />
              <span>{{ site.label }}</span>
            </label>
          </div>
          <small class="workspace-form-note">{{ t('workspaces.sites_hint') }}</small>
          <Message v-if="suggestNote" severity="success" size="small" :closable="true" @close="suggestNote = ''">
            {{ suggestNote }}
          </Message>
        </div>

        <div class="workspace-group">
          <strong>{{ t('workspaces.php_label') }}</strong>
          <div class="workspace-checks">
            <label v-for="php in phpOptions" :key="php.service" class="workspace-check">
              <Checkbox
                :model-value="form.php_services.includes(php.service)"
                binary
                @update:model-value="(v) => toggleArray('php_services', php.service, v)"
              />
              <span>{{ php.label }}</span>
            </label>
          </div>
          <small v-for="item in sitePhp" :key="item.site + item.php" class="workspace-form-note">
            <i class="pi pi-link" aria-hidden="true" />
            {{ t('workspaces.php_from_site', { php: item.php, site: item.site }) }}
          </small>
        </div>

        <div class="workspace-group">
          <strong>{{ t('workspaces.infra_label') }}</strong>
          <div class="workspace-checks">
            <label v-for="svc in INFRA_LIST" :key="svc" class="workspace-check">
              <Checkbox
                :model-value="form.infra_services.includes(svc)"
                binary
                @update:model-value="(v) => toggleArray('infra_services', svc, v)"
              />
              <span>{{ svc }}</span>
            </label>
          </div>
        </div>

        <div v-if="supervisorOptions.length" class="workspace-group">
          <strong>{{ t('workspaces.workers_label') }}</strong>
          <div class="workspace-checks">
            <label v-for="sup in supervisorOptions" :key="sup.service" class="workspace-check">
              <Checkbox
                :model-value="form.supervisor_services.includes(sup.service)"
                binary
                @update:model-value="(v) => toggleArray('supervisor_services', sup.service, v)"
              />
              <span>{{ sup.label }}</span>
            </label>
          </div>
        </div>

        <div class="workspace-group">
          <label class="workspace-check">
            <Checkbox v-model="form.include_nginx" binary />
            <strong>{{ t('workspaces.include_nginx') }}</strong>
          </label>
        </div>
      </div>

      <template #footer>
        <Button type="button" severity="secondary" outlined :label="t('action.cancel')" @click="dialogOpen = false" />
        <Button type="button" :label="t('action.save')" :loading="saving" :disabled="!form.name.trim() || saving" @click="saveWorkspace" />
      </template>
    </Dialog>
  </section>
</template>
