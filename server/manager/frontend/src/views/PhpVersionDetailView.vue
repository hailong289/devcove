<script setup>
import { computed, defineAsyncComponent, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Checkbox from 'primevue/checkbox'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import InputNumber from 'primevue/inputnumber'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Select from 'primevue/select'
import Tab from 'primevue/tab'
import TabList from 'primevue/tablist'
import TabPanel from 'primevue/tabpanel'
import TabPanels from 'primevue/tabpanels'
import Tabs from 'primevue/tabs'
import Tag from 'primevue/tag'
import ToggleSwitch from 'primevue/toggleswitch'
import { apiGet, apiSend } from '../api'
import ContainerStatsBadge from '../components/ContainerStatsBadge.vue'
import PinButton from '../components/PinButton.vue'
import { useContainerStats } from '../composables/useContainerStats'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'

const MonacoEditor = defineAsyncComponent(() => import('../components/MonacoEditor.vue'))
const MonacoDiff = defineAsyncComponent(() => import('../components/MonacoDiff.vue'))

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const {
  showToast,
  translateApiError,
  phpAction,
  phpActionEnabled,
  phpServiceState,
  showCreateHint,
  isPending,
  loadBootstrap,
  data,
  waitForPullProgress,
  pullProgress,
} = useManager()

const service = computed(() => String(route.params.service || ''))
const loading = ref(true)
const pending = ref('')
const tab = ref('extensions')
const details = ref(null)
const iniDraft = ref('')
const xdebug = ref({ enabled: false, client_port: 9003, extension_installed: false })
const xdebugSaved = ref({ enabled: false, client_port: 9003 })
const customExt = ref('')

// Filters & expandable states
const extQuery = ref('')
const extFilter = ref('all')
const modulesExpanded = ref(false)
const modulesQuery = ref('')
const buildQuery = ref('')
const buildFilter = ref('all')

const label = computed(() => details.value?.target?.label || data.php_controllers?.targets?.[service.value]?.label || service.value)
const state = computed(() => details.value?.status?.state || phpServiceState(service.value))
const target = computed(() => details.value?.target || data.php_controllers?.targets?.[service.value] || {})
const availableExtensions = computed(() => details.value?.available?.extensions || [])
const datalistId = computed(() => `ext-suggestions-${service.value}`)

const versionOptions = computed(() =>
  Object.entries(data.php_controllers?.targets || {}).map(([id, cfg]) => ({
    value: id,
    label: cfg?.label || id,
    state: phpServiceState(id),
  })),
)

function switchVersion(nextService) {
  if (!nextService || nextService === service.value) return
  router.push({ name: 'php-version-detail', params: { service: nextService } })
}

const { stats: containerStats } = useContainerStats(
  computed(() => (target.value?.container ? [target.value.container] : [])),
)
const currentStats = computed(() =>
  target.value?.container ? containerStats.value?.[target.value.container] || null : null,
)

const linkedSites = computed(() => {
  const container = target.value?.container
  if (!container) return []
  return Object.values(data.servers || {})
    .filter((server) => server?.CONTAINER_PHP_VERSION === container)
    .map((server) => server.DOMAIN_NAME || server.APP_NAME)
    .filter(Boolean)
})

const loadedModules = computed(() =>
  [...(details.value?.modules?.modules || [])].sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' })),
)
const loadedCount = computed(() => loadedModules.value.length)
const filteredLoadedModules = computed(() => {
  const q = modulesQuery.value.trim().toLowerCase()
  if (!q) return loadedModules.value
  return loadedModules.value.filter((mod) => mod.toLowerCase().includes(q))
})
const loadedModulePreview = computed(() => {
  if (loadedModules.value.length <= 8) return loadedModules.value.join(', ')
  return `${loadedModules.value.slice(0, 8).join(', ')}…`
})

const savedExtensions = computed(() => details.value?.saved_extensions || [])
const savedAlertCount = computed(
  () => savedExtensions.value.filter((ext) => ext.state === 'failed' || ext.state === 'pending').length,
)

const buildExtInfo = computed(() => details.value?.build_extensions || null)
const buildExtDraft = ref([])
const buildPreviewOpen = ref(false)
const buildPreview = ref(null)
const buildPreviewLoading = ref(false)
const buildSaving = ref(false)

watch(
  () => details.value?.build_extensions?.extensions,
  (list) => {
    buildExtDraft.value = Array.isArray(list) ? [...list] : []
  },
  { immediate: true },
)

const buildExtDirty = computed(() => {
  const saved = [...(buildExtInfo.value?.extensions || [])].sort().join(',')
  const draft = [...buildExtDraft.value].sort().join(',')
  return saved !== draft
})

const buildExtSet = computed(() => new Set(buildExtInfo.value?.extensions || []))

const buildCatalogFiltered = computed(() => {
  const catalog = buildExtInfo.value?.catalog || []
  const q = buildQuery.value.trim().toLowerCase()
  return catalog.filter((item) => {
    if (q && !item.name.toLowerCase().includes(q)) return false
    if (buildFilter.value === 'selected') return buildExtDraft.value.includes(item.name)
    if (buildFilter.value === 'builtin') return item.type === 'builtin'
    if (buildFilter.value === 'pecl') return item.type === 'pecl'
    return true
  })
})

function resetBuildDraft() {
  buildExtDraft.value = [...(buildExtInfo.value?.extensions || [])]
}

function toggleBuildExt(name, checked) {
  const next = new Set(buildExtDraft.value)
  if (checked) next.add(name)
  else next.delete(name)
  buildExtDraft.value = [...next]
}

async function previewBuildConfig() {
  buildPreviewLoading.value = true
  try {
    const res = await apiSend('POST', `/api/php-controllers/${service.value}/build-extensions/preview`, {
      extensions: buildExtDraft.value,
    })
    buildPreview.value = res.preview
    buildPreviewOpen.value = true
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    buildPreviewLoading.value = false
  }
}

async function saveBuildConfig() {
  buildSaving.value = true
  try {
    const res = await apiSend('PUT', `/api/php-controllers/${service.value}/build-extensions`, {
      extensions: buildExtDraft.value,
    })
    if (res.details) details.value = res.details
    buildPreviewOpen.value = false
    showToast('success', t(res.message_key || 'php_controller.build_ext_saved', res.message_parameters || {}))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    buildSaving.value = false
  }
}

async function rebuildAfterBuildConfig() {
  const confirmed = await confirmDialog(
    t('php_controller.build_ext_rebuild_confirm', { service: label.value }),
    {
      acceptLabel: t('php_controller.build_ext_rebuild'),
      rejectLabel: t('action.cancel'),
      acceptSeverity: 'warn',
    },
  )
  if (!confirmed) return
  await phpAction(service.value, 'recreate')
}

// Runtime extensions filtering
const allExtensions = computed(() => details.value?.extensions || [])
const extCounts = computed(() => {
  let loaded = 0
  let available = 0
  let ini = 0
  for (const ext of allExtensions.value) {
    if (ext.status === 'loaded') loaded++
    if (ext.status === 'available_to_install') available++
    if (ext.ini === 'active' || ext.ini === 'commented') ini++
  }
  return { all: allExtensions.value.length, loaded, available, ini }
})

const filteredExtensions = computed(() => {
  const q = extQuery.value.trim().toLowerCase()
  return allExtensions.value.filter((ext) => {
    if (q && !ext.name.toLowerCase().includes(q)) return false
    if (extFilter.value === 'loaded') return ext.status === 'loaded'
    if (extFilter.value === 'available') return ext.status === 'available_to_install'
    if (extFilter.value === 'ini') return ext.ini === 'active' || ext.ini === 'commented'
    return true
  })
})

function clearExtFilter() {
  extQuery.value = ''
  extFilter.value = 'all'
}

// php.ini state & parsed highlights
const iniDirty = computed(() => iniDraft.value !== (details.value?.ini?.content || ''))

function revertIni() {
  iniDraft.value = details.value?.ini?.content || ''
}

const iniHighlights = computed(() => {
  const keys = ['memory_limit', 'upload_max_filesize', 'post_max_size', 'max_execution_time']
  const found = {}
  for (const line of String(iniDraft.value || '').split(/\r?\n/)) {
    const trimmed = line.trim()
    if (!trimmed || trimmed.startsWith(';') || trimmed.startsWith('#')) continue
    const match = trimmed.match(/^([a-z0-9_.-]+)\s*=\s*(.+)$/i)
    if (!match) continue
    const k = match[1].toLowerCase()
    if (keys.includes(k)) {
      found[k] = match[2].trim().replace(/^["']|["']$/g, '')
    }
  }
  return keys.filter((k) => found[k] !== undefined).map((k) => ({ key: k, value: found[k] }))
})

// Xdebug state
const xdebugDirty = computed(
  () =>
    xdebug.value.enabled !== xdebugSaved.value.enabled ||
    Number(xdebug.value.client_port || 9003) !== Number(xdebugSaved.value.client_port || 9003),
)

const xdebugStateText = computed(() => {
  if (!xdebug.value.extension_installed) return t('xdebug.status_not_installed')
  return xdebug.value.enabled ? `${t('xdebug.status_enabled')} :${xdebug.value.client_port}` : t('xdebug.status_disabled')
})

const xdebugSeverity = computed(() => {
  if (!xdebug.value.extension_installed) return 'secondary'
  return xdebug.value.enabled ? 'success' : 'warn'
})

function statusLabel(status) {
  return t(`php_controller.ext_status_${status}`)
}

function extSeverity(status) {
  if (status === 'loaded' || status === 'enabled_in_ini') return 'success'
  if (status === 'available_to_install') return 'info'
  if (status === 'disabled_in_ini') return 'warn'
  return 'secondary'
}

function savedSeverity(value) {
  if (value === 'loaded') return 'success'
  if (value === 'pending') return 'warn'
  if (value === 'failed') return 'danger'
  return 'secondary'
}

function rowPending(name) {
  return pending.value === `install:${name}` || pending.value === `uninstall:${name}`
}

function normalizeExtName(value) {
  return String(value || '')
    .trim()
    .toLowerCase()
    .replace(/\.so$/i, '')
}

async function installCustomExt() {
  const name = normalizeExtName(customExt.value)
  if (!/^[a-z][a-z0-9_]*$/.test(name)) {
    showToast('failure', t('php_controller.invalid_extension'))
    return
  }
  await extAction(name, 'install')
  customExt.value = ''
}

async function load({ silent = false } = {}) {
  if (!silent) loading.value = true
  try {
    const [result, xdebugResult] = await Promise.all([
      apiGet(`/api/php-controllers/${service.value}/details`),
      apiGet(`/api/php-controllers/${service.value}/xdebug`).catch(() => null),
    ])
    const next = result.php_details
    const previousIni = details.value?.ini?.content || ''
    details.value = next
    if (!silent || iniDraft.value === previousIni) {
      iniDraft.value = next?.ini?.content || ''
    }
    if (xdebugResult) {
      const nextXd = {
        enabled: !!xdebugResult.enabled,
        client_port: Number(xdebugResult.client_port) || 9003,
        extension_installed: !!xdebugResult.extension_installed,
      }
      xdebug.value = nextXd
      xdebugSaved.value = { enabled: nextXd.enabled, client_port: nextXd.client_port }
    }
  } catch (error) {
    if (!silent) showToast('failure', translateApiError(error))
  } finally {
    if (!silent) loading.value = false
  }
}

async function saveXdebug() {
  pending.value = 'xdebug'
  try {
    const result = await apiSend('PUT', `/api/php-controllers/${service.value}/xdebug`, {
      enabled: xdebug.value.enabled,
      client_port: Number(xdebug.value.client_port) || 9003,
    })
    const nextXd = {
      enabled: !!result.enabled,
      client_port: Number(result.client_port) || 9003,
      extension_installed: !!result.extension_installed,
    }
    xdebug.value = nextXd
    xdebugSaved.value = { enabled: nextXd.enabled, client_port: nextXd.client_port }
    if (result.reload === 'failed') showToast('failure', t('xdebug.reload_failed'))
    else showToast('success', t('xdebug.title'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

// Extensions with an extension= line in php.ini can be switched there; PHP-FPM picks it up on restart.
const toggleableExts = computed(() =>
  (details.value?.extensions || []).filter((ext) => ext.ini === 'active' || ext.ini === 'commented'),
)
const iniToggled = ref(false)

async function toggleExtension(ext) {
  const on = ext.ini === 'active'
  pending.value = `toggle:${ext.name}`
  try {
    const result = await apiSend(
      'POST',
      `/api/php-controllers/${service.value}/extensions/${ext.name}/${on ? 'disable' : 'enable'}`,
      {},
    )
    const previousIni = details.value?.ini?.content || ''
    details.value = result.php_details
    if (iniDraft.value === previousIni) iniDraft.value = result.php_details?.ini?.content || ''
    iniToggled.value = true
    showToast('success', t(result.message_key))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

async function restartAfterToggle() {
  await phpAction(service.value, 'restart')
  iniToggled.value = false
}

async function saveIni() {
  pending.value = 'ini'
  try {
    const result = await apiSend('PUT', `/api/php-controllers/${service.value}/ini`, {
      content: iniDraft.value,
    })
    showToast('success', t(result.message_key || 'php_controller.ini_saved'))
    details.value = result.php_details
    if (
      await confirmDialog(t('php_controller.ini_restart_confirm'), {
        acceptLabel: t('action.ok'),
        rejectLabel: t('action.cancel'),
        acceptSeverity: 'primary',
      })
    ) {
      await phpAction(service.value, 'restart')
    }
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

async function extAction(name, action) {
  if (action === 'uninstall') {
    if (
      !(await confirmDialog(t('php_controller.ext_uninstall_confirm', { extension: name }), {
        acceptLabel: t('action.delete'),
        rejectLabel: t('action.cancel'),
        acceptSeverity: 'danger',
      }))
    ) {
      return
    }
  }
  pending.value = `${action}:${name}`
  const progressAction = action === 'uninstall' ? 'uninstall-ext' : 'install-ext'
  try {
    const path = `/api/php-controllers/${service.value}/extensions/${name}/${action}`
    const result = await apiSend('POST', path, {})
    if (result.php_controllers) data.php_controllers = result.php_controllers
    const versionLabel = data.php_controllers?.targets?.[service.value]?.label || service.value
    await waitForPullProgress({
      runtime: 'php',
      service: service.value,
      action: progressAction,
      label: versionLabel,
      extension: name,
    })
    await load({ silent: true })
    const finished = pullProgress.value
    if (!finished || finished.state === 'busy') return
    const stillInstalled =
      action === 'uninstall' &&
      ((details.value?.extensions || []).some(
        (ext) =>
          ext.name === name && ['loaded', 'enabled_in_ini', 'disabled_in_ini'].includes(ext.status),
      ) ||
        (details.value?.saved_extensions || []).some((ext) => ext.name === name))
    const failed = finished.state === 'error' || finished.failed || stillInstalled
    const key = failed
      ? action === 'uninstall'
        ? 'php_controller.extension_uninstall_failed'
        : 'php_controller.extension_install_failed'
      : action === 'uninstall'
        ? 'php_controller.extension_uninstalled'
        : 'php_controller.extension_installed'
    showToast(failed ? 'failure' : 'success', t(key, { extension: name }))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

async function runLifecycle(action) {
  await phpAction(service.value, action)
}

function openModulesInspector() {
  tab.value = 'extensions'
  modulesExpanded.value = true
}

function onKeydown(event) {
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
    if (tab.value === 'ini' && iniDirty.value && !pending.value && details.value?.ini?.readable) {
      event.preventDefault()
      saveIni()
    }
  }
}

watch(service, () => {
  tab.value = 'extensions'
  extQuery.value = ''
  extFilter.value = 'all'
  modulesExpanded.value = false
  modulesQuery.value = ''
  buildQuery.value = ''
  buildFilter.value = 'all'
  iniToggled.value = false
  load()
})

watch(
  () => data.php_controllers?.statuses?.[service.value],
  (status, previous) => {
    if (!status || !details.value) return
    if (previous?.state === 'busy' && status.state !== 'busy') load({ silent: true })
    details.value = {
      ...details.value,
      status: { ...(details.value.status || {}), ...status },
    }
  },
)

onMounted(async () => {
  window.addEventListener('keydown', onKeydown)
  await loadBootstrap()
  await load()
})

onUnmounted(() => {
  window.removeEventListener('keydown', onKeydown)
})
</script>

<template>
  <section class="panel php-detail-page" data-tour="php-detail-panel">
    <!-- Top Header -->
    <div class="panel-heading nginx-heading php-detail-topbar">
      <div class="php-detail-heading">
        <Button
          type="button"
          class="icon-back"
          icon="pi pi-arrow-left"
          severity="secondary"
          text
          rounded
          :aria-label="t('php_controller.back')"
          :title="t('php_controller.back')"
          @click="router.push({ name: 'php-versions' })"
        />
        <div class="php-detail-title-group">
          <h2>{{ t('php_controller.details_title', { version: label }) }}</h2>
          <Select
            v-if="versionOptions.length > 1"
            :model-value="service"
            :options="versionOptions"
            option-label="label"
            option-value="value"
            size="small"
            class="php-detail-switcher"
            :aria-label="t('php_controller.switch_version')"
            @update:model-value="switchVersion"
          >
            <template #option="{ option }">
              <span class="php-detail-switcher-opt">
                <span class="state-dot" :class="`is-${option.state}`" aria-hidden="true" />
                <span>{{ option.label }}</span>
              </span>
            </template>
          </Select>
        </div>
      </div>
      <div class="panel-heading-actions">
        <PinButton kind="php" :id="service" />
        <Button
          type="button"
          severity="secondary"
          outlined
          size="small"
          icon="pi pi-refresh"
          :label="t('php_controller.refresh')"
          :loading="loading && !!details"
          :disabled="loading || !!pending"
          @click="load"
        />
      </div>
    </div>

    <!-- Loading skeleton -->
    <div v-if="loading && !details" class="panel-body php-detail-loading">
      <div class="php-detail-skel-bar" />
      <div class="php-detail-skel-metrics">
        <div v-for="n in 4" :key="n" class="php-detail-skel-card" />
      </div>
      <div class="php-detail-skel-body" />
    </div>

    <template v-else-if="details">
      <!-- Hero Status & Action Bar -->
      <div class="panel-body php-detail-hero">
        <div class="php-detail-hero-main">
          <div class="php-detail-identity">
            <div class="php-detail-identity-top">
              <span class="state-word" :class="`is-${state}`">
                <span class="state-dot" aria-hidden="true" />{{ t(`php_controller.state_${state}`) }}
              </span>
              <code class="php-detail-container">{{ target.container }}</code>
              <Tag
                v-if="buildExtInfo?.variant"
                :value="buildExtInfo.variant"
                severity="secondary"
                rounded
                class="php-detail-variant-tag"
              />
            </div>
            <div class="php-detail-identity-meta">
              <code v-if="target.image" class="php-detail-image" :title="target.image">{{ target.image }}</code>
              <ContainerStatsBadge v-if="state === 'running' && currentStats" :stats="currentStats" />
            </div>
          </div>

          <div class="php-detail-actions-wrap" data-tour="php-detail-actions">
            <div class="php-detail-action-group">
              <Button
                v-if="showCreateHint(service, target)"
                type="button"
                size="small"
                icon="pi pi-download"
                :label="
                  isPending('php', { service, action: 'create' })
                    ? t('action.working')
                    : t('php_controller.create')
                "
                :loading="isPending('php', { service, action: 'create' })"
                :disabled="!phpActionEnabled(service, 'create') || !!pending"
                @click="runLifecycle('create')"
              />
              <Button
                type="button"
                size="small"
                icon="pi pi-play"
                :severity="state === 'stopped' ? 'primary' : 'secondary'"
                :outlined="state !== 'stopped'"
                :label="
                  isPending('php', { service, action: 'start' })
                    ? t('action.working')
                    : t('php_controller.start')
                "
                :loading="isPending('php', { service, action: 'start' })"
                :disabled="!phpActionEnabled(service, 'start') || !!pending"
                @click="runLifecycle('start')"
              />
              <Button
                type="button"
                size="small"
                icon="pi pi-stop"
                severity="secondary"
                outlined
                :label="
                  isPending('php', { service, action: 'stop' })
                    ? t('action.working')
                    : t('php_controller.stop')
                "
                :loading="isPending('php', { service, action: 'stop' })"
                :disabled="!phpActionEnabled(service, 'stop') || !!pending"
                @click="runLifecycle('stop')"
              />
              <Button
                type="button"
                size="small"
                icon="pi pi-refresh"
                severity="secondary"
                outlined
                :label="
                  isPending('php', { service, action: 'restart' })
                    ? t('action.working')
                    : t('php_controller.restart')
                "
                :loading="isPending('php', { service, action: 'restart' })"
                :disabled="!phpActionEnabled(service, 'restart') || !!pending"
                @click="runLifecycle('restart')"
              />
            </div>

            <span class="php-detail-action-sep" aria-hidden="true" />

            <div class="php-detail-action-group">
              <Button
                type="button"
                size="small"
                icon="pi pi-file"
                severity="secondary"
                outlined
                data-tour="php-logs-btn"
                :label="t('php_controller.view_logs')"
                :disabled="phpServiceState(service) === 'not_created'"
                @click="router.push({ name: 'php-version-logs', params: { service } })"
              />
              <Button
                type="button"
                size="small"
                icon="pi pi-code"
                severity="secondary"
                outlined
                data-tour="php-run"
                :label="t('php_controller.run')"
                @click="router.push({ name: 'php-version-run', params: { service } })"
              />
              <Button
                type="button"
                size="small"
                icon="pi pi-server"
                severity="secondary"
                outlined
                :label="t('php_controller.supervisor')"
                :disabled="!!pending"
                @click="router.push({ name: 'php-version-supervisor', params: { service } })"
              />
            </div>
          </div>
        </div>

        <!-- Outdated container config / image notice -->
        <Message
          v-if="(details.status?.config_outdated || details.status?.image_outdated) && state !== 'busy'"
          severity="warn"
          :closable="false"
        >
          <div class="php-detail-inline-msg">
            <span>
              {{
                details.status?.config_outdated
                  ? t('php_controller.config_outdated')
                  : t('php_controller.image_outdated')
              }}
            </span>
            <Button
              type="button"
              size="small"
              severity="warn"
              icon="pi pi-refresh"
              :label="
                isPending('php', { service, action: 'recreate' })
                  ? t('action.working')
                  : t('services.recreate')
              "
              :loading="isPending('php', { service, action: 'recreate' })"
              :disabled="!phpActionEnabled(service, 'recreate') || !!pending"
              @click="runLifecycle('recreate')"
            />
          </div>
        </Message>

        <!-- Compact Context Metrics Strip -->
        <div class="php-detail-metrics">
          <div class="php-detail-metric">
            <span class="php-detail-metric-label">
              <i class="pi pi-globe" aria-hidden="true" />
              {{ t('php_controller.metric_sites') }}
            </span>
            <div class="php-detail-metric-val">
              <strong>{{ linkedSites.length }}</strong>
              <span
                v-if="linkedSites.length"
                class="php-detail-metric-sub"
                :title="linkedSites.join(', ')"
              >
                {{ linkedSites.slice(0, 2).join(', ') }}<template v-if="linkedSites.length > 2"> +{{ linkedSites.length - 2 }}</template>
              </span>
              <span v-else class="php-detail-metric-sub">{{ t('php_controller.no_sites') }}</span>
            </div>
          </div>

          <button type="button" class="php-detail-metric is-clickable" @click="openModulesInspector">
            <span class="php-detail-metric-label">
              <i class="pi pi-box" aria-hidden="true" />
              {{ t('php_controller.metric_modules') }}
            </span>
            <div class="php-detail-metric-val">
              <strong>{{ loadedCount }}</strong>
              <span class="php-detail-metric-sub">
                {{ loadedCount ? t('php_controller.modules_show_all') : '—' }}
              </span>
            </div>
          </button>

          <button
            v-if="buildExtInfo?.available"
            type="button"
            class="php-detail-metric is-clickable"
            @click="tab = 'build'"
          >
            <span class="php-detail-metric-label">
              <i class="pi pi-wrench" aria-hidden="true" />
              {{ t('php_controller.metric_build') }}
            </span>
            <div class="php-detail-metric-val">
              <strong>{{ (buildExtInfo.extensions || []).length }}</strong>
              <Tag
                v-if="buildExtDirty"
                :value="t('php_controller.build_ext_unsaved')"
                severity="warn"
                rounded
              />
              <span v-else class="php-detail-metric-sub">{{ buildExtInfo.variant }}</span>
            </div>
          </button>

          <button type="button" class="php-detail-metric is-clickable" @click="tab = 'xdebug'">
            <span class="php-detail-metric-label">
              <i class="pi pi-sliders-h" aria-hidden="true" />
              {{ t('php_controller.metric_xdebug') }}
            </span>
            <div class="php-detail-metric-val">
              <Tag :value="xdebugStateText" :severity="xdebugSeverity" rounded />
            </div>
          </button>
        </div>
      </div>

      <!-- Focused Tabs -->
      <div class="panel-body php-detail-tabs-wrap" data-tour="php-detail-tabs">
        <Tabs v-model:value="tab">
          <TabList>
            <Tab value="extensions">
              <span class="php-detail-tab-label">
                <i class="pi pi-box" aria-hidden="true" />
                <span>{{ t('php_controller.tab_extensions') }}</span>
                <span v-if="extCounts.loaded" class="php-detail-tab-count">{{ extCounts.loaded }}</span>
              </span>
            </Tab>
            <Tab v-if="buildExtInfo?.available" value="build">
              <span class="php-detail-tab-label">
                <i class="pi pi-wrench" aria-hidden="true" />
                <span>{{ t('php_controller.tab_build') }}</span>
                <span v-if="buildExtDraft.length" class="php-detail-tab-count">{{ buildExtDraft.length }}</span>
                <span v-if="buildExtDirty" class="php-detail-tab-dot" aria-hidden="true" />
              </span>
            </Tab>
            <Tab value="ini" data-tour="php-detail-ini-tab">
              <span class="php-detail-tab-label">
                <i class="pi pi-file-edit" aria-hidden="true" />
                <span>{{ t('php_controller.tab_ini') }}</span>
                <span v-if="iniDirty" class="php-detail-tab-dot" aria-hidden="true" />
              </span>
            </Tab>
            <Tab value="xdebug">
              <span class="php-detail-tab-label">
                <i class="pi pi-sliders-h" aria-hidden="true" />
                <span>{{ t('php_controller.tab_xdebug') }}</span>
                <span
                  class="php-detail-xdebug-dot"
                  :class="xdebug.extension_installed ? (xdebug.enabled ? 'is-on' : 'is-off') : 'is-missing'"
                  aria-hidden="true"
                />
              </span>
            </Tab>
          </TabList>

          <TabPanels>
            <!-- TAB 1: Runtime Extensions -->
            <TabPanel value="extensions">
              <div class="php-ext-panel">
                <Message
                  v-if="state !== 'running'"
                  severity="warn"
                  :closable="false"
                  class="php-ext-warn-msg"
                >
                  <div class="php-detail-inline-msg">
                    <span>{{ t('php_controller.extensions_need_running') }}</span>
                    <Button
                      v-if="state === 'stopped'"
                      type="button"
                      size="small"
                      icon="pi pi-play"
                      :label="t('php_controller.start')"
                      :loading="isPending('php', { service, action: 'start' })"
                      :disabled="!phpActionEnabled(service, 'start') || !!pending"
                      @click="runLifecycle('start')"
                    />
                  </div>
                </Message>

                <!-- Saved / Auto-replayed Extensions (only rendered when present) -->
                <div v-if="savedExtensions.length" class="php-detail-subcard" :class="{ 'is-warn': savedAlertCount > 0 }">
                  <div class="php-detail-subcard-head">
                    <div>
                      <h3>{{ t('php_controller.saved_extensions_title') }}</h3>
                      <p>{{ t('php_controller.extensions_banner') }}</p>
                    </div>
                    <Tag :value="String(savedExtensions.length)" :severity="savedAlertCount ? 'warn' : 'info'" rounded />
                  </div>
                  <div class="php-saved-list">
                    <div
                      v-for="ext in savedExtensions"
                      :key="ext.name"
                      class="php-saved-item"
                      :class="{ 'is-pending': rowPending(ext.name) }"
                    >
                      <div class="php-saved-item-main">
                        <code class="php-ext-name">{{ ext.name }}</code>
                        <Tag :value="t(`php_controller.saved_ext_${ext.state}`)" :severity="savedSeverity(ext.state)" rounded />
                      </div>
                      <div v-if="state === 'running'" class="php-ext-row-actions">
                        <Button
                          v-if="ext.state === 'failed' || ext.state === 'pending'"
                          type="button"
                          size="small"
                          icon="pi pi-replay"
                          :label="pending === `install:${ext.name}` ? t('action.working') : t('php_controller.saved_ext_retry')"
                          :loading="pending === `install:${ext.name}`"
                          :disabled="!!pending"
                          @click="extAction(ext.name, 'install')"
                        />
                        <Button
                          type="button"
                          size="small"
                          severity="danger"
                          outlined
                          icon="pi pi-trash"
                          :label="pending === `uninstall:${ext.name}` ? t('action.working') : t('php_controller.ext_uninstall')"
                          :loading="pending === `uninstall:${ext.name}`"
                          :disabled="!!pending"
                          @click="extAction(ext.name, 'uninstall')"
                        />
                      </div>
                    </div>
                  </div>
                </div>

                <!-- Quick php.ini extension toggles -->
                <div v-if="toggleableExts.length" class="php-detail-subcard">
                  <div class="php-detail-subcard-head">
                    <div>
                      <h3>{{ t('php_controller.ext_toggle_label') }}</h3>
                      <p>{{ t('php_controller.ext_toggle_hint') }}</p>
                    </div>
                    <Button
                      v-if="iniToggled && state === 'running'"
                      type="button"
                      size="small"
                      severity="warn"
                      icon="pi pi-refresh"
                      :label="t('php_controller.ext_toggle_restart')"
                      :loading="isPending('php', { service, action: 'restart' })"
                      :disabled="!!pending"
                      @click="restartAfterToggle"
                    />
                  </div>
                  <div class="php-ext-chips" role="group" :aria-label="t('php_controller.ext_toggle_label')">
                    <Button
                      v-for="ext in toggleableExts"
                      :key="ext.name"
                      type="button"
                      size="small"
                      rounded
                      class="php-ext-chip"
                      :class="{ 'is-on': ext.ini === 'active' }"
                      :icon="ext.ini === 'active' ? 'pi pi-check' : 'pi pi-minus'"
                      :severity="ext.ini === 'active' ? undefined : 'secondary'"
                      :outlined="ext.ini !== 'active'"
                      :label="ext.name"
                      :aria-pressed="ext.ini === 'active' ? 'true' : 'false'"
                      :loading="pending === `toggle:${ext.name}`"
                      :disabled="!!pending"
                      @click="toggleExtension(ext)"
                    />
                  </div>
                </div>

                <!-- Loaded Modules Collapsible Inspector -->
                <div v-if="loadedCount" class="php-detail-subcard php-modules-card">
                  <div class="php-ext-loaded">
                    <span class="php-ext-loaded-count">
                      {{ t('php_controller.loaded_count', { count: loadedCount }) }}
                    </span>
                    <span
                      v-if="!modulesExpanded"
                      class="php-ext-loaded-preview"
                      :title="loadedModules.join(', ')"
                    >
                      {{ loadedModulePreview }}
                    </span>
                    <Button
                      type="button"
                      size="small"
                      severity="secondary"
                      text
                      :icon="modulesExpanded ? 'pi pi-chevron-up' : 'pi pi-chevron-down'"
                      :label="modulesExpanded ? t('php_controller.modules_hide_all') : t('php_controller.modules_show_all')"
                      @click="modulesExpanded = !modulesExpanded"
                    />
                  </div>
                  <div v-if="modulesExpanded" class="php-modules-drawer">
                    <InputText
                      v-model="modulesQuery"
                      size="small"
                      type="search"
                      :placeholder="t('php_controller.modules_search_placeholder')"
                      class="php-modules-search"
                    />
                    <div class="php-modules-cloud">
                      <code v-for="mod in filteredLoadedModules" :key="mod" class="php-module-pill">{{ mod }}</code>
                    </div>
                  </div>
                </div>

                <!-- Extensions Toolbar: Search + Filter Pills + Install Custom -->
                <div class="php-ext-toolbar">
                  <div class="php-ext-toolbar-left">
                    <div class="php-detail-search-wrap">
                      <i class="pi pi-search" aria-hidden="true" />
                      <InputText
                        v-model="extQuery"
                        size="small"
                        type="search"
                        :placeholder="t('php_controller.ext_search_placeholder')"
                        :aria-label="t('php_controller.ext_search_placeholder')"
                      />
                    </div>
                    <div class="php-detail-filter-pills" role="group">
                      <button
                        type="button"
                        class="php-detail-pill"
                        :class="{ 'is-active': extFilter === 'all' }"
                        @click="extFilter = 'all'"
                      >
                        {{ t('php_controller.ext_filter_all') }}
                        <span>{{ extCounts.all }}</span>
                      </button>
                      <button
                        type="button"
                        class="php-detail-pill"
                        :class="{ 'is-active': extFilter === 'loaded' }"
                        @click="extFilter = 'loaded'"
                      >
                        {{ t('php_controller.ext_filter_loaded') }}
                        <span>{{ extCounts.loaded }}</span>
                      </button>
                      <button
                        type="button"
                        class="php-detail-pill"
                        :class="{ 'is-active': extFilter === 'available' }"
                        @click="extFilter = 'available'"
                      >
                        {{ t('php_controller.ext_filter_available') }}
                        <span>{{ extCounts.available }}</span>
                      </button>
                      <button
                        v-if="extCounts.ini"
                        type="button"
                        class="php-detail-pill"
                        :class="{ 'is-active': extFilter === 'ini' }"
                        @click="extFilter = 'ini'"
                      >
                        {{ t('php_controller.ext_filter_ini') }}
                        <span>{{ extCounts.ini }}</span>
                      </button>
                    </div>
                  </div>

                  <form class="php-ext-quick-install" @submit.prevent="installCustomExt">
                    <InputText
                      :id="datalistId + '-input'"
                      v-model="customExt"
                      size="small"
                      type="text"
                      autocomplete="off"
                      spellcheck="false"
                      :list="datalistId"
                      :disabled="state !== 'running' || !!pending"
                      :placeholder="t('php_controller.ext_custom_placeholder')"
                      :aria-label="t('php_controller.ext_custom_label')"
                    />
                    <datalist :id="datalistId">
                      <option v-for="name in availableExtensions" :key="name" :value="name" />
                    </datalist>
                    <Button
                      type="submit"
                      size="small"
                      icon="pi pi-plus"
                      :label="
                        pending.startsWith('install:')
                          ? t('action.working')
                          : t('php_controller.ext_custom_install')
                      "
                      :loading="pending.startsWith('install:')"
                      :disabled="state !== 'running' || !!pending || !normalizeExtName(customExt)"
                    />
                  </form>
                </div>

                <!-- Extensions Table -->
                <DataTable
                  :value="filteredExtensions"
                  data-key="name"
                  striped-rows
                  class="php-ext-datatable"
                  :row-class="(ext) => (rowPending(ext.name) ? 'is-pending' : '')"
                >
                  <template #empty>
                    <div class="php-ext-empty">
                      <span>{{ t('php_controller.ext_filter_empty') }}</span>
                      <Button
                        v-if="extQuery || extFilter !== 'all'"
                        type="button"
                        size="small"
                        severity="secondary"
                        text
                        :label="t('php_controller.ext_clear_filter')"
                        @click="clearExtFilter"
                      />
                    </div>
                  </template>
                  <Column :header="t('php_controller.extension')">
                    <template #body="{ data: ext }">
                      <div class="php-ext-name-cell">
                        <code class="php-ext-name">{{ ext.name }}</code>
                        <Tag
                          v-if="buildExtSet.has(ext.name)"
                          :value="t('php_controller.build_ext_in_build')"
                          severity="info"
                          rounded
                          class="php-ext-micro-tag"
                        />
                      </div>
                    </template>
                  </Column>
                  <Column :header="t('php_controller.state')">
                    <template #body="{ data: ext }">
                      <Tag
                        :value="statusLabel(ext.status)"
                        :severity="extSeverity(ext.status)"
                        rounded
                      />
                    </template>
                  </Column>
                  <Column :header="t('php_controller.actions')" body-class="php-ext-actions-col" header-class="php-ext-actions-col">
                    <template #body="{ data: ext }">
                      <div class="php-ext-row-actions">
                        <Button
                          v-if="ext.status === 'available_to_install'"
                          type="button"
                          size="small"
                          icon="pi pi-download"
                          :label="
                            pending === `install:${ext.name}`
                              ? t('action.working')
                              : t('php_controller.ext_install')
                          "
                          :loading="pending === `install:${ext.name}`"
                          :disabled="state !== 'running' || !!pending"
                          @click="extAction(ext.name, 'install')"
                        />
                        <Button
                          v-if="
                            ext.status === 'loaded' ||
                            ext.status === 'enabled_in_ini' ||
                            ext.status === 'disabled_in_ini'
                          "
                          type="button"
                          size="small"
                          icon="pi pi-trash"
                          severity="danger"
                          outlined
                          :label="
                            pending === `uninstall:${ext.name}`
                              ? t('action.working')
                              : t('php_controller.ext_uninstall')
                          "
                          :loading="pending === `uninstall:${ext.name}`"
                          :disabled="state !== 'running' || !!pending"
                          @click="extAction(ext.name, 'uninstall')"
                        />
                      </div>
                    </template>
                  </Column>
                </DataTable>

                <p v-if="!savedExtensions.length" class="php-ext-footnote">
                  <i class="pi pi-info-circle" aria-hidden="true" />
                  {{ t('php_controller.extensions_banner') }}
                </p>
              </div>
            </TabPanel>

            <!-- TAB 2: Dockerfile Build-Persisted Extensions -->
            <TabPanel v-if="buildExtInfo?.available" value="build">
              <div class="php-ext-panel">
                <div class="php-ext-build-card">
                  <div class="php-ext-build-head">
                    <div>
                      <div class="php-ext-build-title-row">
                        <h3>{{ t('php_controller.build_ext_title') }}</h3>
                        <Tag v-if="buildExtDirty" :value="t('php_controller.build_ext_unsaved')" severity="warn" rounded />
                      </div>
                      <p>
                        {{
                          t('php_controller.build_ext_hint', {
                            dockerfile: buildExtInfo.dockerfile,
                            variant: buildExtInfo.variant,
                          })
                        }}
                      </p>
                    </div>
                    <div class="php-ext-build-actions">
                      <Button
                        v-if="buildExtDirty"
                        type="button"
                        size="small"
                        severity="secondary"
                        text
                        icon="pi pi-undo"
                        :label="t('php_controller.build_ext_reset')"
                        @click="resetBuildDraft"
                      />
                      <Button
                        type="button"
                        size="small"
                        :severity="buildExtDirty ? 'primary' : 'secondary'"
                        :outlined="!buildExtDirty"
                        icon="pi pi-eye"
                        :label="t('php_controller.build_ext_preview')"
                        :loading="buildPreviewLoading"
                        :disabled="!buildExtDirty || buildPreviewLoading"
                        @click="previewBuildConfig"
                      />
                      <Button
                        type="button"
                        size="small"
                        severity="warn"
                        outlined
                        icon="pi pi-refresh"
                        :label="t('php_controller.build_ext_rebuild')"
                        :disabled="!phpActionEnabled(service, 'recreate')"
                        @click="rebuildAfterBuildConfig"
                      />
                    </div>
                  </div>

                  <div class="php-ext-build-toolbar">
                    <div class="php-detail-search-wrap">
                      <i class="pi pi-search" aria-hidden="true" />
                      <InputText
                        v-model="buildQuery"
                        size="small"
                        type="search"
                        :placeholder="t('php_controller.build_ext_search')"
                        :aria-label="t('php_controller.build_ext_search')"
                      />
                    </div>
                    <div class="php-detail-filter-pills" role="group">
                      <button
                        type="button"
                        class="php-detail-pill"
                        :class="{ 'is-active': buildFilter === 'all' }"
                        @click="buildFilter = 'all'"
                      >
                        {{ t('php_controller.ext_filter_all') }}
                        <span>{{ (buildExtInfo.catalog || []).length }}</span>
                      </button>
                      <button
                        type="button"
                        class="php-detail-pill"
                        :class="{ 'is-active': buildFilter === 'selected' }"
                        @click="buildFilter = 'selected'"
                      >
                        {{ t('php_controller.build_ext_filter_selected') }}
                        <span>{{ buildExtDraft.length }}</span>
                      </button>
                      <button
                        type="button"
                        class="php-detail-pill"
                        :class="{ 'is-active': buildFilter === 'builtin' }"
                        @click="buildFilter = 'builtin'"
                      >
                        {{ t('php_controller.build_ext_type_builtin') }}
                      </button>
                      <button
                        type="button"
                        class="php-detail-pill"
                        :class="{ 'is-active': buildFilter === 'pecl' }"
                        @click="buildFilter = 'pecl'"
                      >
                        {{ t('php_controller.build_ext_type_pecl') }}
                      </button>
                    </div>
                  </div>

                  <div class="php-ext-build-grid">
                    <label
                      v-for="item in buildCatalogFiltered"
                      :key="item.name"
                      class="php-ext-build-item"
                      :class="{
                        'is-selected': buildExtDraft.includes(item.name),
                        'is-disabled': !item.compatible,
                      }"
                      :title="item.incompatibility_reason || ''"
                    >
                      <div class="php-ext-build-item-top">
                        <Checkbox
                          :model-value="buildExtDraft.includes(item.name)"
                          binary
                          :disabled="!item.compatible"
                          @update:model-value="(val) => toggleBuildExt(item.name, val)"
                        />
                        <code class="php-ext-name">{{ item.name }}</code>
                        <span class="php-ext-type-chip">
                          {{
                            item.type === 'pecl'
                              ? t('php_controller.build_ext_type_pecl')
                              : t('php_controller.build_ext_type_builtin')
                          }}
                        </span>
                      </div>
                      <div class="php-ext-build-item-tags">
                        <Tag
                          v-if="item.in_baseline"
                          :value="t('php_controller.build_ext_in_baseline')"
                          severity="secondary"
                          rounded
                        />
                        <Tag
                          v-if="item.in_build_config"
                          :value="t('php_controller.build_ext_in_build')"
                          severity="info"
                          rounded
                        />
                        <Tag
                          v-if="item.in_container"
                          :value="t('php_controller.build_ext_in_container')"
                          severity="success"
                          rounded
                        />
                        <Tag
                          v-if="!item.compatible"
                          :value="t('php_controller.build_ext_incompatible_tag')"
                          severity="danger"
                          rounded
                        />
                      </div>
                      <p v-if="!item.compatible && item.incompatibility_reason" class="php-ext-build-reason">
                        {{ item.incompatibility_reason }}
                      </p>
                    </label>
                  </div>
                </div>
              </div>
            </TabPanel>

            <!-- TAB 3: php.ini Editor -->
            <TabPanel value="ini">
              <div class="php-ini-panel">
                <div class="php-ini-toolbar">
                  <div class="php-ini-meta">
                    <code v-if="details.ini.relative_path" class="php-ini-path-chip">{{ details.ini.relative_path }}</code>
                    <Tag v-if="iniDirty" :value="t('php_controller.ini_unsaved')" severity="warn" rounded />
                    <span class="php-ini-shortcut">{{ t('php_controller.ini_shortcut_hint') }}</span>
                  </div>
                  <div class="php-ini-toolbar-actions">
                    <Button
                      v-if="iniDirty"
                      type="button"
                      size="small"
                      severity="secondary"
                      outlined
                      icon="pi pi-undo"
                      :label="t('php_controller.ini_revert')"
                      :disabled="!!pending"
                      @click="revertIni"
                    />
                    <Button
                      type="button"
                      size="small"
                      icon="pi pi-save"
                      :label="pending === 'ini' ? t('action.working') : t('php_controller.ini_save')"
                      :loading="pending === 'ini'"
                      :disabled="!!pending || !details.ini.readable || !iniDirty"
                      @click="saveIni"
                    />
                  </div>
                </div>

                <div v-if="iniHighlights.length" class="php-ini-highlights">
                  <span v-for="item in iniHighlights" :key="item.key" class="php-ini-kv">
                    <span class="php-ini-k">{{ item.key }}</span>
                    <code>{{ item.value }}</code>
                  </span>
                </div>

                <MonacoEditor
                  v-model="iniDraft"
                  language="ini"
                  min-height="420px"
                  :read-only="!!pending || !details.ini.readable"
                />
              </div>
            </TabPanel>

            <!-- TAB 4: Xdebug -->
            <TabPanel value="xdebug">
              <div class="php-xdebug-panel">
                <div class="php-xdebug-card">
                  <div class="php-xdebug-head">
                    <div class="php-xdebug-title-row">
                      <h3>{{ t('xdebug.title') }}</h3>
                      <Tag :value="xdebugStateText" :severity="xdebugSeverity" rounded />
                    </div>
                  </div>

                  <Message
                    v-if="!xdebug.extension_installed"
                    severity="warn"
                    :closable="false"
                  >
                    <div class="php-detail-inline-msg">
                      <span>{{ t('xdebug.not_installed') }}</span>
                      <Button
                        v-if="state === 'running'"
                        type="button"
                        size="small"
                        icon="pi pi-download"
                        :label="pending === 'install:xdebug' ? t('action.working') : t('xdebug.install_now')"
                        :loading="pending === 'install:xdebug'"
                        :disabled="!!pending"
                        @click="extAction('xdebug', 'install')"
                      />
                    </div>
                  </Message>

                  <div class="php-xdebug-rows">
                    <div class="php-xdebug-row">
                      <div class="php-xdebug-row-copy">
                        <label for="php-xdebug-enable">{{ t('xdebug.enable') }}</label>
                        <small>{{ t('xdebug.enable_hint') }}</small>
                      </div>
                      <ToggleSwitch
                        input-id="php-xdebug-enable"
                        v-model="xdebug.enabled"
                        :disabled="!xdebug.extension_installed || !!pending"
                      />
                    </div>

                    <div class="php-xdebug-row">
                      <div class="php-xdebug-row-copy">
                        <label for="php-xdebug-port">{{ t('xdebug.port') }}</label>
                        <small>{{ t('xdebug.port_hint') }}</small>
                      </div>
                      <InputNumber
                        v-model="xdebug.client_port"
                        input-id="php-xdebug-port"
                        size="small"
                        :min="1"
                        :max="65535"
                        :use-grouping="false"
                        :disabled="!!pending"
                        class="php-xdebug-port-input"
                      />
                    </div>
                  </div>

                  <div class="php-xdebug-footer">
                    <Button
                      type="button"
                      size="small"
                      icon="pi pi-save"
                      :label="pending === 'xdebug' ? t('action.working') : t('xdebug.save')"
                      :loading="pending === 'xdebug'"
                      :disabled="!!pending || !xdebugDirty"
                      @click="saveXdebug"
                    />
                  </div>
                </div>

                <div class="php-xdebug-guide">
                  <h4>
                    <i class="pi pi-info-circle" aria-hidden="true" />
                    {{ t('xdebug.ide_hint_title') }}
                  </h4>
                  <p>{{ t('xdebug.ide_hint_body', { port: xdebug.client_port || 9003 }) }}</p>
                  <div class="php-xdebug-kv-grid">
                    <div>
                      <span>Container</span>
                      <code>{{ target.container }}</code>
                    </div>
                    <div>
                      <span>Mode</span>
                      <code>debug</code>
                    </div>
                    <div>
                      <span>Port</span>
                      <code>{{ xdebug.client_port || 9003 }}</code>
                    </div>
                    <div>
                      <span>Path mapping</span>
                      <code>/var/www/source</code>
                    </div>
                  </div>
                </div>
              </div>
            </TabPanel>
          </TabPanels>
        </Tabs>
      </div>

      <!-- Dockerfile Diff Preview Dialog -->
      <Dialog
        v-model:visible="buildPreviewOpen"
        modal
        dismissable-mask
        :header="t('php_controller.build_ext_preview_title', { dockerfile: buildPreview?.dockerfile || '' })"
        :style="{ width: 'min(920px, 95vw)' }"
      >
        <template v-if="buildPreview">
          <Message v-if="!buildPreview.valid" severity="error" :closable="false">
            {{ Object.values(buildPreview.errors || {}).join(' ') }}
          </Message>
          <div class="config-history-monaco">
            <MonacoDiff
              :original="buildPreview.before_content"
              :modified="buildPreview.after_content"
              :options="{ readOnly: true, originalEditable: false }"
            />
          </div>
        </template>
        <template #footer>
          <Button
            type="button"
            severity="secondary"
            outlined
            :label="t('action.cancel')"
            @click="buildPreviewOpen = false"
          />
          <Button
            type="button"
            icon="pi pi-save"
            :label="t('php_controller.build_ext_save')"
            :loading="buildSaving"
            :disabled="!buildPreview?.valid || !buildPreview?.changed || buildSaving"
            @click="saveBuildConfig"
          />
        </template>
      </Dialog>
    </template>
  </section>
</template>
