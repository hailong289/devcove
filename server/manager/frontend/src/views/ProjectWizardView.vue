<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Badge from 'primevue/badge'
import Button from 'primevue/button'
import Card from 'primevue/card'
import Divider from 'primevue/divider'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import ProgressBar from 'primevue/progressbar'
import ProgressSpinner from 'primevue/progressspinner'
import Select from 'primevue/select'
import SelectButton from 'primevue/selectbutton'
import Step from 'primevue/step'
import StepList from 'primevue/steplist'
import Stepper from 'primevue/stepper'
import Tab from 'primevue/tab'
import TabList from 'primevue/tablist'
import TabPanel from 'primevue/tabpanel'
import TabPanels from 'primevue/tabpanels'
import Tabs from 'primevue/tabs'
import Tag from 'primevue/tag'
import ToggleSwitch from 'primevue/toggleswitch'
import DomainNameCombobox from '../components/DomainNameCombobox.vue'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { LOCAL_TLDS } from '../lib/localDomain'
import { highlightLog } from '../lib/logHighlight'

const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const {
  data,
  applyBootstrap,
  loadBootstrap,
  showToast,
  translateApiError,
  siteUrl,
  stateLabel,
  phpServiceState,
  infraServiceState,
  supervisorServiceState,
  phpAction,
  infraAction,
  supervisorAction,
  writeDomainHostsAdmin,
  isPending,
} = useManager()

const step = ref(1)
const presets = ref([])
const planning = ref(false)
const applying = ref(false)
const cleaning = ref(false)
const autoScaffolding = ref(false)
const busyService = ref('')
const plan = ref(null)
const result = ref(null)
const cleanupSummary = ref(null)
const previewTab = ref('env')
const scaffoldJob = ref(null)
const scaffoldNow = ref(Date.now())
const scaffoldLogEl = ref(null)
let scaffoldPollTimer = null
let scaffoldClockTimer = null
let scaffoldPollErrors = 0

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

function serviceStateSeverity(state) {
  if (state === 'running') return 'success'
  if (state === 'stopped') return 'secondary'
  if (state === 'busy') return 'info'
  if (state === 'error') return 'danger'
  return 'warn'
}

const phpOptions = computed(() =>
  Object.entries(data.php_controllers?.targets || {}).map(([service, target]) => {
    const state = phpServiceState(service)
    return {
      value: service,
      label: target?.label || service,
      state,
      stateText: stateLabel(state),
    }
  }),
)

const selectedPhpOption = computed(
  () => phpOptions.value.find((opt) => opt.value === form.value.php_service) || null,
)

const dbOptions = computed(() => {
  const mysqlState = infraServiceState('mysql')
  const pgState = infraServiceState('postgres')
  return [
    { value: 'mysql', label: 'MySQL', state: mysqlState, stateText: stateLabel(mysqlState) },
    { value: 'postgres', label: 'PostgreSQL', state: pgState, stateText: stateLabel(pgState) },
    { value: 'none', label: t('wizard.db_none'), state: 'running', stateText: '' },
  ]
})

const selectedDbOption = computed(
  () => dbOptions.value.find((opt) => opt.value === form.value.database) || null,
)

const webOptions = computed(() => {
  const nginxState = data.nginx_management?.state || 'not_created'
  const apacheState = infraServiceState('apache')
  return [
    { value: 'nginx', label: 'Nginx', state: nginxState, stateText: stateLabel(nginxState) },
    { value: 'apache', label: 'Apache', state: apacheState, stateText: stateLabel(apacheState) },
  ]
})

const selectedWebOption = computed(
  () => webOptions.value.find((opt) => opt.value === form.value.web_server) || webOptions.value[0],
)

const currentPreset = computed(
  () =>
    presets.value.find((p) => p.id === form.value.preset) || {
      id: form.value.preset,
      label: form.value.preset,
      docroot_suffix: 'public',
      supports_worker: true,
      default_db: 'mysql',
    },
)

const supervisorServiceForPhp = computed(() => {
  if (!form.value.php_service) return ''
  const candidate = form.value.php_service.replace(/^php-/, 'supervisor-')
  return data.supervisor_services?.targets?.[candidate] ? candidate : ''
})

const selectedPhpLabel = computed(() => selectedPhpOption.value?.label || form.value.php_service || 'PHP')
const selectedWebLabel = computed(() => (form.value.web_server === 'apache' ? 'Apache' : 'Nginx'))

const previewUrl = computed(() => {
  const domain = form.value.domain_name.trim() || 'my-shop.test'
  return `${form.value.ssl_enabled ? 'https' : 'http'}://${domain}`
})

const createdSiteHref = computed(() => {
  const domain = form.value.domain_name.trim()
  if (!domain) return ''
  const srv = result.value?.site_key ? data.servers?.[result.value.site_key] : null
  return siteUrl(domain, form.value.ssl_enabled, srv || { WEB_SERVER: form.value.web_server })
})

const previewDocroot = computed(() => {
  const folder = form.value.folder.trim() || 'my-shop'
  const suffix = currentPreset.value.docroot_suffix
  return suffix ? `${folder}/${suffix}` : folder
})

const summaryDbText = computed(() => {
  if (form.value.database === 'none') return t('wizard.db_none')
  const name = form.value.db_name.trim() || 'app'
  return `${form.value.database} / ${name}`
})

// Live readiness for every container required by the selected wizard options.
const requiredServices = computed(() => {
  const list = []
  const webSvc = form.value.web_server === 'apache' ? 'apache' : 'nginx'
  const webState = webSvc === 'apache' ? infraServiceState('apache') : data.nginx_management?.state || 'not_created'
  list.push({
    id: `web:${webSvc}`,
    kind: webSvc === 'apache' ? 'infra' : 'nginx',
    service: webSvc,
    label: webSvc === 'apache' ? 'Apache' : 'Nginx',
    icon: 'pi-server',
    state: webState,
  })
  if (form.value.php_service) {
    list.push({
      id: `php:${form.value.php_service}`,
      kind: 'php',
      service: form.value.php_service,
      label: selectedPhpLabel.value,
      icon: 'pi-code',
      state: phpServiceState(form.value.php_service),
    })
  }
  if (form.value.database !== 'none') {
    list.push({
      id: `infra:${form.value.database}`,
      kind: 'infra',
      service: form.value.database,
      label: form.value.database === 'postgres' ? 'PostgreSQL' : 'MySQL',
      icon: 'pi-database',
      state: infraServiceState(form.value.database),
    })
  }
  if (form.value.use_redis) {
    list.push({
      id: 'infra:redis',
      kind: 'infra',
      service: 'redis',
      label: 'Redis',
      icon: 'pi-bolt',
      state: infraServiceState('redis'),
    })
  }
  if (form.value.enable_worker && currentPreset.value.supports_worker && supervisorServiceForPhp.value) {
    const sup = supervisorServiceForPhp.value
    list.push({
      id: `supervisor:${sup}`,
      kind: 'supervisor',
      service: sup,
      label: data.supervisor_services?.targets?.[sup]?.label || sup,
      icon: 'pi-cog',
      state: supervisorServiceState(sup),
    })
  }
  return list
})

const unreadyServices = computed(() => requiredServices.value.filter((item) => item.state !== 'running'))
const phpRequirement = computed(() => requiredServices.value.find((item) => item.kind === 'php') || null)
const phpReady = computed(() => phpRequirement.value?.state === 'running')
const webReady = computed(() => selectedWebOption.value?.state === 'running')
const siteReadyToOpen = computed(() => phpReady.value && webReady.value)

const normalizedDomain = computed(() => String(form.value.domain_name || '').trim().toLowerCase())

const quickSuffixes = computed(() => {
  const raw = normalizedDomain.value
  if (!raw || raw.includes('.') || /\s/.test(raw)) return []
  return LOCAL_TLDS.map((tld) => ({ tld, full: `${raw}${tld}` }))
})

function applyQuickSuffix(fullDomain) {
  domainTouched.value = true
  form.value.domain_name = fullDomain
}

const domainConflict = computed(() => {
  const domain = normalizedDomain.value
  if (!domain) return ''
  for (const srv of Object.values(data.servers || {})) {
    if (String(srv?.DOMAIN_NAME || '').trim().toLowerCase() === domain) {
      return srv?.APP_NAME || srv?.DOMAIN_NAME || domain
    }
  }
  return ''
})

const domainWildcardPattern = computed(() => {
  const domain = normalizedDomain.value
  if (!domain || !domain.includes('.')) return ''
  const tld = domain.split('.').pop()
  return (data.hosts_wildcard_tlds || []).includes(tld) ? `*.${tld}` : ''
})

const domainHostsState = computed(() => {
  const domain = normalizedDomain.value
  if (!domain) return 'unknown'
  return data.hosts_status?.domains?.[domain] || 'missing'
})

const hostsReady = computed(
  () => domainHostsState.value === 'synced' || domainHostsState.value === 'wildcard' || Boolean(domainWildcardPattern.value),
)
const environmentFullyReady = computed(() => unreadyServices.value.length === 0 && hostsReady.value)

const featureToggles = computed(() => {
  const redisState = infraServiceState('redis')
  const supSvc = supervisorServiceForPhp.value
  const supState = supSvc ? supervisorServiceState(supSvc) : ''
  const items = [
    { key: 'ssl_enabled', icon: 'pi-lock', label: t('wizard.ssl_enabled'), desc: t('wizard.opt_ssl_desc') },
    {
      key: 'use_redis',
      icon: 'pi-bolt',
      label: t('wizard.use_redis'),
      desc: t('wizard.opt_redis_desc'),
      state: redisState,
    },
    { key: 'create_env', icon: 'pi-file-edit', label: t('wizard.create_env'), desc: t('wizard.opt_env_desc') },
  ]
  if (currentPreset.value.supports_worker) {
    items.push({
      key: 'enable_worker',
      icon: 'pi-cog',
      label: t('wizard.enable_worker'),
      desc: t('wizard.opt_worker_desc'),
      state: supState,
    })
  }
  items.push({
    key: 'download_source',
    icon: 'pi-download',
    label: t('wizard.download_source'),
    desc: t('wizard.opt_download_desc'),
  })
  return items
})

function serviceActionName(state) {
  return state === 'stopped' ? 'start' : 'create'
}

function serviceActionLabel(state) {
  return t(state === 'stopped' ? 'wizard.action_start' : 'wizard.action_install')
}

function isServiceBusy(item) {
  if (!item) return false
  if (busyService.value === item.id || item.state === 'busy') return true
  if (item.kind === 'php') return isPending('php', { service: item.service })
  if (item.kind === 'infra') return isPending('infra', { service: item.service })
  if (item.kind === 'supervisor') return isPending('supervisor', { service: item.service })
  return false
}

async function ensureService(item) {
  if (!item || item.state === 'running' || isServiceBusy(item)) return
  const action = serviceActionName(item.state)
  busyService.value = item.id
  try {
    if (item.kind === 'nginx') {
      const res = await apiSend('POST', `/api/nginx/actions/${action}`, {})
      if (res.nginx_management) {
        data.nginx_management = { ...(data.nginx_management || {}), ...res.nginx_management }
      }
      showToast('success', t(res.message_key || 'nginx.requested'))
    } else if (item.kind === 'php') {
      await phpAction(item.service, action)
    } else if (item.kind === 'infra') {
      await infraAction(item.service, action)
    } else if (item.kind === 'supervisor') {
      await supervisorAction(item.service, action)
    }
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    busyService.value = ''
  }
}

async function syncDomainHosts() {
  const domain = form.value.domain_name.trim()
  if (!domain) return
  await writeDomainHostsAdmin(domain)
}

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

watch(plan, (next) => {
  if (!next) return
  if (next.env_preview) previewTab.value = 'env'
  else if (next.worker_preview) previewTab.value = 'worker'
})

function selectPreset(id) {
  form.value.preset = id
}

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

const activePreviewText = computed(() => {
  if (!plan.value) return ''
  return previewTab.value === 'worker' ? plan.value.worker_preview || '' : plan.value.env_preview || ''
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
  stopScaffoldPoll()
  scaffoldJob.value = null
  try {
    const res = await apiSend('POST', '/api/project-wizard/apply', form.value)
    result.value = res.result
    step.value = 3
    if (res.bootstrap) applyBootstrap(res.bootstrap)
    else await loadBootstrap({ silent: true })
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
  stopScaffoldPoll()
  scaffoldJob.value = null
  try {
    const res = await apiSend('POST', '/api/project-wizard/cleanup', {
      created_resources: result.value.created_resources,
    })
    cleanupSummary.value = res.cleanup
    if (res.bootstrap) applyBootstrap(res.bootstrap)
    else await loadBootstrap({ silent: true })
    showToast('success', t(res.message_key || 'wizard.cleaned_up'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    cleaning.value = false
  }
}

async function copyText(text) {
  if (!text) return
  try {
    await navigator.clipboard.writeText(text)
    showToast('success', t('tunnel.copied'))
  } catch {
    showToast('failure', t('tunnel.copy_failed'))
  }
}

function openSiteTerminal(run = '') {
  if (!result.value?.site_key || !phpReady.value) return
  router.push({
    name: 'terminal',
    params: { serverKey: result.value.site_key },
    ...(run ? { query: { run } } : {}),
  })
}

async function waitForPhpReady(timeoutMs = 120000) {
  const deadline = Date.now() + timeoutMs
  while (Date.now() < deadline) {
    if (phpReady.value) return true
    if (phpRequirement.value?.state === 'error') return false
    await new Promise((resolve) => setTimeout(resolve, 1000))
  }
  return phpReady.value
}

const scaffoldRunning = computed(() => scaffoldJob.value?.status === 'running')

const scaffoldProgress = computed(() => {
  const job = scaffoldJob.value
  if (!job) return { phase: 'prepare', percent: 0, indeterminate: false }
  if (job.status === 'done') return { phase: 'done', percent: 100, indeterminate: false }
  if (job.status === 'failed') return { phase: 'failed', percent: 100, indeterminate: false }
  const log = String(job.log || '')
  if (/Application key set successfully|package:discover|post-root-package-install/i.test(log)) {
    return { phase: 'finalize', percent: 90, indeterminate: false }
  }
  if (/Generating optimized autoload|Writing lock file|Extracting archive/i.test(log)) {
    return { phase: 'install', percent: 74, indeterminate: false }
  }
  const pkgHits = (log.match(/(?:Downloading|Installing)\s+/gi) || []).length
  if (pkgHits > 0) {
    return { phase: 'download', percent: Math.min(68, 18 + pkgHits), indeterminate: false }
  }
  return { phase: 'prepare', percent: 12, indeterminate: true }
})

const scaffoldElapsed = computed(() => {
  const job = scaffoldJob.value
  if (!job?.started_at) return ''
  const startMs = new Date(job.started_at).getTime()
  const endMs = job.finished_at ? new Date(job.finished_at).getTime() : scaffoldNow.value
  if (Number.isNaN(startMs)) return ''
  const seconds = Math.max(0, Math.floor((endMs - startMs) / 1000))
  return `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`
})

const scaffoldLogHtml = computed(() => highlightLog(scaffoldJob.value?.log || t('progress.waiting')))

watch(
  () => scaffoldJob.value?.log,
  async () => {
    await nextTick()
    if (scaffoldLogEl.value) {
      scaffoldLogEl.value.scrollTop = scaffoldLogEl.value.scrollHeight
    }
  },
)

function stopScaffoldPoll() {
  if (scaffoldPollTimer) {
    clearTimeout(scaffoldPollTimer)
    scaffoldPollTimer = null
  }
  if (scaffoldClockTimer) {
    clearInterval(scaffoldClockTimer)
    scaffoldClockTimer = null
  }
  scaffoldPollErrors = 0
}

function scheduleNextScaffoldPoll(jobId) {
  if (scaffoldPollTimer) clearTimeout(scaffoldPollTimer)
  scaffoldPollTimer = setTimeout(() => pollScaffoldJob(jobId), 1000)
}

async function pollScaffoldJob(jobId) {
  scaffoldPollTimer = null
  if (scaffoldJob.value?.job_id !== jobId) return
  try {
    const res = await apiGet(`/api/project-wizard/scaffold/${encodeURIComponent(jobId)}`)
    const job = res.job
    if (!job || scaffoldJob.value?.job_id !== jobId) return
    scaffoldPollErrors = 0
    scaffoldJob.value = job
    if (job.status !== 'running') {
      stopScaffoldPoll()
      await loadBootstrap({ silent: true })
      if (job.status === 'done') {
        showToast('success', t('wizard.scaffold_done'))
      } else {
        showToast('failure', t('wizard.scaffold_failed', { code: job.exit_code ?? 1 }))
      }
      return
    }
    scheduleNextScaffoldPoll(jobId)
  } catch (error) {
    scaffoldPollErrors += 1
    if (scaffoldPollErrors >= 3) {
      const msg = translateApiError(error)
      stopScaffoldPoll()
      if (scaffoldJob.value?.job_id === jobId) {
        scaffoldJob.value = {
          ...scaffoldJob.value,
          status: 'failed',
          exit_code: 1,
          finished_at: new Date().toISOString(),
          log: [scaffoldJob.value.log, msg].filter(Boolean).join('\n'),
        }
      }
      showToast('failure', msg)
      return
    }
    scheduleNextScaffoldPoll(jobId)
  }
}

async function autoRunScaffold() {
  const key = result.value?.site_key
  if (!key || autoScaffolding.value || scaffoldRunning.value) return

  autoScaffolding.value = true
  try {
    if (!phpReady.value) {
      if (!phpRequirement.value) return
      await ensureService(phpRequirement.value)
      const ready = await waitForPhpReady()
      if (!ready) {
        showToast('failure', t('wizard.terminal_needs_php', { php: selectedPhpLabel.value }))
        return
      }
    }

    stopScaffoldPoll()
    const res = await apiSend('POST', '/api/project-wizard/scaffold/start', {
      site_key: key,
      preset: form.value.preset,
      create_env: form.value.create_env,
    })
    scaffoldJob.value = res.job
    scaffoldNow.value = Date.now()
    scaffoldClockTimer = setInterval(() => {
      scaffoldNow.value = Date.now()
    }, 1000)
    await pollScaffoldJob(res.job.job_id)
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    autoScaffolding.value = false
  }
}

function resetWizard() {
  stopScaffoldPoll()
  scaffoldJob.value = null
  step.value = 1
  plan.value = null
  result.value = null
  cleanupSummary.value = null
}

onBeforeUnmount(stopScaffoldPoll)

function openCreatedSite() {
  if (!createdSiteHref.value || !siteReadyToOpen.value) return
  window.open(createdSiteHref.value, '_blank', 'noopener,noreferrer')
}

onMounted(async () => {
  try {
    const res = await apiGet('/api/project-wizard/presets')
    presets.value = res.presets || []
  } catch {
    presets.value = []
  }

  // Accept prefilled fields when handed off from ServerFormDialog.
  const q = route.query || {}
  if (typeof q.preset === 'string' && presets.value.some((p) => p.id === q.preset)) {
    form.value.preset = q.preset
  }
  if (typeof q.app_name === 'string' && q.app_name.trim()) {
    form.value.app_name = q.app_name.trim()
  }
  if (typeof q.domain_name === 'string' && q.domain_name.trim()) {
    domainTouched.value = true
    form.value.domain_name = q.domain_name.trim().toLowerCase()
  }
  if (typeof q.web_server === 'string' && ['nginx', 'apache'].includes(q.web_server)) {
    form.value.web_server = q.web_server
  }
  if (q.ssl_enabled === '0' || q.ssl_enabled === '1') {
    form.value.ssl_enabled = q.ssl_enabled === '1'
  }
  if (typeof q.php_service === 'string' && phpOptions.value.some((opt) => opt.value === q.php_service)) {
    form.value.php_service = q.php_service
  }

  if (!form.value.php_service && phpOptions.value.length > 0) {
    const running = phpOptions.value.find((opt) => opt.state === 'running')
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
          <p class="wizard-subtitle">{{ t('wizard.subtitle') }}</p>
        </div>
        <Tag
          :value="`${currentPreset.label} · ${selectedPhpLabel} · ${selectedWebLabel}`"
          severity="info"
          rounded
        />
      </div>

      <Stepper :value="step" linear class="wizard-stepper">
        <StepList>
          <Step :value="1">{{ t('wizard.step_configure') }}</Step>
          <Step :value="2">{{ t('wizard.step_plan') }}</Step>
          <Step :value="3">{{ t('wizard.step_result') }}</Step>
        </StepList>
      </Stepper>
    </div>

    <div class="panel-body wizard-body">
      <!-- STEP 1: CONFIGURE -->
      <div v-if="step === 1" class="wizard-config-layout">
        <div class="wizard-config-main">
          <!-- 1. Preset cards -->
          <div class="wizard-section">
            <span class="wizard-section-label">{{ t('wizard.section_preset') }}</span>
            <div class="wizard-preset-grid" role="radiogroup" :aria-label="t('wizard.preset')">
              <Card
                v-for="p in presets"
                :key="p.id"
                role="radio"
                tabindex="0"
                :aria-checked="form.preset === p.id"
                class="wizard-preset-card"
                :class="{ 'is-selected': form.preset === p.id }"
                @click="selectPreset(p.id)"
                @keydown.enter.prevent="selectPreset(p.id)"
                @keydown.space.prevent="selectPreset(p.id)"
              >
                <template #content>
                  <div class="wizard-preset-head">
                    <strong>{{ p.label }}</strong>
                    <Tag
                      :value="p.default_db === 'postgres' ? 'PostgreSQL' : 'MySQL'"
                      :severity="form.preset === p.id ? 'info' : 'secondary'"
                      rounded
                    />
                  </div>
                  <p v-if="te(`wizard.preset_desc.${p.id}`)" class="wizard-preset-desc">
                    {{ t(`wizard.preset_desc.${p.id}`) }}
                  </p>
                  <div class="wizard-preset-meta">
                    <Tag :value="`/${p.docroot_suffix || 'root'}`" severity="secondary" />
                    <Tag v-if="p.supports_worker" :value="t('wizard.preset_worker_tag')" severity="secondary" />
                  </div>
                </template>
              </Card>
            </div>
          </div>

          <!-- 2. Project Identity -->
          <Card class="wizard-card">
            <template #title>
              <span class="wizard-card-title">
                <i class="pi pi-folder" aria-hidden="true" />
                {{ t('wizard.section_identity') }}
              </span>
            </template>
            <template #content>
              <div class="wizard-form-grid">
                <label class="wizard-field">
                  <span>{{ t('wizard.app_name') }}</span>
                  <InputText v-model="form.app_name" placeholder="my-shop" fluid />
                </label>

                <div class="wizard-field">
                  <div class="wizard-field-head">
                    <label for="wizard-domain">{{ t('wizard.domain_name') }}</label>
                    <div v-if="quickSuffixes.length" class="server-form-suffixes">
                      <button
                        v-for="item in quickSuffixes"
                        :key="item.tld"
                        type="button"
                        class="server-form-suffix-chip"
                        @mousedown.prevent="applyQuickSuffix(item.full)"
                        @click="applyQuickSuffix(item.full)"
                      >
                        {{ item.full }}
                      </button>
                    </div>
                  </div>
                  <DomainNameCombobox
                    input-id="wizard-domain"
                    v-model="form.domain_name"
                    :invalid="!!domainConflict"
                    placeholder="my-shop.test"
                    @update:model-value="domainTouched = true"
                  />
                  <small v-if="domainConflict" class="p-error">
                    {{ t('wizard.domain_conflict', { app: domainConflict }) }}
                  </small>
                  <small v-else-if="domainWildcardPattern" class="wizard-domain-hint is-ok">
                    <i class="pi pi-check-circle" aria-hidden="true" />
                    {{ t('wizard.domain_wildcard_ok', { pattern: domainWildcardPattern }) }}
                  </small>
                  <small v-else-if="domainHostsState === 'synced'" class="wizard-domain-hint is-ok">
                    <i class="pi pi-check-circle" aria-hidden="true" />
                    {{ t('wizard.domain_hosts_ok') }}
                  </small>
                  <small v-else-if="normalizedDomain && normalizedDomain.includes('.')" class="wizard-domain-hint">
                    <i class="pi pi-info-circle" aria-hidden="true" />
                    {{ t('wizard.domain_hosts_needed') }}
                  </small>
                </div>

                <label class="wizard-field wizard-field-full">
                  <span class="wizard-field-head">
                    <span>{{ t('wizard.folder') }}</span>
                    <code class="wizard-docroot-hint">/var/www/source/{{ previewDocroot }}</code>
                  </span>
                  <InputText v-model="form.folder" placeholder="my-shop" fluid @input="folderTouched = true" />
                </label>
              </div>
            </template>
          </Card>

          <!-- 3. Runtime & Database -->
          <Card class="wizard-card">
            <template #title>
              <span class="wizard-card-title">
                <i class="pi pi-server" aria-hidden="true" />
                {{ t('wizard.section_runtime') }}
              </span>
            </template>
            <template #content>
              <div class="wizard-form-grid">
                <label class="wizard-field">
                  <span>{{ t('wizard.php_version') }}</span>
                  <Select
                    v-model="form.php_service"
                    :options="phpOptions"
                    option-label="label"
                    option-value="value"
                    fluid
                  >
                    <template #value="slotProps">
                      <div v-if="selectedPhpOption" class="server-form-php-opt">
                        <span class="server-form-state-dot" :class="`is-${selectedPhpOption.state}`" />
                        <span>{{ selectedPhpOption.label }}</span>
                        <small>{{ selectedPhpOption.stateText }}</small>
                      </div>
                      <span v-else>{{ slotProps.placeholder }}</span>
                    </template>
                    <template #option="slotProps">
                      <div class="server-form-php-opt">
                        <span class="server-form-state-dot" :class="`is-${slotProps.option.state}`" />
                        <span>{{ slotProps.option.label }}</span>
                        <small>{{ slotProps.option.stateText }}</small>
                      </div>
                    </template>
                  </Select>
                </label>

                <div class="wizard-field">
                  <span class="wizard-field-head">
                    <span>{{ t('wizard.web_server') }}</span>
                    <Tag
                      v-if="selectedWebOption"
                      :value="selectedWebOption.stateText"
                      :severity="serviceStateSeverity(selectedWebOption.state)"
                      rounded
                    />
                  </span>
                  <SelectButton
                    v-model="form.web_server"
                    :options="webOptions"
                    option-label="label"
                    option-value="value"
                    :allow-empty="false"
                  />
                </div>

                <label class="wizard-field">
                  <span>{{ t('wizard.database') }}</span>
                  <Select
                    v-model="form.database"
                    :options="dbOptions"
                    option-label="label"
                    option-value="value"
                    fluid
                  >
                    <template #value="slotProps">
                      <div v-if="selectedDbOption" class="server-form-php-opt">
                        <span
                          v-if="selectedDbOption.value !== 'none'"
                          class="server-form-state-dot"
                          :class="`is-${selectedDbOption.state}`"
                        />
                        <span>{{ selectedDbOption.label }}</span>
                        <small v-if="selectedDbOption.stateText">{{ selectedDbOption.stateText }}</small>
                      </div>
                      <span v-else>{{ slotProps.placeholder }}</span>
                    </template>
                    <template #option="slotProps">
                      <div class="server-form-php-opt">
                        <span
                          v-if="slotProps.option.value !== 'none'"
                          class="server-form-state-dot"
                          :class="`is-${slotProps.option.state}`"
                        />
                        <span>{{ slotProps.option.label }}</span>
                        <small v-if="slotProps.option.stateText">{{ slotProps.option.stateText }}</small>
                      </div>
                    </template>
                  </Select>
                </label>

                <label v-if="form.database !== 'none'" class="wizard-field">
                  <span>{{ t('wizard.db_name') }}</span>
                  <InputText v-model="form.db_name" placeholder="my_shop" fluid @input="dbTouched = true" />
                </label>
              </div>
            </template>
          </Card>

          <!-- 4. Optional features -->
          <div class="wizard-section">
            <span class="wizard-section-label">{{ t('wizard.section_options') }}</span>
            <div class="wizard-toggles-grid">
              <label
                v-for="item in featureToggles"
                :key="item.key"
                class="wizard-toggle-tile"
                :class="{ 'is-checked': form[item.key] }"
              >
                <div class="wizard-toggle-copy">
                  <span class="wizard-toggle-title">
                    <i :class="['pi', item.icon]" aria-hidden="true" />
                    <span>{{ item.label }}</span>
                    <Tag
                      v-if="item.state && item.state !== 'running'"
                      :value="stateLabel(item.state)"
                      :severity="serviceStateSeverity(item.state)"
                      rounded
                    />
                  </span>
                  <small>{{ item.desc }}</small>
                </div>
                <ToggleSwitch v-model="form[item.key]" />
              </label>
            </div>
          </div>
        </div>

        <!-- Sticky Summary Sidebar -->
        <aside class="wizard-summary-aside">
          <Card class="wizard-card wizard-summary-card">
            <template #title>
              <div class="wizard-summary-head">
                <span>{{ t('wizard.summary_title') }}</span>
                <Tag :value="currentPreset.label" severity="info" rounded />
              </div>
            </template>
            <template #content>
              <dl class="wizard-summary-dl">
                <div>
                  <dt>{{ t('wizard.summary_url') }}</dt>
                  <dd><code class="wizard-summary-url">{{ previewUrl }}</code></dd>
                </div>
                <div>
                  <dt>{{ t('wizard.summary_docroot') }}</dt>
                  <dd><code>{{ previewDocroot }}</code></dd>
                </div>
                <div>
                  <dt>{{ t('wizard.summary_stack') }}</dt>
                  <dd>{{ selectedPhpLabel }} · {{ selectedWebLabel }}</dd>
                </div>
                <div>
                  <dt>{{ t('wizard.database') }}</dt>
                  <dd><code>{{ summaryDbText }}</code></dd>
                </div>
              </dl>

              <Divider />

              <div class="wizard-readiness-box">
                <div class="wizard-summary-head">
                  <span class="wizard-section-label">{{ t('wizard.env_readiness_title') }}</span>
                  <Tag
                    :value="`${requiredServices.length - unreadyServices.length}/${requiredServices.length}`"
                    :severity="unreadyServices.length === 0 ? 'success' : 'warn'"
                    rounded
                  />
                </div>

                <ul class="wizard-readiness-list">
                  <li v-for="svc in requiredServices" :key="svc.id">
                    <div class="wizard-readiness-name">
                      <span class="server-form-state-dot" :class="`is-${svc.state}`" aria-hidden="true" />
                      <span>{{ svc.label }}</span>
                      <small>{{ stateLabel(svc.state) }}</small>
                    </div>
                    <Button
                      v-if="svc.state !== 'running'"
                      type="button"
                      size="small"
                      severity="secondary"
                      outlined
                      :icon="svc.state === 'stopped' ? 'pi pi-play' : 'pi pi-download'"
                      :label="serviceActionLabel(svc.state)"
                      :loading="isServiceBusy(svc)"
                      :disabled="isServiceBusy(svc)"
                      @click="ensureService(svc)"
                    />
                    <i v-else class="pi pi-check-circle wizard-ready-icon" aria-hidden="true" />
                  </li>
                </ul>

                <Message v-if="unreadyServices.length > 0" severity="warn" size="small" :closable="false">
                  {{ t('wizard.env_missing_hint', { count: unreadyServices.length }) }}
                </Message>
              </div>
            </template>
            <template #footer>
              <div class="wizard-summary-footer">
                <Button
                  type="button"
                  icon="pi pi-arrow-right"
                  icon-pos="right"
                  fluid
                  :label="t('wizard.preview_plan')"
                  :loading="planning"
                  :disabled="!form.app_name.trim() || !form.domain_name.trim() || !!domainConflict || planning"
                  @click="buildPlan"
                />
                <small class="wizard-safe-note">{{ t('wizard.summary_safe_note') }}</small>
              </div>
            </template>
          </Card>
        </aside>
      </div>

      <!-- STEP 2: REVIEW PLAN -->
      <template v-else-if="step === 2 && plan">
        <div class="wizard-kpi-grid">
          <div class="home-kpi-card">
            <div class="home-kpi-copy">
              <span class="home-kpi-label">{{ t('wizard.preset') }}</span>
              <strong class="home-kpi-value">{{ currentPreset.label }}</strong>
            </div>
            <span class="home-kpi-icon is-primary" aria-hidden="true"><i class="pi pi-box" /></span>
          </div>
          <div class="home-kpi-card">
            <div class="home-kpi-copy">
              <span class="home-kpi-label">{{ t('wizard.domain_name') }}</span>
              <strong class="home-kpi-value is-mono">{{ previewUrl }}</strong>
            </div>
            <span class="home-kpi-icon is-ok" aria-hidden="true">
              <i :class="['pi', form.ssl_enabled ? 'pi-lock' : 'pi-globe']" />
            </span>
          </div>
          <div class="home-kpi-card">
            <div class="home-kpi-copy">
              <span class="home-kpi-label">{{ t('wizard.summary_stack') }}</span>
              <strong class="home-kpi-value">{{ selectedPhpLabel }} · {{ selectedWebLabel }}</strong>
            </div>
            <span class="home-kpi-icon is-primary" aria-hidden="true"><i class="pi pi-server" /></span>
          </div>
          <div class="home-kpi-card">
            <div class="home-kpi-copy">
              <span class="home-kpi-label">{{ t('wizard.database') }}</span>
              <strong class="home-kpi-value is-mono">{{ summaryDbText }}</strong>
            </div>
            <span class="home-kpi-icon is-primary" aria-hidden="true"><i class="pi pi-database" /></span>
          </div>
        </div>

        <Message v-if="!plan.valid" severity="error" :closable="false">
          <ul class="wizard-error-list">
            <li v-for="(err, field) in plan.errors" :key="field">
              <strong>{{ field }}:</strong> {{ te(err.key) ? t(err.key, err.parameters || {}) : err.key }}
            </li>
          </ul>
        </Message>

        <Message v-if="unreadyServices.length > 0" severity="warn" :closable="false">
          {{ t('wizard.env_missing_hint', { count: unreadyServices.length }) }}
        </Message>

        <Message v-if="plan.requires_network" severity="warn" :closable="false">
          {{ t('wizard.network_notice') }}
        </Message>

        <Message v-for="warnKey in plan.warnings" :key="warnKey" severity="info" :closable="false">
          {{ t(warnKey) }}
        </Message>

        <div class="wizard-plan-split">
          <Card class="wizard-card">
            <template #title>
              <div class="wizard-summary-head">
                <span class="wizard-card-title">
                  <i class="pi pi-list-check" aria-hidden="true" />
                  {{ t('wizard.plan_steps_title') }}
                </span>
                <Tag :value="t('wizard.step_count', { count: plan.steps.length })" severity="info" rounded />
              </div>
            </template>
            <template #content>
              <ol class="wizard-timeline-list">
                <li v-for="(item, idx) in plan.steps" :key="item.id">
                  <Badge :value="idx + 1" :severity="item.network ? 'warn' : 'info'" />
                  <div class="wizard-timeline-body">
                    <div class="wizard-timeline-head">
                      <strong>{{ t(`wizard.step_label.${item.id}`) }}</strong>
                      <Tag
                        :value="t(`wizard.plan_action.${item.action}`)"
                        :severity="item.network ? 'warn' : 'info'"
                        rounded
                      />
                    </div>
                    <code class="wizard-timeline-target">{{ item.target }}</code>
                  </div>
                </li>
              </ol>
            </template>
          </Card>

          <Card class="wizard-card wizard-preview-card">
            <template #title>
              <div class="wizard-summary-head">
                <span class="wizard-card-title">
                  <i class="pi pi-code" aria-hidden="true" />
                  {{ previewTab === 'worker' && plan.worker_preview ? t('wizard.worker_preview_title') : t('wizard.env_preview_title') }}
                </span>
                <Button
                  v-if="activePreviewText"
                  type="button"
                  size="small"
                  severity="secondary"
                  text
                  icon="pi pi-copy"
                  :label="t('tunnel.copy')"
                  @click="copyText(activePreviewText)"
                />
              </div>
            </template>
            <template #content>
              <Tabs v-if="plan.env_preview || plan.worker_preview" v-model:value="previewTab">
                <TabList>
                  <Tab v-if="plan.env_preview" value="env">{{ t('wizard.tab_env') }}</Tab>
                  <Tab v-if="plan.worker_preview" value="worker">{{ t('wizard.tab_worker') }}</Tab>
                </TabList>
                <TabPanels>
                  <TabPanel v-if="plan.env_preview" value="env">
                    <pre class="activity-log-pre wizard-code-pre">{{ plan.env_preview }}</pre>
                  </TabPanel>
                  <TabPanel v-if="plan.worker_preview" value="worker">
                    <pre class="activity-log-pre wizard-code-pre">{{ plan.worker_preview }}</pre>
                  </TabPanel>
                </TabPanels>
              </Tabs>
              <p v-else class="wizard-safe-note">{{ t('wizard.preview_tabs_empty') }}</p>
            </template>
          </Card>
        </div>

        <div class="wizard-footer-actions is-split">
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

      <!-- STEP 3: RESULT -->
      <template v-else-if="step === 3 && result">
        <Card
          class="wizard-card wizard-result-hero"
          :class="
            cleanupSummary
              ? 'is-cleaned'
              : result.status !== 'success'
                ? 'is-error'
                : environmentFullyReady
                  ? 'is-success'
                  : 'is-pending'
          "
        >
          <template #content>
            <div class="wizard-result-hero-row">
              <div class="wizard-result-hero-main">
                <span
                  class="home-kpi-icon"
                  :class="
                    cleanupSummary
                      ? 'is-primary'
                      : result.status !== 'success'
                        ? 'is-bad'
                        : environmentFullyReady
                          ? 'is-ok'
                          : 'is-warn'
                  "
                  aria-hidden="true"
                >
                  <i
                    :class="[
                      'pi',
                      cleanupSummary
                        ? 'pi-trash'
                        : result.status !== 'success'
                          ? 'pi-exclamation-triangle'
                          : environmentFullyReady
                            ? 'pi-check'
                            : 'pi-wrench',
                    ]"
                  />
                </span>
                <div>
                  <h3>
                    {{
                      cleanupSummary
                        ? t('wizard.cleaned_up')
                        : result.status !== 'success'
                          ? t('wizard.apply_failed')
                          : environmentFullyReady
                            ? t('wizard.applied')
                            : t('wizard.result_needs_setup')
                    }}
                  </h3>
                  <p class="wizard-subtitle">
                    <code>{{ previewUrl }}</code> · {{ selectedPhpLabel }} · {{ selectedWebLabel }}
                  </p>
                </div>
              </div>
              <Button
                v-if="!cleanupSummary && result.status === 'success' && createdSiteHref"
                type="button"
                size="small"
                :severity="siteReadyToOpen ? 'primary' : 'secondary'"
                :outlined="!siteReadyToOpen"
                icon="pi pi-external-link"
                icon-pos="right"
                :label="t('wizard.open_site')"
                :disabled="!siteReadyToOpen"
                :title="siteReadyToOpen ? createdSiteHref : t('wizard.open_site_needs_stack', { web: selectedWebLabel, php: selectedPhpLabel })"
                @click="openCreatedSite"
              />
            </div>
          </template>
        </Card>

        <Card v-if="cleanupSummary" class="wizard-card">
          <template #title>
            <span class="wizard-card-title">
              <i class="pi pi-trash" aria-hidden="true" />
              {{ t('wizard.cleanup_result_title') }}
            </span>
          </template>
          <template #content>
            <p v-if="cleanupSummary.cleaned.length" class="wizard-cleanup-line">
              {{ t('wizard.cleanup_removed') }}: <code>{{ cleanupSummary.cleaned.join(', ') }}</code>
            </p>
            <p v-if="cleanupSummary.skipped.length" class="wizard-cleanup-line">
              {{ t('wizard.cleanup_skipped') }}: <code>{{ cleanupSummary.skipped.join(', ') }}</code>
            </p>
          </template>
        </Card>

        <!-- Prepare Environment (only shown when not cleaned up and any required container or hosts entry isn't ready yet) -->
        <Card v-if="!cleanupSummary && result.status === 'success' && !environmentFullyReady" class="wizard-card wizard-prepare-card">
          <template #title>
            <div class="wizard-summary-head">
              <span class="wizard-card-title">
                <i class="pi pi-wrench" aria-hidden="true" />
                {{ t('wizard.prepare_env_title') }}
              </span>
              <Tag
                :value="`${requiredServices.length - unreadyServices.length}/${requiredServices.length}`"
                severity="warn"
                rounded
              />
            </div>
          </template>
          <template #content>
            <p class="wizard-scaffold-hint">{{ t('wizard.prepare_env_hint') }}</p>
            <ul class="wizard-readiness-list is-full">
              <li v-for="svc in requiredServices" :key="svc.id">
                <div class="wizard-readiness-name">
                  <span class="server-form-state-dot" :class="`is-${svc.state}`" aria-hidden="true" />
                  <strong>{{ svc.label }}</strong>
                  <Tag :value="stateLabel(svc.state)" :severity="serviceStateSeverity(svc.state)" rounded />
                </div>
                <Button
                  v-if="svc.state !== 'running'"
                  type="button"
                  size="small"
                  :icon="svc.state === 'stopped' ? 'pi pi-play' : 'pi pi-download'"
                  :label="serviceActionLabel(svc.state)"
                  :loading="isServiceBusy(svc)"
                  :disabled="isServiceBusy(svc)"
                  @click="ensureService(svc)"
                />
                <i v-else class="pi pi-check-circle wizard-ready-icon" aria-hidden="true" />
              </li>

              <li v-if="form.domain_name.trim()">
                <div class="wizard-readiness-name">
                  <span
                    class="server-form-state-dot"
                    :class="hostsReady ? 'is-running' : 'is-not_created'"
                    aria-hidden="true"
                  />
                  <strong>{{ t('wizard.hosts_entry_label', { domain: form.domain_name.trim() }) }}</strong>
                  <Tag
                    :value="
                      domainWildcardPattern
                        ? t('wizard.hosts_wildcard', { pattern: domainWildcardPattern })
                        : hostsReady
                          ? t('wizard.hosts_synced')
                          : stateLabel('stopped')
                    "
                    :severity="hostsReady ? 'success' : 'warn'"
                    rounded
                  />
                </div>
                <Button
                  v-if="!hostsReady"
                  type="button"
                  size="small"
                  severity="secondary"
                  outlined
                  icon="pi pi-shield"
                  :label="t('wizard.hosts_write_btn')"
                  :loading="isPending('hosts')"
                  :disabled="isPending('hosts')"
                  @click="syncDomainHosts"
                />
                <i v-else class="pi pi-check-circle wizard-ready-icon" aria-hidden="true" />
              </li>
            </ul>
          </template>
        </Card>

        <!-- Next Step: Framework source download (inline progress job + optional manual Terminal) -->
        <Card v-if="!cleanupSummary && result.scaffold_command && result.status === 'success'" class="wizard-card wizard-scaffold-card">
          <template #title>
            <div class="wizard-summary-head">
              <span class="wizard-card-title">
                <i class="pi pi-cloud-download" aria-hidden="true" />
                {{ t('wizard.next_terminal_title') }}
              </span>
              <Tag
                :value="
                  scaffoldJob?.status === 'done'
                    ? t('wizard.scaffold_phase_done')
                    : scaffoldJob?.status === 'failed'
                      ? t('wizard.scaffold_phase_failed')
                      : scaffoldRunning
                        ? t('wizard.scaffold_running')
                        : t('wizard.network_tag')
                "
                :severity="
                  scaffoldJob?.status === 'done'
                    ? 'success'
                    : scaffoldJob?.status === 'failed'
                      ? 'danger'
                      : scaffoldRunning
                        ? 'info'
                        : 'warn'
                "
                rounded
              />
            </div>
          </template>
          <template #content>
            <Message v-if="!phpReady && phpRequirement && !scaffoldJob" severity="warn" :closable="false" class="wizard-php-gate-msg">
              <div class="wizard-php-gate-row">
                <span>{{ t('wizard.terminal_needs_php', { php: selectedPhpLabel }) }}</span>
                <Button
                  type="button"
                  size="small"
                  :icon="phpRequirement.state === 'stopped' ? 'pi pi-play' : 'pi pi-download'"
                  :label="`${serviceActionLabel(phpRequirement.state)} ${selectedPhpLabel}`"
                  :loading="isServiceBusy(phpRequirement)"
                  :disabled="isServiceBusy(phpRequirement)"
                  @click="ensureService(phpRequirement)"
                />
              </div>
            </Message>

            <!-- Live background progress panel (like container install) -->
            <div v-if="scaffoldJob" class="wizard-scaffold-progress" :class="`is-${scaffoldJob.status}`">
              <div class="wizard-scaffold-progress-head">
                <span class="wizard-scaffold-phase">
                  <ProgressSpinner v-if="scaffoldRunning" class="wizard-inline-spinner" stroke-width="6" />
                  <i
                    v-else
                    :class="['pi', scaffoldJob.status === 'done' ? 'pi-check-circle is-ok' : 'pi-times-circle is-err']"
                    aria-hidden="true"
                  />
                  <strong>{{ t(`wizard.scaffold_phase_${scaffoldProgress.phase}`) }}</strong>
                </span>
                <span class="wizard-scaffold-meta">
                  <span v-if="!scaffoldProgress.indeterminate">{{ scaffoldProgress.percent }}%</span>
                  <span v-if="scaffoldElapsed" class="is-mono">{{ scaffoldElapsed }}</span>
                </span>
              </div>

              <ProgressBar
                :value="scaffoldProgress.percent"
                :mode="scaffoldProgress.indeterminate ? 'indeterminate' : 'determinate'"
                :show-value="false"
                class="wizard-scaffold-bar"
              />

              <pre ref="scaffoldLogEl" class="wizard-scaffold-log" v-html="scaffoldLogHtml" />

              <div v-if="scaffoldJob.status === 'failed'" class="wizard-scaffold-retry">
                <Button
                  type="button"
                  size="small"
                  icon="pi pi-refresh"
                  :label="t('wizard.scaffold_retry')"
                  :loading="autoScaffolding"
                  @click="autoRunScaffold"
                />
              </div>
            </div>

            <div v-else class="wizard-scaffold-cta">
              <p class="wizard-scaffold-hint">{{ t('wizard.next_terminal_hint') }}</p>
              <Button
                v-if="result.site_key"
                type="button"
                icon="pi pi-bolt"
                :label="autoScaffolding ? t('wizard.auto_run_starting_php', { php: selectedPhpLabel }) : t('wizard.auto_run_scaffold')"
                :loading="autoScaffolding"
                :disabled="autoScaffolding"
                @click="autoRunScaffold"
              />
            </div>

            <details class="wizard-manual-details">
              <summary>{{ t('wizard.scaffold_show_cmd') }}</summary>
              <div class="wizard-cmd-row">
                <code>{{ result.scaffold_command }}</code>
                <div class="wizard-cmd-actions">
                  <Button
                    type="button"
                    size="small"
                    severity="secondary"
                    outlined
                    icon="pi pi-copy"
                    :label="t('tunnel.copy')"
                    @click="copyText(result.scaffold_command)"
                  />
                  <Button
                    v-if="result.site_key"
                    type="button"
                    size="small"
                    severity="secondary"
                    outlined
                    icon="pi pi-desktop"
                    :label="t('palette.terminal')"
                    :disabled="!phpReady || autoScaffolding || scaffoldRunning"
                    :title="phpReady ? '' : t('wizard.terminal_needs_php', { php: selectedPhpLabel })"
                    @click="openSiteTerminal()"
                  />
                </div>
              </div>
            </details>
          </template>
        </Card>

        <Card v-if="!cleanupSummary" class="wizard-card">
          <template #title>
            <span class="wizard-card-title">
              <i class="pi pi-check-square" aria-hidden="true" />
              {{ t('wizard.execution_steps') }}
            </span>
          </template>
          <template #content>
            <ol class="wizard-timeline-list">
              <li v-for="(item, idx) in result.steps" :key="item.id">
                <Badge :value="idx + 1" :severity="stepSeverity(item.status)" />
                <div class="wizard-timeline-body">
                  <div class="wizard-timeline-head">
                    <strong>{{ t(`wizard.step_label.${item.id}`) }}</strong>
                    <Tag :value="t(`wizard.result_status.${item.status}`)" :severity="stepSeverity(item.status)" rounded />
                  </div>
                  <code class="wizard-timeline-target">{{ item.target }}</code>
                  <small v-if="item.detail && item.status === 'failed'" class="p-error">{{ item.detail }}</small>
                </div>
              </li>
            </ol>
          </template>
        </Card>

        <div class="wizard-footer-actions is-split">
          <Button type="button" severity="secondary" outlined icon="pi pi-plus" :label="t('wizard.new_project')" @click="resetWizard" />
          <div class="wizard-footer-right">
            <Button
              v-if="hasCreatedResources && !cleanupSummary"
              type="button"
              severity="danger"
              outlined
              icon="pi pi-trash"
              :label="t('wizard.cleanup')"
              :loading="cleaning"
              :disabled="cleaning || scaffoldRunning || autoScaffolding"
              @click="cleanupResources"
            />
            <Button type="button" icon="pi pi-home" :label="t('nav.home')" @click="router.push('/')" />
          </div>
        </div>
      </template>
    </div>
  </section>
</template>
