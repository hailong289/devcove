<script setup>
import { computed, defineAsyncComponent, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import Checkbox from 'primevue/checkbox'
import InputNumber from 'primevue/inputnumber'
import InputText from 'primevue/inputtext'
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
const customExt = ref('')

const label = computed(() => details.value?.target?.label || service.value)
const state = computed(() => details.value?.status?.state || phpServiceState(service.value))
const target = computed(() => details.value?.target || data.php_controllers?.targets?.[service.value] || {})
const availableExtensions = computed(() => details.value?.available?.extensions || [])
const datalistId = computed(() => `ext-suggestions-${service.value}`)
const loadedCount = computed(() => (details.value?.modules?.modules || []).length)
const savedExtensions = computed(() => details.value?.saved_extensions || [])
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
const loadedModulePreview = computed(() => {
  const mods = details.value?.modules?.modules || []
  if (mods.length <= 8) return mods.join(', ')
  return `${mods.slice(0, 8).join(', ')}…`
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
    const result = await apiGet(`/api/php-controllers/${service.value}/details`)
    const next = result.php_details
    const previousIni = details.value?.ini?.content || ''
    details.value = next
    if (!silent || iniDraft.value === previousIni) {
      iniDraft.value = next?.ini?.content || ''
    }
    const xdebugResult = await apiGet(`/api/php-controllers/${service.value}/xdebug`)
    xdebug.value = {
      enabled: !!xdebugResult.enabled,
      client_port: Number(xdebugResult.client_port) || 9003,
      extension_installed: !!xdebugResult.extension_installed,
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
    xdebug.value = {
      enabled: !!result.enabled,
      client_port: Number(result.client_port) || 9003,
      extension_installed: !!result.extension_installed,
    }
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
    const result = await apiSend('POST', `/api/php-controllers/${service.value}/extensions/${ext.name}/${on ? 'disable' : 'enable'}`, {})
    const previousIni = details.value?.ini?.content || ''
    details.value = result.php_details
    // Keep an unsaved php.ini edit; otherwise show the file as it is now.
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
    if (await confirmDialog(t('php_controller.ini_restart_confirm'), { acceptLabel: t('action.ok'), rejectLabel: t('action.cancel'), acceptSeverity: 'primary' })) {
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
    if (!(await confirmDialog(t('php_controller.ext_uninstall_confirm', { extension: name }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) {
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
          ext.name === name &&
          ['loaded', 'enabled_in_ini', 'disabled_in_ini'].includes(ext.status),
      ) ||
        (details.value?.saved_extensions || []).some((ext) => ext.name === name))
    const failed = finished.state === 'error' || finished.failed || stillInstalled
    const key = failed
      ? (action === 'uninstall' ? 'php_controller.extension_uninstall_failed' : 'php_controller.extension_install_failed')
      : (action === 'uninstall' ? 'php_controller.extension_uninstalled' : 'php_controller.extension_installed')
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

watch(service, () => {
  tab.value = 'extensions'
  load()
})

watch(
  () => data.php_controllers?.statuses?.[service.value],
  (status, previous) => {
    if (!status || !details.value) return
    // An action just finished (stream says so): extensions/ini may have changed, refetch once.
    if (previous?.state === 'busy' && status.state !== 'busy') load({ silent: true })
    details.value = {
      ...details.value,
      status: { ...(details.value.status || {}), ...status },
    }
  },
)

onMounted(async () => {
  await loadBootstrap()
  await load()
})
</script>

<template>
  <section class="panel" data-tour="php-detail-panel">
    <div class="panel-heading nginx-heading">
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
        <div>
          <h2>{{ t('php_controller.details_title', { version: label }) }}</h2>
          <p>{{ t('php_controller.details_subtitle') }}</p>
        </div>
      </div>
      <Button
        type="button"
        severity="secondary"
        outlined
        :label="t('php_controller.refresh')"
        :disabled="loading || !!pending"
        @click="load"
      />
    </div>

    <div v-if="details" class="panel-body xdebug-card">
      <h3>{{ t('xdebug.title') }}</h3>
      <p v-if="!xdebug.extension_installed">{{ t('xdebug.not_installed') }}</p>
      <label class="xdebug-row">
        <Checkbox v-model="xdebug.enabled" binary :disabled="!xdebug.extension_installed || !!pending" />
        {{ t('xdebug.enable') }}
      </label>
      <label class="xdebug-row">
        {{ t('xdebug.port') }}
        <InputNumber v-model="xdebug.client_port" :min="1" :max="65535" :disabled="!!pending" />
      </label>
      <Button severity="secondary" outlined :label="t('xdebug.save')" :disabled="!!pending" @click="saveXdebug" />
    </div>

    <div v-if="loading && !details" class="panel-body">{{ t('loading') }}</div>
    <template v-else-if="details">
      <div class="panel-body nginx-overview">
        <div>
          <span class="state-word" :class="`is-${state}`">
            <span class="state-dot" aria-hidden="true" />{{ t(`php_controller.state_${state}`) }}
          </span>
          <code class="php-detail-container">{{ target.container }}</code>
        </div>
        <div class="controller-actions" data-tour="php-detail-actions">
          <Button
            v-if="showCreateHint(service, target)"
            type="button"
            size="small"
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
            severity="secondary"
            outlined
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
          <Button
            type="button"
            size="small"
            severity="secondary"
            outlined
            data-tour="php-logs-btn"
            :label="t('php_controller.view_logs')"
            :disabled="phpServiceState(service) === 'not_created'"
            @click="router.push({ name: 'php-version-logs', params: { service: service } })"
          />
          <Button
            type="button"
            size="small"
            severity="secondary"
            outlined
            data-tour="php-run"
            :label="t('php_controller.run')"
            @click="router.push({ name: 'php-version-run', params: { service: service } })"
          />
          <Button
            type="button"
            size="small"
            severity="secondary"
            outlined
            :label="t('php_controller.supervisor')"
            :disabled="!!pending"
            @click="router.push({ name: 'php-version-supervisor', params: { service: service } })"
          />
        </div>
      </div>

      <div class="panel-body php-detail-tabs-wrap" data-tour="php-detail-tabs">
        <Tabs v-model:value="tab">
          <TabList>
            <Tab value="extensions">{{ t('php_controller.tab_extensions') }}</Tab>
            <Tab value="ini" data-tour="php-detail-ini-tab">{{ t('php_controller.tab_ini') }}</Tab>
          </TabList>
          <TabPanels>
            <TabPanel value="extensions">
              <div class="php-ext-panel">
                <p class="php-ext-banner">{{ t('php_controller.extensions_banner') }}</p>
                <Message
                  v-if="state !== 'running'"
                  severity="warn"
                  :closable="false"
                  class="php-ext-warn-msg"
                >
                  {{ t('php_controller.extensions_need_running') }}
                </Message>

                <div class="php-ext-add">
                  <div class="php-ext-add-copy">
                    <h3>{{ t('php_controller.ext_custom_label') }}</h3>
                    <p>{{ t('php_controller.ext_custom_hint') }}</p>
                  </div>
                  <form class="php-ext-add-form" @submit.prevent="installCustomExt">
                    <InputText
                      :id="datalistId + '-input'"
                      v-model="customExt"
                      type="text"
                      autocomplete="off"
                      spellcheck="false"
                      :list="datalistId"
                      :disabled="state !== 'running' || !!pending"
                      :placeholder="t('php_controller.ext_custom_placeholder')"
                      :aria-label="t('php_controller.ext_custom_label')"
                      fluid
                    />
                    <datalist :id="datalistId">
                      <option v-for="name in availableExtensions" :key="name" :value="name" />
                    </datalist>
                    <Button
                      type="submit"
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

                <div class="php-ext-saved">
                  <div class="php-ext-add-copy">
                    <h3>{{ t('php_controller.saved_extensions_title') }}</h3>
                    <p v-if="!savedExtensions.length">{{ t('php_controller.saved_extensions_empty') }}</p>
                  </div>
                  <DataTable
                    v-if="savedExtensions.length"
                    :value="savedExtensions"
                    data-key="name"
                    striped-rows
                    :row-class="(ext) => (rowPending(ext.name) ? 'is-pending' : '')"
                  >
                    <Column :header="t('php_controller.extension')">
                      <template #body="{ data: ext }">
                        <code class="php-ext-name">{{ ext.name }}</code>
                      </template>
                    </Column>
                    <Column :header="t('php_controller.state')">
                      <template #body="{ data: ext }">
                        <Tag
                          :value="t(`php_controller.saved_ext_${ext.state}`)"
                          :severity="savedSeverity(ext.state)"
                          rounded
                        />
                      </template>
                    </Column>
                    <Column :header="t('php_controller.actions')">
                      <template #body="{ data: ext }">
                        <div class="php-ext-row-actions">
                          <Button
                            v-if="state === 'running' && (ext.state === 'failed' || ext.state === 'pending')"
                            type="button"
                            size="small"
                            :label="
                              pending === `install:${ext.name}`
                                ? t('action.working')
                                : t('php_controller.saved_ext_retry')
                            "
                            :loading="pending === `install:${ext.name}`"
                            :disabled="!!pending"
                            @click="extAction(ext.name, 'install')"
                          />
                          <Button
                            v-if="state === 'running'"
                            type="button"
                            size="small"
                            severity="danger"
                            outlined
                            :label="
                              pending === `uninstall:${ext.name}`
                                ? t('action.working')
                                : t('php_controller.ext_uninstall')
                            "
                            :loading="pending === `uninstall:${ext.name}`"
                            :disabled="!!pending"
                            @click="extAction(ext.name, 'uninstall')"
                          />
                        </div>
                      </template>
                    </Column>
                  </DataTable>
                </div>

                <div v-if="buildExtInfo?.available" class="php-ext-build-card">
                  <div class="php-ext-build-head">
                    <div>
                      <h3>{{ t('php_controller.build_ext_title') }}</h3>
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
                        type="button"
                        size="small"
                        severity="secondary"
                        outlined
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
                  <div class="php-ext-build-grid">
                    <label
                      v-for="item in buildExtInfo.catalog"
                      :key="item.name"
                      class="php-ext-build-item"
                      :class="{ 'is-disabled': !item.compatible }"
                      :title="item.incompatibility_reason || ''"
                    >
                      <Checkbox
                        :model-value="buildExtDraft.includes(item.name)"
                        binary
                        :disabled="!item.compatible"
                        @update:model-value="(val) => toggleBuildExt(item.name, val)"
                      />
                      <code class="php-ext-name">{{ item.name }}</code>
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
                    </label>
                  </div>
                </div>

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
                    <Message v-else severity="info" :closable="false">
                      {{ t('php_controller.build_ext_preview_note') }}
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

                <div v-if="toggleableExts.length" class="php-ext-toggles">
                  <span class="php-ext-toggles-label">{{ t('php_controller.ext_toggle_label') }}</span>
                  <div class="php-ext-chips" role="group" :aria-label="t('php_controller.ext_toggle_label')">
                    <Button
                      v-for="ext in toggleableExts"
                      :key="ext.name"
                      type="button"
                      size="small"
                      rounded
                      class="php-ext-chip"
                      :class="{ 'is-on': ext.ini === 'active' }"
                      :severity="ext.ini === 'active' ? undefined : 'secondary'"
                      :outlined="ext.ini !== 'active'"
                      :label="ext.name"
                      :aria-pressed="ext.ini === 'active' ? 'true' : 'false'"
                      :loading="pending === `toggle:${ext.name}`"
                      :disabled="!!pending"
                      @click="toggleExtension(ext)"
                    />
                  </div>
                  <p class="php-ext-toggles-hint">
                    {{ t('php_controller.ext_toggle_hint') }}
                    <Button
                      v-if="iniToggled && state === 'running'"
                      type="button"
                      size="small"
                      text
                      :label="t('php_controller.ext_toggle_restart')"
                      :loading="isPending('php', { service, action: 'restart' })"
                      :disabled="!!pending"
                      @click="restartAfterToggle"
                    />
                  </p>
                </div>

                <div v-if="loadedCount" class="php-ext-loaded">
                  <span class="php-ext-loaded-count">
                    {{ t('php_controller.loaded_count', { count: loadedCount }) }}
                  </span>
                  <span
                    class="php-ext-loaded-preview"
                    :title="(details.modules?.modules || []).join(', ')"
                  >
                    {{ loadedModulePreview }}
                  </span>
                </div>

                <DataTable
                  :value="details.extensions || []"
                  data-key="name"
                  striped-rows
                  :row-class="(ext) => (rowPending(ext.name) ? 'is-pending' : '')"
                >
                  <Column :header="t('php_controller.extension')">
                    <template #body="{ data: ext }">
                      <code class="php-ext-name">{{ ext.name }}</code>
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
                  <Column :header="t('php_controller.actions')">
                    <template #body="{ data: ext }">
                      <div class="php-ext-row-actions">
                        <Button
                          v-if="ext.status === 'available_to_install'"
                          type="button"
                          size="small"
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
              </div>
            </TabPanel>
            <TabPanel value="ini">
              <div class="php-ini-panel">
                <p v-if="details.ini.relative_path" class="php-ini-path">
                  <code>{{ details.ini.relative_path }}</code>
                </p>
                <MonacoEditor
                  v-model="iniDraft"
                  language="ini"
                  min-height="360px"
                  :read-only="!!pending || !details.ini.readable"
                />
                <div class="controller-actions php-ini-actions">
                  <Button
                    type="button"
                    :label="pending === 'ini' ? t('action.working') : t('php_controller.ini_save')"
                    :loading="pending === 'ini'"
                    :disabled="!!pending || !details.ini.readable"
                    @click="saveIni"
                  />
                </div>
              </div>
            </TabPanel>
          </TabPanels>
        </Tabs>
      </div>
    </template>
  </section>
</template>
