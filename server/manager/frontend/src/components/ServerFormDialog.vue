<script setup>
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import SelectButton from 'primevue/selectbutton'
import Tag from 'primevue/tag'
import ToggleSwitch from 'primevue/toggleswitch'
import DomainNameCombobox from './DomainNameCombobox.vue'
import { useManager } from '../composables/useManager'
import { apiGet } from '../api'
import {
  CREATE_COMMANDS,
  FRAMEWORK_PRESETS,
  SOURCE_PREFIX,
  buildDocRoot,
  buildProjectDir,
  buildServerPath,
  detectFramework,
  hostPathFor,
  joinServerPath,
  splitServerPath,
} from '../lib/frameworkPaths'
import { LOCAL_TLDS } from '../lib/localDomain'

const { t } = useI18n()
const router = useRouter()
const {
  busy,
  modalOpen,
  editingKey,
  fieldErrors,
  data,
  form,
  versionLabel,
  openAddModal,
  closeModal,
  startEdit,
  saveServer,
  showToast,
  isPending,
  phpServiceState,
  phpAction,
  stateLabel,
  readinessKey,
} = useManager()

const frameworkId = ref('laravel')
const pathTouched = ref(false)
const projectDir = ref('')
const docRoot = ref('public')
const appNameTouched = ref(false)
const frameworkTouched = ref(false)
const phpPicked = ref(false)
const detected = ref(null)
const advancedOpen = ref(false)

/** Add-mode code origin: 'existing' | 'create' | 'git'. */
const sourceMode = ref('existing')
const sourceModeTouched = ref(false)
const gitUrl = ref('')
const gitBranch = ref('')

/** Selected SSL upload filenames for clean UI display. */
const sslCertFileName = ref('')
const sslKeyFileName = ref('')
const sslCertInput = ref(null)
const sslKeyInput = ref(null)

const GIT_URL = /^(https?:\/\/|ssh:\/\/|git@[\w.-]+:)\S+$/
const ADVANCED_FIELDS = ['app_name', 'server_path', 'ssl_certificate', 'ssl_private_key']
const shellQuote = (value) => `'${value.replace(/'/g, `'\\''`)}'`

const sourcePrefix = computed(() => SOURCE_PREFIX)

const webServerOptions = [
  { label: 'Nginx', value: 'nginx' },
  { label: 'Apache', value: 'apache' },
]

const phpVersionNumber = (id) => String(id).replace(/^php-/, '')

function newestRunningPhp() {
  return Object.keys(data.php_versions || {})
    .filter((id) => phpServiceState(id) === 'running')
    .sort((x, y) => phpVersionNumber(y).localeCompare(phpVersionNumber(x), undefined, { numeric: true }))[0]
}

const phpOptions = computed(() =>
  Object.entries(data.php_versions || {}).map(([id, cfg]) => {
    const state = phpServiceState(id)
    return {
      label: versionLabel(cfg),
      value: id,
      state,
      stateText: stateLabel(state),
    }
  }),
)

const selectedPhpOption = computed(
  () => phpOptions.value.find((item) => item.value === form.php_version) || null,
)

const frameworkOptions = computed(() =>
  FRAMEWORK_PRESETS.map((item) => ({
    label: t(`form.framework_${item.id}`),
    value: item.id,
  })),
)

const frameworkShortLabel = computed(() => {
  const full = t(`form.framework_${frameworkId.value}`)
  return full.replace(/\s*\([^)]*\)\s*$/, '').trim() || full
})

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
  return hostPathFor(container, sourcePrefix.value, data.source_dir) || '—'
})

const hostProjectFolder = computed(() => {
  const base = String(projectDir.value || buildProjectDir(sourcePrefix.value, form.app_name) || '')
  return base.replace(/^\/var\/www\//, '') || '—'
})

const normalizedDomain = computed(() => String(form.domain_name || '').trim().toLowerCase())

/** Show one-click suffix chips (.test, .local) when the user typed a bare name without a dot. */
const quickSuffixes = computed(() => {
  const raw = normalizedDomain.value
  if (!raw || raw.includes('.') || /\s/.test(raw)) return []
  return LOCAL_TLDS.map((tld) => ({ tld, full: `${raw}${tld}` }))
})

function applyQuickSuffix(fullDomain) {
  form.domain_name = fullDomain
}

const previewUrl = computed(() => {
  const scheme = form.ssl_enabled ? 'https://' : 'http://'
  const host = normalizedDomain.value || t('form.server_domain_placeholder')
  return `${scheme}${host}`
})

const detectedMarker = computed(() => (!frameworkTouched.value && detected.value?.marker) || '')

const folderExists = computed(() => detected.value?.exists === true)
const hasCreateCommand = computed(() => Boolean(CREATE_COMMANDS[frameworkId.value]))
const canScaffold = computed(() => !editingKey.value && !folderExists.value && hasCreateCommand.value)
const canCloneGit = computed(() => !editingKey.value && !folderExists.value)
const selectedPhpRunning = computed(() => phpServiceState(form.php_version) === 'running')

const sourceOptions = computed(() => [
  {
    id: 'existing',
    icon: 'pi-folder-open',
    title: t('form.source_existing_title'),
    desc: folderExists.value
      ? t('form.source_existing_found', { path: hostProjectFolder.value })
      : t('form.source_existing_new'),
    disabled: false,
  },
  {
    id: 'create',
    icon: 'pi-bolt',
    title: t('form.source_create_title'),
    desc: folderExists.value
      ? t('form.source_create_unavailable_exists')
      : !hasCreateCommand.value
        ? t('form.source_create_unavailable_framework')
        : t('form.source_create_desc', { framework: frameworkShortLabel.value }),
    disabled: !canScaffold.value,
  },
  {
    id: 'git',
    icon: 'pi-download',
    title: t('form.source_git_title'),
    desc: folderExists.value
      ? t('form.source_git_unavailable_exists')
      : t('form.source_git_desc'),
    disabled: !canCloneGit.value,
  },
])

const httpsDescription = computed(() => {
  if (!form.ssl_enabled) return t('form.https_off_desc')
  if (form.ssl_certificate || form.ssl_private_key) return t('form.https_custom_desc')
  return t('form.https_local_desc')
})

const advancedSummary = computed(() => {
  const parts = []
  if (form.app_name) parts.push(form.app_name)
  if (hostExample.value && hostExample.value !== '—') parts.push(hostExample.value)
  if (form.ssl_enabled) {
    parts.push(form.ssl_certificate || form.ssl_private_key ? t('ssl.badge_uploaded') : t('ssl.badge_generated'))
  }
  return parts.join(' • ')
})

const submitLabel = computed(() => {
  if (isPending('save')) return t('action.working')
  if (editingKey.value) return t('form.save')
  if (sourceMode.value === 'create' && canScaffold.value) return t('form.add_and_create')
  if (sourceMode.value === 'git' && canCloneGit.value) return t('form.add_and_clone')
  return t('form.add')
})

const submitIcon = computed(() => {
  if (editingKey.value) return 'pi pi-check'
  if (sourceMode.value === 'create' && canScaffold.value) return 'pi pi-bolt'
  if (sourceMode.value === 'git' && canCloneGit.value) return 'pi pi-download'
  return 'pi pi-plus'
})

function domainToAppName(domain) {
  return String(domain || '')
    .trim()
    .toLowerCase()
    .split('.')[0]
    .replace(/[^a-z0-9_-]+/g, '-')
    .replace(/^[-_]+/, '')
    .slice(0, 64)
}

function syncAppNameFromDomain() {
  appNameTouched.value = false
  form.app_name = domainToAppName(form.domain_name)
}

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
  if (frameworkId.value === 'custom') {
    advancedOpen.value = true
  }
  applyFrameworkPath({ force: true })
  reconcileSourceMode()
}

function onPathPartsInput() {
  pathTouched.value = true
  frameworkId.value = 'custom'
  syncServerPathFromParts()
}

function resetPathToPreset() {
  if (frameworkId.value === 'custom') frameworkId.value = 'laravel'
  pathTouched.value = false
  applyFrameworkPath({ force: true })
}

function selectSourceMode(id) {
  const option = sourceOptions.value.find((item) => item.id === id)
  if (!option || option.disabled) return
  sourceMode.value = id
  sourceModeTouched.value = true
  if (id !== 'git' && fieldErrors.value.git_url) {
    const next = { ...fieldErrors.value }
    delete next.git_url
    fieldErrors.value = next
  }
}

function reconcileSourceMode() {
  if (editingKey.value) return
  if (sourceMode.value === 'create' && !canScaffold.value) {
    sourceMode.value = 'existing'
  }
  if (sourceMode.value === 'git' && !canCloneGit.value) {
    sourceMode.value = 'existing'
  }
  if (!sourceModeTouched.value) {
    if (folderExists.value) {
      sourceMode.value = 'existing'
    } else if (hasCreateCommand.value && selectedPhpRunning.value) {
      sourceMode.value = 'create'
    } else {
      sourceMode.value = 'existing'
    }
  }
}

function openAdd() {
  frameworkId.value = 'laravel'
  pathTouched.value = false
  sourceModeTouched.value = false
  detected.value = null
  openAddModal()
  form.php_version = newestRunningPhp() || form.php_version
  applyFrameworkPath({ force: true })
  sourceMode.value = hasCreateCommand.value && selectedPhpRunning.value ? 'create' : 'existing'
}

function openEdit(key) {
  startEdit(key)
  frameworkId.value = detectFramework(form.server_path, sourcePrefix.value)
  // A saved path is the user's choice: renaming the app must not move it to /var/www/source/<app name>.
  pathTouched.value = true
  const parts = splitServerPath(form.server_path)
  projectDir.value = parts.projectDir
  docRoot.value = parts.docRoot
  advancedOpen.value = true
}

defineExpose({ openAdd, openEdit })

watch(modalOpen, (open) => {
  if (!open) {
    frameworkId.value = 'laravel'
    pathTouched.value = false
    projectDir.value = ''
    docRoot.value = 'public'
    gitUrl.value = ''
    gitBranch.value = ''
    sourceMode.value = 'existing'
    sourceModeTouched.value = false
    advancedOpen.value = false
    appNameTouched.value = false
    frameworkTouched.value = false
    phpPicked.value = false
    detected.value = null
    sslCertFileName.value = ''
    sslKeyFileName.value = ''
  }
})

watch(
  [() => form.app_name, () => form.php_version, frameworkId],
  () => {
    if (!modalOpen.value) return
    applyFrameworkPath()
    reconcileSourceMode()
  },
)

watch(
  () => form.domain_name,
  (domain) => {
    if (!modalOpen.value || editingKey.value || appNameTouched.value) return
    form.app_name = domainToAppName(domain)
  },
)

let detectTimer = 0
watch(
  () => [modalOpen.value, form.app_name],
  ([open, name]) => {
    clearTimeout(detectTimer)
    if (!open || editingKey.value) return
    if (!String(name || '').trim()) {
      detected.value = null
      reconcileSourceMode()
      return
    }
    detectTimer = setTimeout(async () => {
      try {
        const result = await apiGet(`/api/sources/detect?folder=${encodeURIComponent(name)}`)
        if (form.app_name !== name) return
        detected.value = result
        if (result.framework && !frameworkTouched.value && result.framework !== frameworkId.value) {
          frameworkId.value = result.framework
          onFrameworkChange()
        } else {
          reconcileSourceMode()
        }
      } catch {
        detected.value = null
      }
    }, 250)
  },
)

// Env file of a shared source (scripts/php/env-prepend.php); '' is the default .env.
const envInfo = ref(null)
let envInfoTimer = 0
watch(
  () => [modalOpen.value, form.server_path, form.php_version],
  ([open, path, version]) => {
    clearTimeout(envInfoTimer)
    if (!open) {
      envInfo.value = null
      return
    }
    envInfoTimer = setTimeout(async () => {
      try {
        const result = await apiGet(
          `/api/sources/env-files?path=${encodeURIComponent(path || '')}&php_version=${encodeURIComponent(version || '')}`,
        )
        if (form.server_path === path && form.php_version === version) envInfo.value = result.info
      } catch {
        envInfo.value = null
      }
    }, 400)
  },
  { immediate: true },
)

const envFileOptions = computed(() => {
  const names = (envInfo.value?.files || []).filter((name) => name !== '.env')
  if (form.env_file && !names.includes(form.env_file)) names.push(form.env_file)
  return [{ label: t('form.env_default'), value: '' }, ...names.map((name) => ({ label: name, value: name }))]
})

const envFileWarnings = computed(() => {
  const info = envInfo.value
  if (!info || !form.env_file) return []
  return [
    !info.files.includes(form.env_file) && t('form.env_file_missing'),
    info.config_cached && t('form.env_config_cached'),
    !info.has_dotenv && t('form.env_no_dotenv'),
    info.prepend_conflict && t('form.env_prepend_conflict'),
    info.restart_needed && t('form.env_restart_needed'),
  ].filter(Boolean)
})

watch(fieldErrors, (errors) => {
  if (ADVANCED_FIELDS.some((field) => errors?.[field])) {
    advancedOpen.value = true
  }
})

async function onSslFile(kind, event) {
  const file = event.target.files?.[0]
  const text = file ? await file.text() : ''
  if (kind === 'cert') {
    form.ssl_certificate = text
    sslCertFileName.value = file?.name || ''
  } else {
    form.ssl_private_key = text
    sslKeyFileName.value = file?.name || ''
  }
}

function clearSslFile(kind) {
  if (kind === 'cert') {
    form.ssl_certificate = ''
    sslCertFileName.value = ''
    if (sslCertInput.value) sslCertInput.value.value = ''
  } else {
    form.ssl_private_key = ''
    sslKeyFileName.value = ''
    if (sslKeyInput.value) sslKeyInput.value.value = ''
  }
}

function cloneCommand() {
  const branch = gitBranch.value.trim()
  return `git clone ${branch ? `--branch ${shellQuote(branch)} ` : ''}-- ${shellQuote(gitUrl.value.trim())} . && if [ -f composer.json ]; then composer install; fi`
}

async function waitForPhpContainer(service) {
  let state = phpServiceState(service)
  if (state === 'not_created' || state === 'error') {
    if (!(await phpAction(service, 'create'))) return false

    const createDeadline = Date.now() + 30_000
    while (Date.now() < createDeadline) {
      state = phpServiceState(service)
      if (state !== 'not_created' && state !== 'busy') break
      await new Promise((resolve) => setTimeout(resolve, 1000))
    }
    state = phpServiceState(service)
    if (state === 'running') return true
    if (state !== 'stopped') return false
  }

  if (state === 'stopped') {
    if (!(await phpAction(service, 'start'))) return false
  } else if (state !== 'running') {
    return false
  }

  const startDeadline = Date.now() + 120_000
  while (Date.now() < startDeadline) {
    if (phpServiceState(service) === 'running') return true
    await new Promise((resolve) => setTimeout(resolve, 1000))
  }
  return phpServiceState(service) === 'running'
}

async function onSubmit() {
  form.domain_name = String(form.domain_name || '').trim().toLowerCase()
  syncServerPathFromParts()

  const useGit = !editingKey.value && sourceMode.value === 'git'
  const url = useGit ? gitUrl.value.trim() : ''
  if (useGit && !url) {
    fieldErrors.value = { ...fieldErrors.value, git_url: t('form.git_url_required') }
    return
  }
  if (url && !GIT_URL.test(url)) {
    fieldErrors.value = { ...fieldErrors.value, git_url: t('git.invalid_url') }
    return
  }

  const run = url
    ? cloneCommand()
    : !editingKey.value && sourceMode.value === 'create' && canScaffold.value
      ? CREATE_COMMANDS[frameworkId.value]
      : ''

  const phpId = form.php_version
  const key = await saveServer(editingKey.value ? {} : { framework: frameworkId.value })
  if (!key || !run) return

  readinessKey.value = ''
  if (!(await waitForPhpContainer(phpId))) {
    readinessKey.value = key
    showToast('failure', t('git.php_not_running', { command: run }))
    return
  }

  router.push({ name: 'terminal', params: { serverKey: key }, query: { run } })
}
</script>

<template>
  <Dialog
    :visible="modalOpen"
    modal
    class="server-form-dialog"
    :header="editingKey ? t('form.edit_title') : t('form.add_title')"
    :closable="!busy"
    :dismissable-mask="!busy"
    :style="{ width: 'min(680px, 96vw)' }"
    @update:visible="(v) => { if (!v) closeModal() }"
  >
    <form class="home-modal-form server-form" @submit.prevent="onSubmit">
      <fieldset :disabled="busy" class="modal-fieldset server-form-body">
        <!-- 1. Domain Hero & Live Preview -->
        <div class="server-form-hero">
          <div class="server-form-hero-head">
            <label for="mgr-domain" class="site-form-question">{{ t('form.domain_question') }}</label>
            <div v-if="quickSuffixes.length" class="server-form-suffixes">
              <span class="server-form-suffix-label">{{ t('form.quick_suffix_hint') }}</span>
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
          <div class="site-form-domain">
            <DomainNameCombobox
              input-id="mgr-domain"
              v-model="form.domain_name"
              :invalid="!!fieldErrors.domain_name"
            />
          </div>
          <small v-if="fieldErrors.domain_name" class="p-error">{{ fieldErrors.domain_name }}</small>

          <div class="server-form-preview" :class="{ 'is-placeholder': !normalizedDomain }">
            <div class="server-form-preview-url">
              <i
                class="pi"
                :class="form.ssl_enabled ? 'pi-lock is-secure' : 'pi-globe'"
                aria-hidden="true"
              />
              <code>{{ previewUrl }}</code>
            </div>
            <div class="server-form-preview-meta">
              <span class="server-form-preview-chip">
                {{ form.web_server === 'apache' ? 'Apache' : 'Nginx' }}
                <i class="pi pi-arrow-right" aria-hidden="true" />
                {{ selectedPhpOption?.label || form.php_version }}
              </span>
              <span class="server-form-preview-chip is-path" :title="pathExample">
                <i class="pi pi-folder" aria-hidden="true" />
                <span>{{ hostExample }}</span>
              </span>
              <Tag
                v-if="!editingKey && detectedMarker"
                :value="t('form.preview_marker', { file: detectedMarker })"
                severity="success"
                rounded
              />
              <Tag
                v-else-if="!editingKey && folderExists"
                :value="t('form.preview_folder_exists')"
                severity="info"
                rounded
              />
              <Tag
                v-else-if="!editingKey && detected && !folderExists && form.app_name"
                :value="t('form.preview_folder_new')"
                severity="secondary"
                rounded
              />
            </div>
          </div>
        </div>

        <!-- 2. Runtime Stack -->
        <section class="server-form-section" data-tour="home-framework">
          <div class="server-form-section-head">
            <h3>
              <i class="pi pi-sliders-h" aria-hidden="true" />
              {{ t('form.section_stack') }}
            </h3>
          </div>

          <div class="server-form-stack-grid">
            <div class="server-form-field">
              <div class="server-form-field-label">
                <label for="mgr-framework">{{ t('form.framework') }}</label>
                <span v-if="detectedMarker" class="server-form-inline-badge">
                  {{ t('form.reason_marker', { file: detectedMarker }) }}
                </span>
              </div>
              <Select
                v-model="frameworkId"
                input-id="mgr-framework"
                :options="frameworkOptions"
                option-label="label"
                option-value="value"
                fluid
                @update:model-value="frameworkTouched = true; onFrameworkChange()"
              />
            </div>

            <div class="server-form-field">
              <div class="server-form-field-label">
                <label for="mgr-php">{{ t('form.php_version') }}</label>
                <span
                  v-if="selectedPhpOption && !phpPicked && form.php_version === newestRunningPhp()"
                  class="server-form-inline-badge"
                >
                  {{ t('form.reason_php_running') }}
                </span>
              </div>
              <Select
                v-model="form.php_version"
                input-id="mgr-php"
                :options="phpOptions"
                option-label="label"
                option-value="value"
                :invalid="!!fieldErrors.php_version"
                fluid
                @update:model-value="phpPicked = true"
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
              <small v-if="fieldErrors.php_version" class="p-error">{{ fieldErrors.php_version }}</small>
            </div>

            <div class="server-form-field">
              <label id="mgr-web-server-label">{{ t('form.web_server') }}</label>
              <SelectButton
                v-model="form.web_server"
                :options="webServerOptions"
                option-label="label"
                option-value="value"
                :allow-empty="false"
                aria-labelledby="mgr-web-server-label"
                class="server-form-web-select"
              />
              <small v-if="fieldErrors.web_server" class="p-error">{{ fieldErrors.web_server }}</small>
            </div>

            <div v-if="envFileOptions.length > 1" class="server-form-field">
              <label for="form-env-file">{{ t('form.env_file') }}</label>
              <Select
                v-model="form.env_file"
                input-id="form-env-file"
                :options="envFileOptions"
                option-label="label"
                option-value="value"
                fluid
              />
              <small v-for="warning in envFileWarnings" :key="warning" class="ssl-warn">{{ warning }}</small>
              <small v-if="fieldErrors.env_file" class="p-error">{{ fieldErrors.env_file }}</small>
            </div>

            <div class="server-form-field">
              <label for="form-ssl-enabled">HTTPS</label>
              <label
                for="form-ssl-enabled"
                class="server-form-ssl-card"
                :class="{ 'is-on': form.ssl_enabled }"
              >
                <span class="server-form-ssl-copy">
                  <strong>{{ form.ssl_enabled ? t('form.https_on') : t('form.https_off') }}</strong>
                  <small>{{ httpsDescription }}</small>
                </span>
                <ToggleSwitch v-model="form.ssl_enabled" input-id="form-ssl-enabled" />
              </label>
            </div>
          </div>
        </section>

        <!-- 3. Project Source (Add mode only) -->
        <section v-if="!editingKey" class="server-form-section">
          <div class="server-form-section-head">
            <h3>
              <i class="pi pi-code" aria-hidden="true" />
              {{ t('form.section_source') }}
            </h3>
          </div>

          <div class="server-form-source-grid" role="radiogroup" :aria-label="t('form.section_source')">
            <button
              v-for="opt in sourceOptions"
              :key="opt.id"
              type="button"
              role="radio"
              class="server-form-source-card"
              :class="{ 'is-active': sourceMode === opt.id, 'is-disabled': opt.disabled }"
              :aria-checked="sourceMode === opt.id ? 'true' : 'false'"
              :disabled="opt.disabled"
              @click="selectSourceMode(opt.id)"
            >
              <span class="server-form-source-head">
                <i class="pi" :class="opt.icon" aria-hidden="true" />
                <strong>{{ opt.title }}</strong>
              </span>
              <small>{{ opt.desc }}</small>
            </button>
          </div>

          <p
            v-if="(sourceMode === 'create' || sourceMode === 'git') && !selectedPhpRunning"
            class="server-form-info-note"
          >
            <i class="pi pi-info-circle" aria-hidden="true" />
            <span>{{ t('form.source_php_autostart') }}</span>
          </p>

          <div v-if="sourceMode === 'git'" class="server-form-git-box">
            <div class="server-form-git-grid">
              <div class="server-form-field">
                <label for="mgr-git-url">{{ t('form.git_repo_url') }}</label>
                <InputText
                  id="mgr-git-url"
                  v-model="gitUrl"
                  placeholder="https://github.com/user/repo.git"
                  autocomplete="off"
                  :invalid="!!fieldErrors.git_url"
                  fluid
                />
                <small v-if="fieldErrors.git_url" class="p-error">{{ fieldErrors.git_url }}</small>
              </div>
              <div class="server-form-field">
                <label for="mgr-git-branch">{{ t('git.branch') }}</label>
                <InputText
                  id="mgr-git-branch"
                  v-model="gitBranch"
                  :placeholder="t('git.branch_placeholder')"
                  autocomplete="off"
                  fluid
                />
              </div>
            </div>
            <p class="form-path-hint server-form-hint-compact">{{ t('git.hint') }}</p>
          </div>
        </section>

        <!-- 4. Advanced Settings (Collapsible) -->
        <section class="server-form-section server-form-advanced">
          <button
            type="button"
            class="server-form-advanced-toggle"
            :aria-expanded="advancedOpen ? 'true' : 'false'"
            aria-controls="mgr-advanced"
            @click="advancedOpen = !advancedOpen"
          >
            <span class="server-form-advanced-title">
              <i
                class="pi"
                :class="advancedOpen ? 'pi-chevron-down' : 'pi-chevron-right'"
                aria-hidden="true"
              />
              <span>{{ t('form.section_advanced') }}</span>
            </span>
            <span v-if="!advancedOpen && advancedSummary" class="server-form-advanced-summary">
              {{ advancedSummary }}
            </span>
          </button>

          <div v-show="advancedOpen" id="mgr-advanced" class="server-form-advanced-body">
            <div class="server-form-field">
              <div class="server-form-field-label">
                <label for="mgr-app-name">{{ t('form.app_name') }}</label>
                <button
                  v-if="appNameTouched && normalizedDomain && !editingKey"
                  type="button"
                  class="server-form-link-action"
                  @click="syncAppNameFromDomain"
                >
                  {{ t('form.sync_from_domain') }}
                </button>
              </div>
              <InputText
                id="mgr-app-name"
                v-model="form.app_name"
                :placeholder="t('form.app_placeholder')"
                :invalid="!!fieldErrors.app_name"
                required
                fluid
                @update:model-value="appNameTouched = true"
              />
              <small v-if="fieldErrors.app_name" class="p-error">{{ fieldErrors.app_name }}</small>
            </div>

            <div class="site-form-grid">
              <div class="server-form-field">
                <label for="mgr-project-dir">{{ t('form.project_dir') }}</label>
                <InputText
                  id="mgr-project-dir"
                  v-model="projectDir"
                  :placeholder="t('form.project_dir_placeholder')"
                  :invalid="!!fieldErrors.server_path"
                  autocomplete="off"
                  fluid
                  @update:model-value="onPathPartsInput"
                />
              </div>
              <div class="server-form-field">
                <div class="server-form-field-label">
                  <label for="mgr-doc-root">{{ t('form.doc_root') }}</label>
                  <button
                    v-if="pathTouched"
                    type="button"
                    class="server-form-link-action"
                    @click="resetPathToPreset"
                  >
                    {{ t('form.reset_path') }}
                  </button>
                </div>
                <InputText
                  id="mgr-doc-root"
                  v-model="docRoot"
                  :placeholder="t('form.doc_root_placeholder')"
                  :invalid="!!fieldErrors.server_path"
                  autocomplete="off"
                  fluid
                  @update:model-value="onPathPartsInput"
                />
              </div>
            </div>

            <p class="form-path-hint server-form-hint-compact">{{ frameworkHint }}</p>
            <small v-if="fieldErrors.server_path" class="p-error">{{ fieldErrors.server_path }}</small>

            <div class="form-path-guide server-form-path-guide" data-tour="home-path-guide">
              <div>
                <span class="form-path-guide-label">{{ t('form.path_in_container') }}</span>
                <code>{{ pathExample }}</code>
              </div>
              <div>
                <span class="form-path-guide-label">{{ t('form.path_on_host') }}</span>
                <code>{{ hostExample }}</code>
              </div>
            </div>

            <div v-if="form.ssl_enabled" class="server-form-ssl-uploads">
              <p class="server-form-subheading">{{ t('form.section_ssl_custom') }}</p>
              <div class="site-form-grid">
                <div class="server-form-field">
                  <label>{{ t('form.ssl_cert') }}</label>
                  <input
                    ref="sslCertInput"
                    type="file"
                    hidden
                    accept=".crt,.pem,.cer,application/x-pem-file,application/x-x509-ca-cert"
                    @change="onSslFile('cert', $event)"
                  />
                  <div class="server-form-file-picker" :class="{ 'is-invalid': !!fieldErrors.ssl_certificate }">
                    <Button
                      type="button"
                      size="small"
                      severity="secondary"
                      outlined
                      icon="pi pi-upload"
                      :label="t('form.ssl_choose_file')"
                      @click="sslCertInput?.click()"
                    />
                    <span class="server-form-file-name" :title="sslCertFileName">
                      {{ sslCertFileName || '—' }}
                    </span>
                    <Button
                      v-if="sslCertFileName"
                      type="button"
                      text
                      rounded
                      size="small"
                      severity="secondary"
                      icon="pi pi-times"
                      :aria-label="t('form.ssl_clear_file')"
                      @click="clearSslFile('cert')"
                    />
                  </div>
                  <small v-if="fieldErrors.ssl_certificate" class="p-error">{{ fieldErrors.ssl_certificate }}</small>
                </div>

                <div class="server-form-field">
                  <label>{{ t('form.ssl_key') }}</label>
                  <input
                    ref="sslKeyInput"
                    type="file"
                    hidden
                    accept=".key,.pem,application/x-pem-file"
                    @change="onSslFile('key', $event)"
                  />
                  <div class="server-form-file-picker" :class="{ 'is-invalid': !!fieldErrors.ssl_private_key }">
                    <Button
                      type="button"
                      size="small"
                      severity="secondary"
                      outlined
                      icon="pi pi-upload"
                      :label="t('form.ssl_choose_file')"
                      @click="sslKeyInput?.click()"
                    />
                    <span class="server-form-file-name" :title="sslKeyFileName">
                      {{ sslKeyFileName || '—' }}
                    </span>
                    <Button
                      v-if="sslKeyFileName"
                      type="button"
                      text
                      rounded
                      size="small"
                      severity="secondary"
                      icon="pi pi-times"
                      :aria-label="t('form.ssl_clear_file')"
                      @click="clearSslFile('key')"
                    />
                  </div>
                  <small v-if="fieldErrors.ssl_private_key" class="p-error">{{ fieldErrors.ssl_private_key }}</small>
                </div>
              </div>
              <p class="form-path-hint server-form-hint-compact">{{ t('form.ssl_upload_hint') }}</p>
            </div>
          </div>
        </section>
      </fieldset>

      <div class="form-actions server-form-footer">
        <Button
          type="button"
          severity="secondary"
          outlined
          :label="t('action.cancel')"
          :disabled="busy"
          @click="closeModal"
        />
        <Button
          type="submit"
          :icon="submitIcon"
          :label="submitLabel"
          :loading="isPending('save')"
          :disabled="busy"
        />
      </div>
    </form>
  </Dialog>
</template>
