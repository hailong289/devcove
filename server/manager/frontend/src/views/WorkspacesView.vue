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

const { t, locale } = useI18n()
const { data, showToast, translateApiError } = useManager()

const workspaces = ref([])
const loading = ref(true)
const runningId = ref('')
const dialogOpen = ref(false)
const saving = ref(false)
const editingId = ref('')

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
    shared_services: ['nginx', 'mysql', 'postgres', 'redis'],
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

const selectedServicesForShared = computed(() => {
  const list = []
  if (form.value.include_nginx) list.push('nginx')
  for (const s of form.value.infra_services) list.push(s)
  for (const s of form.value.php_services) list.push(s)
  for (const s of form.value.supervisor_services) list.push(s)
  return list
})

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
  form.value = emptyForm()
  dialogOpen.value = true
}

function openEdit(ws) {
  editingId.value = ws.id
  form.value = {
    name: ws.name || '',
    description: ws.description || '',
    sites: [...(ws.sites || [])],
    php_services: [...(ws.php_services || [])],
    infra_services: [...(ws.infra_services || [])],
    supervisor_services: [...(ws.supervisor_services || [])],
    include_nginx: ws.include_nginx !== false,
    shared_services: [...(ws.shared_services || [])],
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

async function runWorkspace(ws, action) {
  const confirmed = await confirmDialog(
    t(action === 'start' ? 'workspaces.start_confirm' : 'workspaces.stop_confirm', { name: ws.name }),
    {
      acceptLabel: t(action === 'start' ? 'workspaces.start' : 'workspaces.stop'),
      rejectLabel: t('action.cancel'),
      acceptSeverity: action === 'stop' ? 'warn' : 'primary',
    },
  )
  if (!confirmed) return

  runningId.value = `${ws.id}:${action}`
  try {
    const res = await apiSend('POST', `/api/workspaces/${ws.id}/${action}`, {})
    workspaces.value = res.workspaces || []
    const sev = res.run?.failed > 0 ? 'failure' : 'success'
    showToast(sev, t(res.message_key, res.message_parameters || {}))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    runningId.value = ''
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
      <div>
        <h2>{{ t('workspaces.title') }}</h2>
        <p>{{ t('workspaces.subtitle') }}</p>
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
                :value="ws.active ? t('workspaces.state_active') : t('workspaces.state_idle')"
                :severity="ws.active ? 'success' : 'secondary'"
                rounded
              />
              <Tag
                :value="`${ws.running_count}/${ws.total_count}`"
                severity="info"
                rounded
              />
            </div>
          </header>

          <div v-if="ws.sites?.length" class="workspace-sites">
            <strong>{{ t('workspaces.sites_label') }}:</strong>
            <span v-for="siteKey in ws.sites" :key="siteKey" class="workspace-chip">
              {{ data.servers?.[siteKey]?.DOMAIN_NAME || data.servers?.[siteKey]?.APP_NAME || siteKey }}
            </span>
          </div>

          <ul class="workspace-components">
            <li v-for="comp in ws.components" :key="`${comp.kind}:${comp.service}`">
              <div class="workspace-comp-name">
                <code>{{ comp.service }}</code>
                <Tag
                  v-if="comp.shared"
                  :value="t('workspaces.shared_tag')"
                  severity="secondary"
                  rounded
                />
                <small v-if="comp.used_by?.length" class="workspace-used-by">
                  {{ t('workspaces.used_by', { list: comp.used_by.join(', ') }) }}
                </small>
              </div>
              <Tag :value="comp.state" :severity="stateSeverity(comp.state)" rounded />
            </li>
          </ul>

          <div v-if="ws.last_run" class="workspace-last-run">
            <div class="workspace-last-run-head">
              <strong>{{ t('workspaces.last_run', { action: t(`workspaces.${ws.last_run.action}`) }) }}</strong>
              <small>{{ formatTime(ws.last_run.ran_at) }}</small>
            </div>
            <ul class="workspace-step-list">
              <li v-for="(step, idx) in ws.last_run.steps" :key="idx">
                <code>{{ step.service }}</code>
                <Tag
                  :value="t(`workspaces.step_${step.reason || step.status}`)"
                  :severity="stepSeverity(step.status)"
                  rounded
                />
                <small v-if="step.used_by?.length">{{ step.used_by.join(', ') }}</small>
                <small v-else-if="step.detail" class="p-error">{{ step.detail }}</small>
              </li>
            </ul>
          </div>

          <footer class="workspace-card-actions">
            <Button
              type="button"
              size="small"
              icon="pi pi-play"
              :label="t('workspaces.start')"
              :loading="runningId === `${ws.id}:start`"
              :disabled="!!runningId"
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
              :disabled="!!runningId"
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
                @update:model-value="(v) => toggleArray('sites', site.key, v)"
              />
              <span>{{ site.label }}</span>
            </label>
          </div>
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

        <div v-if="selectedServicesForShared.length" class="workspace-group">
          <strong>{{ t('workspaces.shared_label') }}</strong>
          <small class="workspace-hint">{{ t('workspaces.shared_hint') }}</small>
          <div class="workspace-checks">
            <label v-for="svc in selectedServicesForShared" :key="svc" class="workspace-check">
              <Checkbox
                :model-value="form.shared_services.includes(svc)"
                binary
                @update:model-value="(v) => toggleArray('shared_services', svc, v)"
              />
              <code>{{ svc }}</code>
            </label>
          </div>
        </div>
      </div>

      <template #footer>
        <Button type="button" severity="secondary" outlined :label="t('action.cancel')" @click="dialogOpen = false" />
        <Button type="button" :label="t('action.save')" :loading="saving" :disabled="!form.name.trim() || saving" @click="saveWorkspace" />
      </template>
    </Dialog>
  </section>
</template>
