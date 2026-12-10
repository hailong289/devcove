<script setup>
import { computed, nextTick, onActivated, onDeactivated, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import SelectButton from 'primevue/selectbutton'
import ToggleSwitch from 'primevue/toggleswitch'
import { apiGet, apiRelativeUrl, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { FRAMEWORK_PRESETS, LOG_PRESETS } from '../lib/frameworkPaths'
import { appendLog, filterLog, highlightLog } from '../lib/logHighlight'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { showToast, translateApiError } = useManager()

const serverKey = computed(() => String(route.params.serverKey || ''))
const source = ref(null)
const loading = ref(false)
const selectedFile = ref('')
const log = ref(null)
const detailLoading = ref(false)
const followLogs = ref(false)
const editing = ref(false)
const editorDraft = ref('')
const editorOriginal = ref('')
const pending = ref('')
const frameworkDraft = ref('laravel')
const logPathDraft = ref('')
const fieldErrors = ref({})
const logPre = ref(null)
const expanded = ref(false)
const configOpen = ref(false)
/** @type {EventSource|null} */
let followSource = null

const frameworkOptions = computed(() =>
  FRAMEWORK_PRESETS.map((item) => ({
    label: t(`form.framework_${item.id}`),
    value: item.id,
  })),
)

const logFiles = computed(() => source.value?.files || [])
const editorDirty = computed(() => editing.value && editorDraft.value !== editorOriginal.value)

const presetPath = computed(() => LOG_PRESETS[frameworkDraft.value] || '')
const customPath = computed(() =>
  String(logPathDraft.value || '')
    .trim()
    .replace(/^\/+|\/+$/g, ''),
)

// Level and text filters work on the loaded tail; editing always shows the whole file.
const levelFilter = ref('all')
const logQuery = ref('')
const levelOptions = computed(() => [
  { value: 'all', label: t('source_logs.level_all') },
  { value: 'warning', label: t('source_logs.level_warning') },
  { value: 'error', label: t('source_logs.level_error') },
])
const filtered = computed(() =>
  log.value?.available && log.value.content ? filterLog(log.value.content, { level: levelFilter.value, query: logQuery.value }) : null,
)
const filtering = computed(() => levelFilter.value !== 'all' || logQuery.value.trim() !== '')

const logHtml = computed(() => {
  if (log.value?.available) {
    if (!log.value.content) return highlightLog(t('source_logs.log_empty'))
    if (filtering.value && !filtered.value.shown) return highlightLog(t('source_logs.filter_empty'))
    return highlightLog(filtering.value ? filtered.value.text : log.value.content)
  }
  if (selectedFile.value) return highlightLog(t('source_logs.missing'))
  return highlightLog(t('source_logs.unset'))
})

const resolvedPreview = computed(() => {
  const project = source.value?.project_dir || ''
  if (!project) return ''
  const relative = String(logPathDraft.value || '')
    .trim()
    .replace(/^\/+|\/+$/g, '')
  const path = relative || presetPath.value
  return path ? `${project}/${path}` : ''
})

function formatSize(bytes) {
  const size = Number(bytes) || 0
  if (size < 1024) return `${size} B`
  if (size < 1024 * 1024) return `${(size / 1024).toFixed(1)} KB`
  return `${(size / (1024 * 1024)).toFixed(1)} MB`
}

function formatTime(iso) {
  if (!iso) return ''
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return ''
  return date.toLocaleString(undefined, {
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function applyFieldErrors(error) {
  const fields = error?.payload?.error?.fields || {}
  const next = {}
  for (const [name, item] of Object.entries(fields)) {
    if (item?.key) next[name] = t(item.key, item.parameters || {})
  }
  fieldErrors.value = next
  if (Object.keys(next).length) configOpen.value = true
  return Object.keys(next).length > 0
}

function stopFollow() {
  if (followSource) {
    followSource.close()
    followSource = null
  }
}

function applyFollow(payload, mode) {
  const prev = log.value || { available: true, content: '', updated_at: '', size: 0 }
  const content = mode === 'append' ? appendLog(prev.content, payload.content) : payload.content || ''
  log.value = {
    available: true,
    content,
    updated_at: payload.updated_at || prev.updated_at || '',
    size: payload.size ?? prev.size ?? 0,
  }
  if (source.value && selectedFile.value && payload.size != null) {
    source.value = {
      ...source.value,
      files: (source.value.files || []).map((file) =>
        file.name === selectedFile.value
          ? { ...file, size: payload.size, updated_at: payload.updated_at || file.updated_at }
          : file,
      ),
    }
  }
  scrollLogs()
}

async function scrollLogs() {
  await nextTick()
  const el = logPre.value
  if (el) el.scrollTop = el.scrollHeight
}

function stopEditing() {
  editing.value = false
  editorDraft.value = ''
  editorOriginal.value = ''
}

async function loadLog({ silent = false } = {}) {
  if (!serverKey.value || !selectedFile.value || editing.value) return
  if (!silent) detailLoading.value = true
  try {
    const result = await apiGet(
      `/api/sources/${encodeURIComponent(serverKey.value)}/logs?file=${encodeURIComponent(selectedFile.value)}`,
    )
    log.value = result.log || null
    if (result.source?.key === serverKey.value) source.value = result.source
    if (followLogs.value) await scrollLogs()
  } catch (error) {
    if (!silent) showToast('failure', translateApiError(error))
  } finally {
    if (!silent) detailLoading.value = false
  }
}

function chooseFile(next, preferred = '') {
  const names = (next.files || []).map((file) => file.name)
  if (preferred && names.includes(preferred)) return preferred
  return names[0] || ''
}

async function openSource(next, { resetDraft = false, preferredFile = '' } = {}) {
  source.value = next
  if (resetDraft) {
    frameworkDraft.value = next.framework || 'custom'
    logPathDraft.value = next.log_path || ''
    fieldErrors.value = {}
    // Open the folder form only when there is no log to show yet.
    configOpen.value = next.kind === 'unset' || next.kind === 'missing'
    followLogs.value = false
    stopFollow()
    stopEditing()
  }
  const nextFile = chooseFile(next, preferredFile)
  selectedFile.value = nextFile
  log.value = null
  if (nextFile) await loadLog()
}

// One Log page for every site: the URL holds the chosen site, the last one is remembered for the bare /logs.
const LAST_SITE_KEY = 'manager-log-site'
const sources = ref([])
const siteOptions = computed(() =>
  sources.value.map((item) => ({
    value: item.key,
    label: [item.app_name, item.domain_name].filter(Boolean).join(' · ') || item.key,
  })),
)

function pickSite(key) {
  if (key && key !== serverKey.value) router.replace({ name: 'logs', params: { serverKey: key } })
}

async function loadSource() {
  const key = serverKey.value
  loading.value = true
  source.value = null
  log.value = null
  selectedFile.value = ''
  try {
    const result = await apiGet('/api/sources/logs')
    sources.value = result.sources || []
    const found = sources.value.find((item) => item.key === key)
    if (!found) {
      let last = ''
      try {
        last = localStorage.getItem(LAST_SITE_KEY) || ''
      } catch (_) {}
      const fallback = sources.value.find((item) => item.key === last) || sources.value[0]
      if (key) showToast('failure', t('source_logs.not_found'))
      if (fallback) router.replace({ name: 'logs', params: { serverKey: fallback.key } })
      return
    }
    try {
      localStorage.setItem(LAST_SITE_KEY, key)
    } catch (_) {}
    await openSource(found, { resetDraft: true })
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    loading.value = false
  }
}

function onFollowChange(value) {
  followLogs.value = !!value
  stopFollow()
  if (!followLogs.value || !selectedFile.value || editing.value) return
  const url = apiRelativeUrl(
    `/api/sources/${encodeURIComponent(serverKey.value)}/logs/stream?file=${encodeURIComponent(selectedFile.value)}`,
  )
  const stream = new EventSource(url, { withCredentials: true })
  followSource = stream
  const take = (mode) => (event) => {
    try {
      applyFollow(JSON.parse(event.data), mode)
    } catch (_) {}
  }
  stream.addEventListener('snapshot', take('replace'))
  stream.addEventListener('reset', take('replace'))
  stream.addEventListener('append', take('append'))
  stream.addEventListener('gone', () => {
    log.value = { available: false, content: '', updated_at: '', size: 0 }
    followLogs.value = false
    stopFollow()
  })
  stream.addEventListener('reconnect', () => {
    const still = followLogs.value
    stopFollow()
    if (still) onFollowChange(true)
  })
}

async function onFileChange(name) {
  if (!name || name === selectedFile.value) return
  if (
    editorDirty.value &&
    !(await confirmDialog(t('source_logs.discard_confirm'), {
      acceptLabel: t('action.ok'),
      rejectLabel: t('action.cancel'),
    }))
  ) {
    return
  }
  stopEditing()
  selectedFile.value = name
  log.value = null
  await loadLog()
}

async function startEdit() {
  if (!serverKey.value || !selectedFile.value) return
  followLogs.value = false
  stopFollow()
  pending.value = 'edit'
  try {
    const result = await apiGet(
      `/api/sources/${encodeURIComponent(serverKey.value)}/logs?file=${encodeURIComponent(selectedFile.value)}&full=1`,
    )
    editorDraft.value = result.log?.content || ''
    editorOriginal.value = editorDraft.value
    log.value = result.log || null
    if (result.source?.key === serverKey.value) source.value = result.source
    editing.value = true
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

function cancelEdit() {
  stopEditing()
  loadLog()
}

async function saveFile() {
  if (!source.value || !selectedFile.value) return
  pending.value = 'write'
  try {
    const result = await apiSend('PUT', `/api/sources/${encodeURIComponent(source.value.key)}/logs`, {
      file: selectedFile.value,
      content: editorDraft.value,
    })
    stopEditing()
    log.value = result.log || null
    if (result.source?.key === serverKey.value) source.value = result.source
    showToast('success', t(result.message_key || 'source_logs.saved'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

async function deleteFile() {
  if (!source.value || !selectedFile.value) return
  const file = selectedFile.value
  if (
    !(await confirmDialog(t('source_logs.delete_confirm', { file }), {
      acceptLabel: t('action.delete'),
      rejectLabel: t('action.cancel'),
      acceptSeverity: 'danger',
    }))
  ) {
    return
  }
  pending.value = 'delete'
  followLogs.value = false
  stopFollow()
  try {
    const result = await apiSend('DELETE', `/api/sources/${encodeURIComponent(source.value.key)}/logs`, {
      file,
    })
    stopEditing()
    const next = result.source?.key === serverKey.value ? result.source : source.value
    source.value = next
    showToast('success', t(result.message_key || 'source_logs.deleted'))
    const nextFile = chooseFile(next)
    selectedFile.value = nextFile
    log.value = null
    if (nextFile) await loadLog()
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

async function useDefaultPath() {
  logPathDraft.value = ''
  await saveConfig()
}

async function saveConfig() {
  if (!source.value) return
  pending.value = 'save'
  fieldErrors.value = {}
  try {
    const result = await apiSend('PUT', `/api/sources/${encodeURIComponent(source.value.key)}/log-config`, {
      framework: frameworkDraft.value,
      log_path: customPath.value,
    })
    showToast('success', t(result.message_key || 'source_logs.config_saved'))
    if (result.source) {
      await openSource(result.source, { resetDraft: true, preferredFile: selectedFile.value })
    }
  } catch (error) {
    if (!applyFieldErrors(error)) showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

async function clearLog() {
  if (!source.value || !selectedFile.value) return
  if (
    !(await confirmDialog(t('source_logs.clear_confirm', { file: selectedFile.value }), {
      acceptLabel: t('action.delete'),
      rejectLabel: t('action.cancel'),
      acceptSeverity: 'danger',
    }))
  ) {
    return
  }
  pending.value = 'clear'
  try {
    const result = await apiSend('POST', `/api/sources/${encodeURIComponent(source.value.key)}/logs/clear`, {
      file: selectedFile.value,
    })
    log.value = result.log || null
    if (result.source?.key === serverKey.value) source.value = result.source
    showToast('success', t(result.message_key || 'source_logs.cleared'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = ''
  }
}

function toggleExpanded() {
  expanded.value = !expanded.value
}

function onExpandedKey(event) {
  if (event.key === 'Escape') expanded.value = false
}

watch(expanded, (value) => {
  document.body.style.overflow = value ? 'hidden' : ''
  if (value) window.addEventListener('keydown', onExpandedKey)
  else window.removeEventListener('keydown', onExpandedKey)
})

watch(selectedFile, () => {
  if (followLogs.value) onFollowChange(true)
})

watch(serverKey, () => {
  loadSource()
}, { immediate: true })

onDeactivated(() => {
  stopFollow()
  expanded.value = false
})

onActivated(() => {
  if (followLogs.value) onFollowChange(true)
})

onUnmounted(() => {
  stopFollow()
  expanded.value = false
  document.body.style.overflow = ''
  window.removeEventListener('keydown', onExpandedKey)
})
</script>

<template>
  <section class="panel source-logs-page" data-tour="source-logs-panel">
    <div class="panel-heading nginx-heading">
      <div class="source-logs-heading">
        <h2>{{ t('nav.logs') }}</h2>
        <Select
          :model-value="serverKey || null"
          :options="siteOptions"
          option-label="label"
          option-value="value"
          filter
          :filter-placeholder="t('source_logs.site_search')"
          :placeholder="t('source_logs.site_pick')"
          :aria-label="t('source_logs.site')"
          class="source-logs-site"
          @update:model-value="pickSite"
        />
      </div>
      <div v-if="source" class="panel-heading-actions">
        <label class="follow-toggle" for="source-follow-logs">
          <ToggleSwitch
            :model-value="followLogs"
            input-id="source-follow-logs"
            :disabled="!selectedFile"
            @update:model-value="onFollowChange"
          />
          <span>{{ t('services.follow_logs') }}</span>
        </label>
        <Button
          type="button"
          size="small"
          :label="t('services.refresh_logs')"
          :disabled="detailLoading || !!pending || !selectedFile"
          :loading="detailLoading"
          @click="loadLog()"
        />
        <Button
          type="button"
          size="small"
          severity="danger"
          outlined
          :label="pending === 'clear' ? t('action.working') : t('source_logs.clear')"
          :loading="pending === 'clear'"
          :disabled="detailLoading || !!pending || !selectedFile || !log?.available"
          @click="clearLog"
        />
      </div>
    </div>

    <div class="panel-body">
      <div v-if="loading && !source" class="nginx-tab-pad">{{ t('loading') }}</div>
      <p v-else-if="!sources.length" class="status-line">{{ t('source_logs.no_sites') }}</p>
      <template v-else-if="source">
        <!-- One summary line; the framework/path form only opens on demand so the log gets the space. -->
        <div class="source-log-folder">
          <span class="source-log-folder-label">{{ t('source_logs.folder') }}</span>
          <code v-if="resolvedPreview">{{ resolvedPreview }}</code>
          <span v-else class="nginx-template-meta">{{ t('source_logs.path_unset') }}</span>
          <span class="source-log-folder-note">
            {{ t(`form.framework_${source.framework}`) }}<template v-if="!source.framework_stored"> ({{ t('source_logs.detected') }})</template>
            · {{ source.log_path ? t('source_logs.custom_short') : t('source_logs.default_short') }}
          </span>
          <Button
            type="button"
            class="source-log-folder-toggle"
            size="small"
            severity="secondary"
            text
            icon="pi pi-cog"
            :label="t('source_logs.change_folder')"
            :aria-expanded="configOpen ? 'true' : 'false'"
            aria-controls="source-log-config"
            @click="configOpen = !configOpen"
          />
        </div>

        <div v-show="configOpen" id="source-log-config" class="source-log-config">
          <div class="source-log-config-fields">
            <div>
              <label for="source-log-framework">{{ t('source_logs.framework') }}</label>
              <Select
                v-model="frameworkDraft"
                input-id="source-log-framework"
                :options="frameworkOptions"
                option-label="label"
                option-value="value"
                fluid
              />
              <small v-if="fieldErrors.framework" class="p-error">{{ fieldErrors.framework }}</small>
            </div>
            <div>
              <label for="source-log-path">{{ t('source_logs.path') }}</label>
              <InputText
                id="source-log-path"
                v-model="logPathDraft"
                :placeholder="presetPath || t('source_logs.path_placeholder')"
                autocomplete="off"
                fluid
              />
              <small v-if="fieldErrors.log_path" class="p-error">{{ fieldErrors.log_path }}</small>
            </div>
          </div>
          <p class="form-path-hint">
            {{
              presetPath
                ? t('source_logs.preset', { path: presetPath })
                : t('source_logs.preset_none')
            }}
          </p>
          <div class="source-log-config-actions">
            <Button
              type="button"
              size="small"
              :label="pending === 'save' ? t('action.working') : t('source_logs.save')"
              :loading="pending === 'save'"
              :disabled="!!pending"
              @click="saveConfig"
            />
            <Button
              v-if="customPath || source.log_path"
              type="button"
              size="small"
              severity="secondary"
              outlined
              :label="t('source_logs.use_default')"
              :disabled="!!pending"
              @click="useDefaultPath"
            />
          </div>
        </div>

        <p v-if="source.kind === 'unset'" class="status-line">{{ t('source_logs.unset') }}</p>
        <p v-else-if="source.kind === 'missing'" class="status-line">
          {{ t('source_logs.missing') }}
          <code v-if="source.resolved">{{ source.resolved }}</code>
        </p>
        <div v-else class="source-log-browser">
          <aside class="source-log-files">
            <div class="source-log-files-head">
              <span>{{ t('source_logs.files') }}</span>
              <span class="source-log-files-count">{{ logFiles.length }}</span>
            </div>
            <p v-if="logFiles.length === 0" class="source-log-files-empty">{{ t('source_logs.files_empty') }}</p>
            <ul v-else>
              <li v-for="file in logFiles" :key="file.name">
                <button
                  type="button"
                  :class="{ 'is-selected': file.name === selectedFile }"
                  :aria-current="file.name === selectedFile ? 'true' : undefined"
                  @click="onFileChange(file.name)"
                >
                  <span class="source-log-file-name">
                    <i class="pi pi-file" aria-hidden="true" />
                    {{ file.name }}
                  </span>
                  <span class="source-log-file-meta">
                    {{ formatSize(file.size) }}
                    <template v-if="formatTime(file.updated_at)"> · {{ formatTime(file.updated_at) }}</template>
                  </span>
                </button>
              </li>
            </ul>
          </aside>
          <div class="source-log-viewer" :class="{ 'is-expanded': expanded }">
            <div class="source-log-viewer-actions">
              <span v-if="expanded" class="source-log-viewer-file">{{ selectedFile }}</span>
              <template v-if="!editing">
                <SelectButton
                  v-model="levelFilter"
                  :options="levelOptions"
                  option-label="label"
                  option-value="value"
                  :allow-empty="false"
                  size="small"
                  :aria-label="t('source_logs.level_label')"
                />
                <span class="source-log-search">
                  <i class="pi pi-search" aria-hidden="true" />
                  <InputText
                    v-model="logQuery"
                    type="search"
                    size="small"
                    :placeholder="t('source_logs.search')"
                    :aria-label="t('source_logs.search')"
                    autocomplete="off"
                  />
                </span>
                <span v-if="filtering && filtered" class="source-log-filter-count" aria-live="polite">
                  {{ t('source_logs.filter_count', { shown: filtered.shown, total: filtered.total }) }}
                </span>
              </template>
              <Button
                v-if="!editing"
                type="button"
                size="small"
                :label="pending === 'edit' ? t('action.working') : t('source_logs.edit')"
                :loading="pending === 'edit'"
                :disabled="!!pending || !selectedFile"
                @click="startEdit"
              />
              <template v-else>
                <Button
                  type="button"
                  size="small"
                  :label="pending === 'write' ? t('action.working') : t('source_logs.save_file')"
                  :loading="pending === 'write'"
                  :disabled="!!pending || !editorDirty"
                  @click="saveFile"
                />
                <Button
                  type="button"
                  size="small"
                  severity="secondary"
                  outlined
                  :label="t('source_logs.cancel_edit')"
                  :disabled="!!pending"
                  @click="cancelEdit"
                />
              </template>
              <Button
                type="button"
                size="small"
                severity="danger"
                outlined
                :label="pending === 'delete' ? t('action.working') : t('source_logs.delete')"
                :loading="pending === 'delete'"
                :disabled="!!pending || !selectedFile"
                @click="deleteFile"
              />
              <Button
                type="button"
                class="source-log-expand"
                size="small"
                severity="secondary"
                text
                rounded
                :icon="expanded ? 'pi pi-window-minimize' : 'pi pi-window-maximize'"
                :aria-label="expanded ? t('source_logs.collapse') : t('source_logs.expand')"
                :title="expanded ? t('source_logs.collapse') : t('source_logs.expand')"
                :disabled="!selectedFile"
                @click="toggleExpanded"
              />
            </div>
            <textarea
              v-if="editing"
              v-model="editorDraft"
              class="source-log-editor"
              spellcheck="false"
            />
            <pre
              v-else-if="detailLoading && !log"
              ref="logPre"
              class="service-logs-pre source-logs-pre"
            >{{ t('loading') }}</pre>
            <pre
              v-else
              ref="logPre"
              class="service-logs-pre source-logs-pre"
              v-html="logHtml"
            />
            <p v-if="log?.updated_at" class="nginx-template-meta source-log-viewer-meta">
              {{ formatTime(log.updated_at) || log.updated_at }}
              <template v-if="log.size != null"> · {{ formatSize(log.size) }}</template>
            </p>
          </div>
        </div>
      </template>
    </div>
  </section>
</template>
