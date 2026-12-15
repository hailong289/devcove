<script setup>
import { computed, defineAsyncComponent, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import Message from 'primevue/message'
import Tag from 'primevue/tag'
import { apiGet, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { confirmDialog } from '../lib/confirm'
import { useTabActive } from '../lib/routeTabs'

const MonacoEditor = defineAsyncComponent(() => import('../components/MonacoEditor.vue'))

const DEFAULT_CODE = "<?php\n\necho 'PHP ' . PHP_VERSION . PHP_EOL;\n"
const SAVE_DEBOUNCE_MS = 700
const LEGACY_KEY_PREFIX = 'manager.php-run.'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const {
  showToast,
  translateApiError,
  phpServiceState,
  loadBootstrap,
  data,
} = useManager()

const service = computed(() => String(route.params.service || ''))
const requestedSessionId = computed(() => String(route.query.session || ''))
const loading = ref(true)
const pending = ref(false)
const saving = ref(false)
const mutating = ref('')
const sessions = ref([])
const sessionId = ref('')
const sessionName = ref('')
const nameModalOpen = ref(false)
const nameModalMode = ref('create')
const nameDraft = ref('')
const nameError = ref('')
const nameTarget = ref(null)
const nameInput = ref(null)
const importInput = ref(null)
const code = ref(DEFAULT_CODE)
const result = ref(null)
// '' | 'workbench' (editor + run + output fill the screen) | 'output' (output alone).
const expanded = ref('')
const outputView = ref('text')
// Pretty JSON when stdout is a JSON object or array; scalars stay plain text.
const outputJson = computed(() => {
  const text = result.value?.stdout?.trim()
  if (!text || !/^[[{]/.test(text)) return null
  try {
    return JSON.stringify(JSON.parse(text), null, 2)
  } catch {
    return null
  }
})
const outputViews = computed(() => (outputJson.value ? ['text', 'html', 'json'] : ['text', 'html']))
watch(outputJson, (json) => {
  if (!json && outputView.value === 'json') outputView.value = 'text'
})
const JSON_TOKEN = /("(?:\\.|[^"\\])*")(\s*:)?|\b(true|false|null)\b|(-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)/g
const outputJsonHtml = computed(() =>
  (outputJson.value || '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(JSON_TOKEN, (match, str, colon, literal, num) => {
      if (str) return colon ? `<span class="json-key">${str}</span>${colon}` : `<span class="json-string">${str}</span>`
      if (literal) return `<span class="json-literal">${literal}</span>`
      return `<span class="json-number">${num}</span>`
    }),
)

async function copyOutput() {
  const text = [result.value?.stdout, result.value?.stderr].filter(Boolean).join('\n')
  try {
    await navigator.clipboard.writeText(text)
    showToast('success', t('php_controller.run_copied'))
  } catch {
    showToast('failure', t('php_controller.run_copy_failed'))
  }
}
watch(expanded, (value) => {
  document.body.style.overflow = value ? 'hidden' : ''
})
const updatedAt = ref('')
const lastSavedCode = ref('')
let saveTimer = null
let skipWatch = false

const target = computed(() => data.php_controllers?.targets?.[service.value] || {})
const label = computed(() => {
  const named = target.value.label
  if (named) return named
  const id = service.value
  if (/^php-/.test(id)) return id.replace(/^php-/, 'PHP ')
  return id
})
const running = computed(() => phpServiceState(service.value) === 'running')
const title = computed(() => t('php_controller.run_title', { version: label.value }))
const SITE_KEY_PREFIX = 'php-run-site:'
// Sites on this PHP container; picking one runs snippets in its folder with Composer and Laravel loaded.
const siteKey = ref('')
const siteOptions = computed(() => {
  const container = target.value.container
  const sites = Object.entries(data.servers || {})
    .filter(([, server]) => container && server?.CONTAINER_PHP_VERSION === container)
    .map(([key, server]) => ({ value: key, label: server.DOMAIN_NAME || server.APP_NAME || key }))
  return [{ value: '', label: t('php_controller.run_site_none') }, ...sites]
})
watch(
  service,
  (id) => {
    try {
      siteKey.value = (id && localStorage.getItem(SITE_KEY_PREFIX + id)) || ''
    } catch {
      siteKey.value = ''
    }
  },
  { immediate: true },
)
watch(siteKey, (key) => {
  try {
    if (service.value) localStorage.setItem(SITE_KEY_PREFIX + service.value, key)
  } catch {
    /* private window */
  }
})
const canRun = computed(() => running.value && !pending.value && code.value.trim() !== '')
const dirty = computed(() => code.value !== lastSavedCode.value)
const exitClass = computed(() => {
  if (!result.value) return ''
  if (result.value.timed_out) return 'is-timeout'
  if ((result.value.exit_code ?? 0) !== 0) return 'is-error'
  return 'is-ok'
})
const nameModalBusy = computed(() => mutating.value === 'create' || mutating.value === 'rename')
const savedLabel = computed(() => {
  if (saving.value) return t('php_controller.run_saving')
  if (!updatedAt.value) return dirty.value ? t('php_controller.run_unsaved') : ''
  const at = formatSavedAt(updatedAt.value)
  return dirty.value
    ? t('php_controller.run_unsaved')
    : t('php_controller.run_last_saved', { at })
})

function formatSavedAt(iso) {
  if (!iso) return ''
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString()
}

function legacyKey() {
  return service.value ? LEGACY_KEY_PREFIX + service.value : ''
}

function readLegacy() {
  const key = legacyKey()
  if (!key) return ''
  try {
    const raw = localStorage.getItem(key)
    if (!raw) return ''
    try {
      const parsed = JSON.parse(raw)
      if (parsed && typeof parsed.code === 'string') return parsed.code
    } catch {
      /* raw php source from the old modal */
    }
    return raw
  } catch {
    return ''
  }
}

function writeLegacy(nextCode, nextResult) {
  const key = legacyKey()
  if (!key) return
  try {
    localStorage.setItem(
      key,
      JSON.stringify({
        session_id: sessionId.value,
        code: nextCode,
        result: nextResult,
        updated_at: updatedAt.value,
      }),
    )
  } catch {
    /* ignore quota */
  }
}

function syncSessionQuery(id) {
  if (!id || requestedSessionId.value === id) return
  router.replace({
    name: 'php-version-run',
    params: { service: service.value },
    query: { session: id },
  })
}

function applyPad(pad, preferredId = '') {
  const list = Array.isArray(pad?.sessions) ? pad.sessions : []
  sessions.value = list
  const wanted = preferredId || pad?.active_id || pad?.id || ''
  const current = list.find((item) => item.id === wanted) || list[0] || null
  applySession(current)
  if (current?.id) syncSessionQuery(current.id)
}

function applySession(session) {
  skipWatch = true
  sessionId.value = session?.id || ''
  sessionName.value = session?.name || ''
  code.value = session?.code || DEFAULT_CODE
  result.value = session?.result || null
  updatedAt.value = session?.updated_at || ''
  lastSavedCode.value = code.value
  skipWatch = false
  writeLegacy(code.value, result.value)
}

function scheduleSave() {
  if (skipWatch || !service.value || !sessionId.value) return
  if (saveTimer) clearTimeout(saveTimer)
  saveTimer = setTimeout(() => {
    saveTimer = null
    saveDraft()
  }, SAVE_DEBOUNCE_MS)
}

async function saveDraft({ silent = true, force = false } = {}) {
  if (!service.value || !sessionId.value || pending.value) return
  if (loading.value && !force) return
  if (!force && code.value === lastSavedCode.value) return
  saving.value = true
  const snapshot = code.value
  writeLegacy(snapshot, result.value)
  try {
    const payload = await apiSend(
      'PUT',
      `/api/php-controllers/${service.value}/scratch/${sessionId.value}`,
      { code: snapshot },
    )
    const scratch = payload.php_scratch
    lastSavedCode.value = snapshot
    updatedAt.value = scratch?.updated_at || updatedAt.value
    if (Array.isArray(scratch?.sessions)) sessions.value = scratch.sessions
    if (scratch?.name) sessionName.value = scratch.name
  } catch (error) {
    if (!silent) showToast('failure', translateApiError(error))
  } finally {
    saving.value = false
  }
}

async function flushDraft() {
  if (saveTimer) {
    clearTimeout(saveTimer)
    saveTimer = null
  }
  if (sessionId.value && code.value !== lastSavedCode.value) {
    await saveDraft({ silent: true, force: true })
  }
}

async function loadScratch() {
  loading.value = true
  try {
    await loadBootstrap()
    if (!data.php_controllers?.targets?.[service.value]) {
      showToast('failure', t('php_controller.invalid_service'))
      router.push({ name: 'php-versions' })
      return
    }
    const payload = await apiGet(`/api/php-controllers/${service.value}/scratch`)
    const scratch = payload.php_scratch || {}
    const serverCode = typeof scratch.code === 'string' ? scratch.code : ''
    const legacy = readLegacy()
    const serverIsDefault =
      (!scratch.updated_at || scratch.sessions?.length === 1) &&
      (!serverCode || serverCode === DEFAULT_CODE) &&
      !(scratch.sessions || []).some((item) => item.updated_at)
    if (serverIsDefault && legacy && legacy !== DEFAULT_CODE) {
      applyPad(scratch, requestedSessionId.value)
      skipWatch = true
      code.value = legacy
      lastSavedCode.value = ''
      skipWatch = false
      await saveDraft({ silent: true, force: true })
      return
    }
    applyPad(scratch, requestedSessionId.value)
  } catch (error) {
    showToast('failure', translateApiError(error))
    applyPad({
      sessions: [
        {
          id: '',
          name: t('php_controller.session_default_name', { n: 1 }),
          code: readLegacy() || DEFAULT_CODE,
          result: null,
          updated_at: '',
        },
      ],
    })
  } finally {
    loading.value = false
  }
}

function focusNameInput() {
  nextTick(() => {
    const root = nameInput.value?.$el
    const input = root?.tagName === 'INPUT' ? root : root?.querySelector?.('input')
    input?.focus()
    input?.select()
  })
}

function openCreateModal() {
  if (!service.value || mutating.value || loading.value) return
  nameModalMode.value = 'create'
  nameTarget.value = null
  nameDraft.value = t('php_controller.session_default_name', { n: sessions.value.length + 1 })
  nameError.value = ''
  nameModalOpen.value = true
  focusNameInput()
}

function openRenameModal(item) {
  const current = item || { id: sessionId.value, name: sessionName.value }
  if (!current.id || mutating.value) return
  nameModalMode.value = 'rename'
  nameTarget.value = current
  nameDraft.value = current.name || ''
  nameError.value = ''
  nameModalOpen.value = true
  focusNameInput()
}

function closeNameModal() {
  if (nameModalBusy.value) return
  nameModalOpen.value = false
  nameError.value = ''
  nameTarget.value = null
}

async function createSession(name) {
  if (!service.value || mutating.value) return
  await flushDraft()
  mutating.value = 'create'
  try {
    const payload = await apiSend('POST', `/api/php-controllers/${service.value}/scratch`, { name })
    applyPad(payload.php_scratch)
    nameModalOpen.value = false
    nameError.value = ''
    showToast('success', t(payload.message_key || 'php_controller.session_created'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    mutating.value = ''
  }
}

async function selectSession(id) {
  if (!id || id === sessionId.value || mutating.value) return
  await flushDraft()
  mutating.value = 'switch'
  try {
    const payload = await apiSend(
      'PUT',
      `/api/php-controllers/${service.value}/scratch/${id}`,
      { activate: true },
    )
    applyPad(payload.php_scratch, id)
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    mutating.value = ''
  }
}

async function renameSession(item, name) {
  const current = item || nameTarget.value
  if (!current?.id || mutating.value) return
  mutating.value = 'rename'
  try {
    const payload = await apiSend(
      'PUT',
      `/api/php-controllers/${service.value}/scratch/${current.id}`,
      { name },
    )
    applyPad(payload.php_scratch, sessionId.value)
    nameModalOpen.value = false
    nameError.value = ''
    nameTarget.value = null
    showToast('success', t(payload.message_key || 'php_controller.session_renamed'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    mutating.value = ''
  }
}

async function submitNameModal() {
  const name = nameDraft.value.trim()
  if (!name) {
    nameError.value = t('php_controller.session_name_invalid')
    focusNameInput()
    return
  }
  nameError.value = ''
  if (nameModalMode.value === 'rename') {
    const current = nameTarget.value
    if (!current?.id) return
    if (name === current.name) {
      closeNameModal()
      return
    }
    await renameSession(current, name)
    return
  }
  await createSession(name)
}

async function deleteSession(item) {
  const current = item || { id: sessionId.value, name: sessionName.value }
  if (!current.id) return
  if (!(await confirmDialog(t('php_controller.session_delete_confirm', { name: current.name }), { acceptLabel: t('action.delete'), rejectLabel: t('action.cancel'), acceptSeverity: 'danger' }))) return
  if (current.id === sessionId.value) {
    await flushDraft()
  }
  mutating.value = 'delete'
  try {
    const payload = await apiSend(
      'DELETE',
      `/api/php-controllers/${service.value}/scratch/${current.id}`,
    )
    applyPad(payload.php_scratch)
    showToast('success', t(payload.message_key || 'php_controller.session_deleted'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    mutating.value = ''
  }
}

async function exportSessions() {
  await flushDraft()
  const payload = {
    service: service.value,
    exported_at: new Date().toISOString(),
    sessions: sessions.value.map(({ name, code: body }) => ({ name, code: body })),
  }
  const url = URL.createObjectURL(new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' }))
  const link = document.createElement('a')
  link.href = url
  link.download = `${service.value}-sessions.json`
  link.click()
  // The desktop app saves downloads asynchronously; keep the blob alive until it has read it.
  setTimeout(() => URL.revokeObjectURL(url), 60000)
}

async function importSessions(event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file || !service.value || mutating.value) return
  let list
  try {
    const parsed = JSON.parse(await file.text())
    list = Array.isArray(parsed) ? parsed : parsed?.sessions
  } catch {
    list = null
  }
  if (!Array.isArray(list)) {
    showToast('failure', t('php_controller.session_import_invalid'))
    return
  }
  await flushDraft()
  mutating.value = 'import'
  try {
    const payload = await apiSend('POST', `/api/php-controllers/${service.value}/scratch/import`, { sessions: list })
    applyPad(payload.php_scratch)
    showToast('success', t(payload.message_key || 'php_controller.session_imported'))
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    mutating.value = ''
  }
}

async function runCode() {
  if (!canRun.value) return
  await flushDraft()
  pending.value = true
  try {
    const payload = await apiSend(
      'POST',
      `/api/php-controllers/${service.value}/run`,
      {
        code: code.value,
        session_id: sessionId.value || undefined,
        site: siteOptions.value.some((option) => option.value && option.value === siteKey.value) ? siteKey.value : undefined,
      },
      { timeout: 25000 },
    )
    result.value = payload.php_run || null
    if (payload.php_scratch) {
      applyPad(payload.php_scratch, sessionId.value)
    } else {
      lastSavedCode.value = code.value
    }
    writeLegacy(code.value, result.value)
    if (payload.php_run?.timed_out) {
      showToast('failure', t('php_controller.run_timed_out'))
    }
  } catch (error) {
    showToast('failure', translateApiError(error))
  } finally {
    pending.value = false
  }
}

function goBack() {
  router.push({ name: 'php-versions' })
}

const tabActive = useTabActive()

function onKeydown(event) {
  // Hidden run tabs keep their listener; only the visible one may run code.
  if (nameModalOpen.value || !tabActive.value) return
  // Monaco claims Esc (closing suggestions, find, …) with preventDefault; only an unclaimed Esc collapses.
  if (event.key === 'Escape' && expanded.value && !event.defaultPrevented) {
    expanded.value = ''
    return
  }
  if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
    event.preventDefault()
    runCode()
  }
}

watch(code, () => scheduleSave())
watch(service, async (next, prev) => {
  if (saveTimer) {
    clearTimeout(saveTimer)
    saveTimer = null
  }
  if (prev && prev !== next && sessionId.value && code.value !== lastSavedCode.value) {
    try {
      await apiSend('PUT', `/api/php-controllers/${prev}/scratch/${sessionId.value}`, {
        code: code.value,
      })
    } catch {
      /* keep local copy */
    }
  }
  await loadScratch()
})

onMounted(async () => {
  window.addEventListener('keydown', onKeydown)
  window.addEventListener('beforeunload', onBeforeUnload)
  await loadScratch()
})

function onBeforeUnload() {
  if (saveTimer) {
    clearTimeout(saveTimer)
    saveTimer = null
  }
  writeLegacy(code.value, result.value)
}

onUnmounted(() => {
  window.removeEventListener('keydown', onKeydown)
  document.body.style.overflow = ''
  window.removeEventListener('beforeunload', onBeforeUnload)
  if (saveTimer) {
    clearTimeout(saveTimer)
    saveTimer = null
    saveDraft({ silent: true })
  }
})
</script>

<template>
  <section class="panel php-run-page" data-tour="php-run-panel">
    <div class="panel-heading">
      <div class="panel-heading-row">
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
            @click="goBack"
          />
          <div>
            <h2>{{ title }}</h2>
            <p>{{ t('php_controller.run_subtitle') }}</p>
          </div>
        </div>
        <div class="panel-heading-actions">
          <input
            ref="importInput"
            type="file"
            accept=".json,application/json"
            hidden
            @change="importSessions"
          />
          <Button
            type="button"
            severity="secondary"
            outlined
            icon="pi pi-upload"
            :label="mutating === 'import' ? t('action.working') : t('php_controller.session_import')"
            :loading="mutating === 'import'"
            :disabled="!!mutating || loading"
            @click="importInput?.click()"
          />
          <Button
            type="button"
            severity="secondary"
            outlined
            icon="pi pi-download"
            :label="t('php_controller.session_export')"
            :disabled="!!mutating || loading || !sessions.length"
            @click="exportSessions"
          />
          <Button
            type="button"
            data-tour="php-run-session-add"
            icon="pi pi-plus"
            :label="mutating === 'create' ? t('action.working') : t('php_controller.session_add')"
            :loading="mutating === 'create'"
            :disabled="!!mutating || loading"
            @click="openCreateModal"
          />
        </div>
      </div>
    </div>

    <p v-if="loading" class="panel-body">{{ t('loading') }}</p>
    <div v-else class="php-run-layout">
      <aside class="php-run-sessions" data-tour="php-run-sessions" :aria-label="t('php_controller.session_name')">
        <div class="php-run-sessions-head">
          <span>{{ t('php_controller.session_name') }}</span>
          <span class="php-run-sessions-count">{{ sessions.length }}</span>
        </div>
        <ul>
          <li
            v-for="item in sessions"
            :key="item.id"
            :class="{ 'is-selected': item.id === sessionId }"
            @click="selectSession(item.id)"
          >
            <div class="php-run-session-copy">
              <strong :title="item.name">{{ item.name }}</strong>
              <span v-if="item.updated_at" class="php-run-session-meta">{{
                formatSavedAt(item.updated_at)
              }}</span>
            </div>
            <div class="php-run-session-actions">
              <Button
                type="button"
                size="small"
                severity="secondary"
                text
                rounded
                icon="pi pi-pencil"
                :aria-label="t('php_controller.session_rename')"
                :title="t('php_controller.session_rename')"
                :disabled="!!mutating"
                @click.stop="openRenameModal(item)"
              />
              <Button
                type="button"
                size="small"
                severity="danger"
                text
                rounded
                icon="pi pi-trash"
                :aria-label="t('action.delete')"
                :title="t('action.delete')"
                :disabled="!!mutating"
                @click.stop="deleteSession(item)"
              />
            </div>
          </li>
        </ul>
      </aside>

      <div class="panel-body php-run-editor-pane">
        <Message
          v-if="!running"
          severity="warn"
          :closable="false"
          class="php-run-need-running"
        >
          {{ t('php_controller.run_need_running') }}
        </Message>
        <div class="nginx-template-editor-head">
          <div class="nginx-template-title">
            <strong :title="sessionName">{{ sessionName }}</strong>
            <Tag
              v-if="dirty"
              class="home-inline-tag"
              :value="t('php_controller.run_unsaved')"
              severity="secondary"
              rounded
            />
          </div>
          <div class="actions">
            <Button
              type="button"
              size="small"
              severity="secondary"
              outlined
              icon="pi pi-pencil"
              :label="t('php_controller.session_rename')"
              :disabled="!!mutating || !sessionId"
              @click="openRenameModal()"
            />
            <Button
              type="button"
              size="small"
              severity="danger"
              outlined
              icon="pi pi-trash"
              :label="mutating === 'delete' ? t('action.working') : t('action.delete')"
              :loading="mutating === 'delete'"
              :disabled="!!mutating || !sessionId"
              @click="deleteSession()"
            />
          </div>
        </div>
        <div class="php-run-workbench" :class="{ 'is-expanded': expanded === 'workbench' }">
          <div v-if="expanded === 'workbench'" class="php-run-workbench-bar">
            <strong :title="sessionName">{{ sessionName }}</strong>
            <span class="php-run-site">
              <span id="php-run-site-label">{{ t('php_controller.run_site') }}</span>
              <Select
                v-model="siteKey"
                aria-labelledby="php-run-site-label"
                append-to="self"
                :options="siteOptions"
                option-label="label"
                option-value="value"
                size="small"
                :disabled="pending"
                :title="siteKey ? t('php_controller.run_site_hint') : undefined"
              />
            </span>
            <Button
              type="button"
              size="small"
              icon="pi pi-play"
              :label="pending ? t('php_controller.run_running') : t('php_controller.run')"
              :loading="pending"
              :disabled="!canRun"
              @click="runCode"
            />
            <span class="php-run-hint">{{ t('php_controller.run_shortcut') }}</span>
            <span class="php-run-save-status" :class="{ 'is-dirty': dirty }">{{ savedLabel }}</span>
            <Button
              type="button"
              size="small"
              severity="secondary"
              text
              icon="pi pi-window-minimize"
              :aria-label="t('editor.collapse')"
              :title="t('editor.collapse')"
              @click="expanded = ''"
            />
          </div>
          <div class="php-run-editor" data-tour="php-run-editor">
            <MonacoEditor
              v-model="code"
              language="php"
              min-height="360px"
              :read-only="pending"
              @ready="(editor) => editor?.focus()"
            />
            <button
              v-if="expanded !== 'workbench'"
              type="button"
              class="monaco-editor-expand"
              :aria-label="t('editor.expand')"
              :title="t('editor.expand')"
              @click="expanded = 'workbench'"
            >
              <i class="pi pi-window-maximize" aria-hidden="true"></i>
            </button>
          </div>
          <div v-if="expanded !== 'workbench'" class="form-actions php-run-actions" data-tour="php-run-actions">
            <Button
              type="button"
              icon="pi pi-play"
              :label="pending ? t('php_controller.run_running') : t('php_controller.run')"
              :loading="pending"
              :disabled="!canRun"
              @click="runCode"
            />
            <span class="php-run-hint">{{ t('php_controller.run_shortcut') }}</span>
            <span class="php-run-site">
              <span id="php-run-site-label">{{ t('php_controller.run_site') }}</span>
              <Select
                v-model="siteKey"
                aria-labelledby="php-run-site-label"
                append-to="self"
                :options="siteOptions"
                option-label="label"
                option-value="value"
                size="small"
                :disabled="pending"
                :title="siteKey ? t('php_controller.run_site_hint') : undefined"
              />
            </span>
            <span class="php-run-save-status" :class="{ 'is-dirty': dirty }">{{ savedLabel }}</span>
          </div>
          <div
            v-if="result || expanded === 'workbench'"
            class="php-run-output"
            :class="[exitClass, { 'is-expanded': expanded === 'output', 'is-pending': pending }]"
            data-tour="php-run-output"
          >
            <div class="php-run-output-head">
              <span class="php-run-status">
                <span class="php-run-status-dot" aria-hidden="true" />
                <template v-if="pending">{{ t('php_controller.run_running') }}</template>
                <template v-else-if="!result">{{ t('php_controller.run_output') }}</template>
                <span v-else-if="result.timed_out" :title="t('php_controller.run_timed_out')">{{ t('php_controller.run_status_timeout') }}</span>
                <template v-else-if="(result.exit_code ?? 0) !== 0">{{ t('php_controller.run_status_error', { code: result.exit_code }) }}</template>
                <template v-else>{{ t('php_controller.run_status_ok') }}</template>
              </span>
              <span v-if="result && !result.timed_out" class="php-run-duration">{{ result.duration_ms }} ms</span>
              <span v-if="result?.truncated" class="php-run-truncated" :title="t('php_controller.run_truncated')">{{ t('php_controller.run_truncated_short') }}</span>
              <span class="php-run-output-tools">
                <span v-if="result?.stdout" class="php-run-output-view" role="group" :aria-label="t('php_controller.run_output')">
                  <button
                    v-for="view in outputViews"
                    :key="view"
                    type="button"
                    class="php-run-view-btn"
                    :aria-pressed="outputView === view"
                    @click="outputView = view"
                  >
                    {{ t(`php_controller.run_view_${view}`) }}
                  </button>
                </span>
                <button
                  v-if="result?.stdout || result?.stderr"
                  type="button"
                  class="php-run-output-icon"
                  :aria-label="t('php_controller.run_copy')"
                  :title="t('php_controller.run_copy')"
                  @click="copyOutput"
                >
                  <i class="pi pi-copy" aria-hidden="true"></i>
                </button>
                <button
                  v-if="result && expanded !== 'workbench'"
                  type="button"
                  class="php-run-output-icon"
                  :aria-label="expanded === 'output' ? t('php_controller.run_output_collapse') : t('php_controller.run_output_expand')"
                  :title="expanded === 'output' ? t('php_controller.run_output_collapse') : t('php_controller.run_output_expand')"
                  @click="expanded = expanded === 'output' ? '' : 'output'"
                >
                  <i :class="expanded === 'output' ? 'pi pi-window-minimize' : 'pi pi-window-maximize'" aria-hidden="true"></i>
                </button>
              </span>
            </div>
            <div class="php-run-output-body">
              <template v-if="result">
                <!-- Empty sandbox: the output's HTML renders but its scripts, forms and links stay inert. -->
                <iframe
                  v-if="result.stdout && outputView === 'html'"
                  class="php-run-html"
                  sandbox=""
                  :srcdoc="result.stdout"
                  :title="t('php_controller.run_view_html')"
                ></iframe>
                <pre
                  v-else-if="result.stdout && outputView === 'json' && outputJson"
                  class="php-run-json"
                  v-html="outputJsonHtml"
                />
                <pre v-else-if="result.stdout" class="php-run-stdout">{{ result.stdout }}</pre>
                <section v-if="result.stderr" class="php-run-stderr">
                  <span class="php-run-stream-label">stderr</span>
                  <pre>{{ result.stderr }}</pre>
                </section>
                <p v-if="!result.stdout && !result.stderr" class="php-run-empty">
                  {{ t('php_controller.run_no_output') }}
                </p>
              </template>
              <p v-else class="php-run-empty">{{ t('php_controller.run_output_placeholder') }}</p>
            </div>
          </div>
        </div>
      </div>
    </div>

    <Dialog
      :visible="nameModalOpen"
      modal
      :header="nameModalMode === 'create' ? t('php_controller.session_add') : t('php_controller.session_rename')"
      :closable="!nameModalBusy"
      :dismissable-mask="!nameModalBusy"
      :style="{ width: 'min(640px, 100%)' }"
      @update:visible="(open) => { if (!open) closeNameModal() }"
      @show="focusNameInput"
    >
      <form class="home-modal-form" @submit.prevent="submitNameModal">
        <fieldset :disabled="nameModalBusy" class="modal-fieldset">
          <label for="php-run-session-name">{{ t('php_controller.session_rename_prompt') }}</label>
          <InputText
            id="php-run-session-name"
            ref="nameInput"
            v-model="nameDraft"
            fluid
            autocomplete="off"
            @update:model-value="nameError = ''"
          />
          <small v-if="nameError" class="p-error">{{ nameError }}</small>
        </fieldset>
        <div class="form-actions">
          <Button
            type="submit"
            :label="
              nameModalBusy
                ? t('action.working')
                : nameModalMode === 'create'
                  ? t('php_controller.session_add')
                  : t('php_controller.session_rename')
            "
            :loading="nameModalBusy"
            :disabled="nameModalBusy"
          />
          <Button
            type="button"
            severity="secondary"
            outlined
            :label="t('action.cancel')"
            :disabled="nameModalBusy"
            @click="closeNameModal"
          />
        </div>
      </form>
    </Dialog>
  </section>
</template>
