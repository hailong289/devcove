<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Checkbox from 'primevue/checkbox'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Select from 'primevue/select'
import SelectButton from 'primevue/selectbutton'
import Tag from 'primevue/tag'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'

const { t, te } = useI18n()
const router = useRouter()
const { data, loadBootstrap, showToast, translateApiError } = useManager()

const step = ref(1)
const presets = ref([])
const planning = ref(false)
const applying = ref(false)
const cleaning = ref(false)
const plan = ref(null)
const result = ref(null)
const cleanupSummary = ref(null)

const form = ref({
  preset: 'laravel',
  app_name: '',
  domain_name: '',
  folder: '',
  php_service: '',
  web_server: 'nginx',
  ssl_enabled: true,
  database: 'mysql',
  db_name: '',
  use_redis: false,
  create_env: true,
  enable_worker: false,
  download_source: true,
})

const domainTouched = ref(false)
const folderTouched = ref(false)
const dbTouched = ref(false)

const phpOptions = computed(() =>
  Object.entries(data.php_controllers?.targets || {}).map(([service, target]) => ({
    value: service,
    label: target?.label || service,
  })),
)

const dbOptions = computed(() => [
  { value: 'mysql', label: 'MySQL' },
  { value: 'postgres', label: 'PostgreSQL' },
  { value: 'none', label: t('wizard.db_none') },
])

const webOptions = [
  { value: 'nginx', label: 'Nginx' },
  { value: 'apache', label: 'Apache' },
]

const currentPreset = computed(
  () => presets.value.find((p) => p.id === form.value.preset) || { supports_worker: true, default_db: 'mysql' },
)

watch(
  () => form.value.app_name,
  (val) => {
    const slug = String(val || '')
      .trim()
      .toLowerCase()
      .replace(/[^a-z0-9._-]+/g, '-')
      .replace(/^-+|-+$/g, '')
    if (!domainTouched.value) form.value.domain_name = slug ? `${slug}.test` : ''
    if (!folderTouched.value) form.value.folder = slug
    if (!dbTouched.value) form.value.db_name = slug.replace(/[^a-z0-9_]+/g, '_')
  },
)

watch(
  () => form.value.preset,
  (id) => {
    const p = presets.value.find((item) => item.id === id)
    if (!p) return
    form.value.database = p.default_db || 'mysql'
    if (!p.supports_worker) form.value.enable_worker = false
  },
)

function stepSeverity(status) {
  if (status === 'ok') return 'success'
  if (status === 'skipped') return 'secondary'
  if (status === 'pending_terminal') return 'info'
  return 'danger'
}

const hasCreatedResources = computed(() => {
  const r = result.value?.created_resources
  if (!r) return false
  return Boolean(r.site_key || r.created_dir || r.created_env_file || r.supervisor_config)
})

async function buildPlan() {
  planning.value = true
  plan.value = null
  try {
    const res = await apiSend('POST', '/api/project-wizard/plan', form.value)
    plan.value = res.plan
    step.value = 2
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    planning.value = false
  }
}

async function applyPlan() {
  if (!plan.value?.valid || applying.value) return
  applying.value = true
  result.value = null
  cleanupSummary.value = null
  try {
    const res = await apiSend('POST', '/api/project-wizard/apply', form.value)
    result.value = res.result
    step.value = 3
    await loadBootstrap({ silent: true })
    showToast(res.result?.status === 'success' ? 'success' : 'failure', t(res.message_key))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    applying.value = false
  }
}

async function cleanupResources() {
  if (!hasCreatedResources.value) return
  const confirmed = await confirmDialog(t('wizard.cleanup_confirm'), {
    acceptLabel: t('wizard.cleanup'),
    rejectLabel: t('action.cancel'),
    acceptSeverity: 'danger',
  })
  if (!confirmed) return

  cleaning.value = true
  try {
    const res = await apiSend('POST', '/api/project-wizard/cleanup', {
      created_resources: result.value.created_resources,
    })
    cleanupSummary.value = res.cleanup
    await loadBootstrap({ silent: true })
    showToast('success', t(res.message_key || 'wizard.cleaned_up'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    cleaning.value = false
  }
}

async function copyScaffoldCommand() {
  const cmd = result.value?.scaffold_command
  if (!cmd) return
  try {
    await navigator.clipboard.writeText(cmd)
    showToast('success', t('tunnel.copied'))
  } catch {
    showToast('failure', t('tunnel.copy_failed'))
  }
}

function openSiteTerminal() {
  if (!result.value?.site_key) return
  router.push({ name: 'terminal', params: { serverKey: result.value.site_key } })
}

function resetWizard() {
  step.value = 1
  plan.value = null
  result.value = null
  cleanupSummary.value = null
}

onMounted(async () => {
  try {
    const res = await apiGet('/api/project-wizard/presets')
    presets.value = res.presets || []
  } catch {
    presets.value = []
  }
  if (!form.value.php_service && phpOptions.value.length > 0) {
    const running = phpOptions.value.find(
      (opt) => data.php_controllers?.statuses?.[opt.value]?.state === 'running',
    )
    form.value.php_service = running?.value || phpOptions.value[0].value
  }
})
</script>

<template>
  <section class="panel wizard-page">
    <div class="panel-heading">
      <div class="panel-heading-row">
        <div>
          <h2>{{ t('wizard.title') }}</h2>
          <p>{{ t('wizard.subtitle') }}</p>
        </div>
        <div class="wizard-steps-indicator">
          <Tag :value="`1. ${t('wizard.step_configure')}`" :severity="step === 1 ? 'primary' : 'secondary'" rounded />
          <Tag :value="`2. ${t('wizard.step_plan')}`" :severity="step === 2 ? 'primary' : 'secondary'" rounded />
          <Tag :value="`3. ${t('wizard.step_result')}`" :severity="step === 3 ? 'primary' : 'secondary'" rounded />
        </div>
      </div>
    </div>

    <div class="panel-body wizard-body">
      <template v-if="step === 1">
        <div class="wizard-form-grid">
          <div class="wizard-field wizard-field-full">
            <label>{{ t('wizard.preset') }}</label>
            <SelectButton
              v-model="form.preset"
              :options="presets"
              option-label="label"
              option-value="id"
              :allow-empty="false"
            />
          </div>

          <label class="wizard-field">
            <span>{{ t('wizard.app_name') }}</span>
            <InputText v-model="form.app_name" placeholder="my-shop" fluid />
          </label>

          <label class="wizard-field">
            <span>{{ t('wizard.domain_name') }}</span>
            <InputText v-model="form.domain_name" placeholder="my-shop.test" fluid @input="domainTouched = true" />
          </label>

          <label class="wizard-field">
            <span>{{ t('wizard.folder') }}</span>
            <InputText v-model="form.folder" placeholder="my-shop" fluid @input="folderTouched = true" />
          </label>

          <label class="wizard-field">
            <span>{{ t('wizard.php_version') }}</span>
            <Select
              v-model="form.php_service"
              :options="phpOptions"
              option-label="label"
              option-value="value"
              fluid
            />
          </label>

          <label class="wizard-field">
            <span>{{ t('wizard.web_server') }}</span>
            <SelectButton
              v-model="form.web_server"
              :options="webOptions"
              option-label="label"
              option-value="value"
              :allow-empty="false"
            />
          </label>

          <label class="wizard-field">
            <span>{{ t('wizard.database') }}</span>
            <Select
              v-model="form.database"
              :options="dbOptions"
              option-label="label"
              option-value="value"
              fluid
            />
          </label>

          <label v-if="form.database !== 'none'" class="wizard-field">
            <span>{{ t('wizard.db_name') }}</span>
            <InputText v-model="form.db_name" placeholder="my_shop" fluid @input="dbTouched = true" />
          </label>

          <div class="wizard-toggles wizard-field-full">
            <label class="workspace-check">
              <Checkbox v-model="form.ssl_enabled" binary />
              <span>{{ t('wizard.ssl_enabled') }}</span>
            </label>
            <label class="workspace-check">
              <Checkbox v-model="form.use_redis" binary />
              <span>{{ t('wizard.use_redis') }}</span>
            </label>
            <label class="workspace-check">
              <Checkbox v-model="form.create_env" binary />
              <span>{{ t('wizard.create_env') }}</span>
            </label>
            <label v-if="currentPreset.supports_worker" class="workspace-check">
              <Checkbox v-model="form.enable_worker" binary />
              <span>{{ t('wizard.enable_worker') }}</span>
            </label>
            <label class="workspace-check">
              <Checkbox v-model="form.download_source" binary />
              <span>{{ t('wizard.download_source') }}</span>
            </label>
          </div>
        </div>

        <div class="wizard-footer-actions">
          <Button
            type="button"
            icon="pi pi-arrow-right"
            icon-pos="right"
            :label="t('wizard.preview_plan')"
            :loading="planning"
            :disabled="!form.app_name.trim() || !form.domain_name.trim() || planning"
            @click="buildPlan"
          />
        </div>
      </template>

      <template v-else-if="step === 2 && plan">
        <Message v-if="!plan.valid" severity="error" :closable="false">
          <ul class="wizard-error-list">
            <li v-for="(err, field) in plan.errors" :key="field">
              <strong>{{ field }}:</strong> {{ te(err.key) ? t(err.key, err.parameters || {}) : err.key }}
            </li>
          </ul>
        </Message>

        <Message v-if="plan.requires_network" severity="warn" :closable="false">
          {{ t('wizard.network_notice') }}
        </Message>

        <Message v-for="warnKey in plan.warnings" :key="warnKey" severity="info" :closable="false">
          {{ t(warnKey) }}
        </Message>

        <div class="wizard-plan-card">
          <h3>{{ t('wizard.plan_steps_title') }}</h3>
          <ol class="wizard-plan-list">
            <li v-for="item in plan.steps" :key="item.id">
              <strong>{{ t(`wizard.step_label.${item.id}`) }}</strong>
              <code>{{ item.target }}</code>
              <Tag :value="t(`wizard.plan_action.${item.action}`)" :severity="item.network ? 'warn' : 'info'" rounded />
            </li>
          </ol>
        </div>

        <div v-if="plan.env_preview" class="wizard-preview-block">
          <strong>{{ t('wizard.env_preview_title') }}</strong>
          <pre class="activity-log-pre">{{ plan.env_preview }}</pre>
        </div>

        <div v-if="plan.worker_preview" class="wizard-preview-block">
          <strong>{{ t('wizard.worker_preview_title') }}</strong>
          <pre class="activity-log-pre">{{ plan.worker_preview }}</pre>
        </div>

        <div class="wizard-footer-actions">
          <Button type="button" severity="secondary" outlined icon="pi pi-arrow-left" :label="t('wizard.back')" @click="step = 1" />
          <Button
            type="button"
            icon="pi pi-check"
            :label="t('wizard.run_setup')"
            :loading="applying"
            :disabled="!plan.valid || applying"
            @click="applyPlan"
          />
        </div>
      </template>

      <template v-else-if="step === 3 && result">
        <Message :severity="result.status === 'success' ? 'success' : 'error'" :closable="false">
          {{ result.status === 'success' ? t('wizard.applied') : t('wizard.apply_failed') }}
        </Message>

        <div class="wizard-plan-card">
          <h3>{{ t('wizard.execution_steps') }}</h3>
          <ol class="wizard-plan-list">
            <li v-for="item in result.steps" :key="item.id">
              <strong>{{ t(`wizard.step_label.${item.id}`) }}</strong>
              <code>{{ item.target }}</code>
              <Tag :value="t(`wizard.result_status.${item.status}`)" :severity="stepSeverity(item.status)" rounded />
              <small v-if="item.detail && item.status === 'failed'" class="p-error">{{ item.detail }}</small>
            </li>
          </ol>
        </div>

        <div v-if="result.scaffold_command && result.status === 'success'" class="wizard-scaffold-box">
          <strong>{{ t('wizard.next_terminal_title') }}</strong>
          <p>{{ t('wizard.next_terminal_hint') }}</p>
          <div class="wizard-cmd-row">
            <code>{{ result.scaffold_command }}</code>
            <Button type="button" size="small" severity="secondary" outlined icon="pi pi-copy" :label="t('tunnel.copy')" @click="copyScaffoldCommand" />
            <Button v-if="result.site_key" type="button" size="small" icon="pi pi-desktop" :label="t('palette.terminal')" @click="openSiteTerminal" />
          </div>
        </div>

        <div v-if="cleanupSummary" class="wizard-plan-card">
          <strong>{{ t('wizard.cleanup_result_title') }}</strong>
          <p v-if="cleanupSummary.cleaned.length">{{ t('wizard.cleanup_removed') }}: <code>{{ cleanupSummary.cleaned.join(', ') }}</code></p>
          <p v-if="cleanupSummary.skipped.length">{{ t('wizard.cleanup_skipped') }}: <code>{{ cleanupSummary.skipped.join(', ') }}</code></p>
        </div>

        <div class="wizard-footer-actions">
          <Button type="button" severity="secondary" outlined :label="t('wizard.new_project')" @click="resetWizard" />
          <Button
            v-if="hasCreatedResources && !cleanupSummary"
            type="button"
            severity="danger"
            outlined
            icon="pi pi-trash"
            :label="t('wizard.cleanup')"
            :loading="cleaning"
            @click="cleanupResources"
          />
          <Button type="button" icon="pi pi-home" :label="t('nav.home')" @click="router.push('/')" />
        </div>
      </template>
    </div>
  </section>
</template>
