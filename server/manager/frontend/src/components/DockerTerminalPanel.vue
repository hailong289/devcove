<script setup>
import { FitAddon } from '@xterm/addon-fit'
import { SearchAddon } from '@xterm/addon-search'
import { Terminal } from '@xterm/xterm'
import '@xterm/xterm/css/xterm.css'
import { computed, onActivated, onBeforeUnmount, onDeactivated, onMounted, ref, watch } from 'vue'
import { apiRelativeUrl, apiSend } from '../api'
import { useManager } from '../composables/useManager'
import { terminalThemeFromDocument } from '../lib/monaco'
import ArtisanPanel from './ArtisanPanel.vue'
import {
  PRESET_TERMINAL_COMMANDS,
  loadCustomTerminalCommands,
  saveCustomTerminalCommands,
} from '../lib/terminalCommands'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Tag from 'primevue/tag'
import Textarea from 'primevue/textarea'

const props = defineProps({
  serverKey: { type: String, required: true },
  title: { type: String, default: '' },
  page: { type: Boolean, default: false },
  // Typed once the shell is up (e.g. the git clone after adding a site).
  initialCommand: { type: String, default: '' },
})

const emit = defineEmits(['close', 'status'])
const { data, showToast, translateApiError } = useManager()

const panelEl = ref(null)
const hostEl = ref(null)
const searchInputEl = ref(null)
const status = ref('connecting')
const sessionId = ref('')
const cwdLabel = ref('')
const searchQuery = ref('')
const resultIndex = ref(-1)
const resultCount = ref(0)
const customCommands = ref(loadCustomTerminalCommands())
// Artisan presets only make sense on a Laravel project.
const presetCommands = computed(() =>
  data.servers?.[props.serverKey]?.has_artisan ? PRESET_TERMINAL_COMMANDS : PRESET_TERMINAL_COMMANDS.filter((cmd) => !cmd.startsWith('php artisan')),
)
const newCommand = ref('')
const scriptOpen = ref(false)
const scriptText = ref('')
const scriptSending = ref(false)
// Mounted on first open, then only hidden, so the command list and the form survive toggling.
const artisanOpen = ref(false)
const artisanSeen = ref(false)

function toggleArtisan() {
  artisanOpen.value = !artisanOpen.value
  artisanSeen.value = true
  if (artisanOpen.value) scriptOpen.value = false
}

function runArtisan(cmd) {
  artisanOpen.value = false
  runCommand(cmd)
}
let term = null
let fitAddon = null
let searchAddon = null

const searchDecorations = {
  matchBackground: '#854d0e',
  matchBorder: '#facc15',
  matchOverviewRuler: '#facc15',
  activeMatchBackground: '#ca8a04',
  activeMatchBorder: '#fef08a',
  activeMatchColorOverviewRuler: '#fef08a',
}
let offset = 0
let closed = false
let resizeTimer = null
let hostObserver = null
let themeObserver = null
let inputBuf = ''
let inputFlushTimer = 0
let inputInFlight = null
let eventSource = null
let writeQueue = []
let writeFrame = 0

// The terminal page shows the connection state in its own header row.
watch(status, (value) => emit('status', value), { immediate: true })

function statusSeverity() {
  if (status.value === 'ready') return 'success'
  if (status.value === 'connecting') return 'info'
  if (status.value === 'disconnected') return 'warn'
  return 'danger'
}

function statusLabelKey() {
  if (status.value === 'connecting') return 'terminal.connecting'
  if (status.value === 'disconnected') return 'terminal.disconnected'
  if (status.value === 'ready') return 'terminal.ready'
  return 'terminal.unavailable'
}

function applyTerminalTheme() {
  term?.options && (term.options.theme = terminalThemeFromDocument())
}

function focusSearch() {
  const el = searchInputEl.value?.$el || searchInputEl.value
  el?.focus?.()
  el?.select?.()
}

function searchOptions(incremental) {
  return {
    incremental,
    decorations: searchDecorations,
  }
}

function clearSearchResults() {
  searchAddon?.clearDecorations()
  resultIndex.value = -1
  resultCount.value = 0
}

function runSearch(direction) {
  const query = searchQuery.value
  if (!searchAddon || !query) {
    clearSearchResults()
    return
  }
  if (direction === 'previous') searchAddon.findPrevious(query, searchOptions(false))
  else searchAddon.findNext(query, searchOptions(direction === 'incremental'))
}

watch(searchQuery, (query) => {
  if (!searchAddon) return
  if (!query) {
    clearSearchResults()
    return
  }
  searchAddon.findNext(query, searchOptions(true))
})

function onSearchKeydown(ev) {
  if (ev.key === 'Escape') {
    ev.preventDefault()
    ev.stopPropagation()
    searchQuery.value = ''
    clearSearchResults()
    term?.focus()
    return
  }
  if (ev.key !== 'Enter') return
  ev.preventDefault()
  runSearch(ev.shiftKey ? 'previous' : 'next')
}

function onFindShortcut(ev) {
  if (ev.altKey || ev.shiftKey || !(ev.metaKey || ev.ctrlKey)) return
  if (ev.key.toLowerCase() !== 'f') return
  if (!panelEl.value?.contains(ev.target)) return
  ev.preventDefault()
  ev.stopPropagation()
  focusSearch()
}

function bytesToBase64(bytes) {
  let binary = ''
  const chunk = 0x8000
  for (let i = 0; i < bytes.length; i += chunk) {
    binary += String.fromCharCode(...bytes.subarray(i, i + chunk))
  }
  return btoa(binary)
}

function base64ToUint8(b64) {
  const binary = atob(b64 || '')
  const out = new Uint8Array(binary.length)
  for (let i = 0; i < binary.length; i += 1) out[i] = binary.charCodeAt(i)
  return out
}

function stringToBase64(str) {
  return bytesToBase64(new TextEncoder().encode(str))
}

function helperTextarea(host) {
  return host?.querySelector?.('.xterm-helper-textarea') || host?.querySelector?.('textarea') || null
}

function onImeNoise(ev) {
  ev.preventDefault()
  ev.stopImmediatePropagation()
}

function onBeforeInput(ev) {
  if (ev.isComposing || ev.inputType === 'insertCompositionText' || ev.inputType === 'insertFromComposition') {
    ev.preventDefault()
    ev.stopImmediatePropagation()
  }
}

function applyEnglishImeAttrs(host) {
  const ta = helperTextarea(host)
  if (!ta) return
  ta.setAttribute('lang', 'en')
  ta.setAttribute('inputmode', 'text')
  ta.setAttribute('autocomplete', 'off')
  ta.setAttribute('autocapitalize', 'off')
  ta.setAttribute('autocorrect', 'off')
  ta.setAttribute('spellcheck', 'false')
  ta.style.setProperty('ime-mode', 'disabled')
}

function flushWriteQueue() {
  writeFrame = 0
  if (!term || !writeQueue.length) return
  let total = 0
  for (const chunk of writeQueue) total += chunk.length
  const merged = new Uint8Array(total)
  let at = 0
  for (const chunk of writeQueue) {
    merged.set(chunk, at)
    at += chunk.length
  }
  writeQueue = []
  const followOutput = term.buffer.active.viewportY >= term.buffer.active.baseY
  term.write(merged, () => {
    if (followOutput) term?.scrollToBottom()
  })
}

function queueTerminalWrite(bytes) {
  if (!bytes.length || !term) return
  writeQueue.push(bytes)
  if (!writeFrame) {
    writeFrame = requestAnimationFrame(flushWriteQueue)
  }
}

function applyOutput(data) {
  if (!data || typeof data !== 'object') return false
  if (data.data) {
    const bytes = base64ToUint8(data.data)
    if (bytes.length) queueTerminalWrite(bytes)
  }
  if (typeof data.offset === 'number') offset = data.offset
  if (data.closed) {
    status.value = 'disconnected'
    stopOutputStream()
    return true
  }
  return false
}

function stopOutputStream() {
  if (eventSource) {
    eventSource.close()
    eventSource = null
  }
}

function startOutputStream() {
  stopOutputStream()
  if (closed || !sessionId.value || status.value !== 'ready') return
  const url = apiRelativeUrl(
    `/api/terminal/sessions/${sessionId.value}/stream?since=${offset}`,
  )
  eventSource = new EventSource(url, { withCredentials: true })
  eventSource.onmessage = (ev) => {
    try {
      applyOutput(JSON.parse(ev.data))
    } catch (_) {}
  }
  eventSource.addEventListener('closed', () => {
    status.value = 'disconnected'
    stopOutputStream()
  })
  eventSource.addEventListener('gone', () => {
    status.value = 'disconnected'
    stopOutputStream()
  })
  eventSource.addEventListener('reconnect', () => {
    stopOutputStream()
    if (!closed && sessionId.value) startOutputStream()
  })
}

async function postInput(data) {
  if (!sessionId.value || closed || status.value !== 'ready') return
  try {
    await apiSend('POST', `/api/terminal/sessions/${sessionId.value}/input`, {
      data: stringToBase64(data),
      since: offset,
    })
  } catch (_) {}
}

function shouldFlushNow(data) {
  return /[\r\n\x03\x04\x1a\x1b]/.test(data)
}

const SHIFT_DIGIT = {
  Digit1: '!',
  Digit2: '@',
  Digit3: '#',
  Digit4: '$',
  Digit5: '%',
  Digit6: '^',
  Digit7: '&',
  Digit8: '*',
  Digit9: '(',
  Digit0: ')',
}

const PUNCT = {
  Minus: ['-', '_'],
  Equal: ['=', '+'],
  BracketLeft: ['[', '{'],
  BracketRight: [']', '}'],
  Backslash: ['\\', '|'],
  Semicolon: [';', ':'],
  Quote: ["'", '"'],
  Backquote: ['`', '~'],
  Comma: [',', '<'],
  Period: ['.', '>'],
  Slash: ['/', '?'],
}

function physicalKeyToPty(ev) {
  if (ev.ctrlKey || ev.altKey || ev.metaKey) return null
  const { code, shiftKey } = ev
  if (code === 'Space') return ' '
  if (code === 'Enter' || code === 'NumpadEnter') return '\r'
  if (code === 'Backspace') return '\x7f'
  if (code === 'Tab') return '\t'
  if (code === 'Escape') return '\x1b'
  if (code === 'ArrowUp') return '\x1b[A'
  if (code === 'ArrowDown') return '\x1b[B'
  if (code === 'ArrowRight') return '\x1b[C'
  if (code === 'ArrowLeft') return '\x1b[D'
  if (code === 'Home') return '\x1b[H'
  if (code === 'End') return '\x1b[F'
  if (code === 'Delete') return '\x1b[3~'
  if (code.startsWith('Key') && code.length === 4) {
    const letter = code.slice(3)
    return shiftKey ? letter : letter.toLowerCase()
  }
  if (code.startsWith('Digit')) {
    return shiftKey ? SHIFT_DIGIT[code] || code.slice(5) : code.slice(5)
  }
  if (code.startsWith('Numpad') && code.length === 7 && code[6] >= '0' && code[6] <= '9') {
    return code.slice(6)
  }
  const punct = PUNCT[code]
  if (punct) return shiftKey ? punct[1] : punct[0]
  return null
}

function onPtyData(data) {
  if (!data) return
  if (data.length > 1) {
    queueInput(data)
    return
  }
  const code = data.charCodeAt(0)
  if (code < 32 || code === 127) queueInput(data)
}

function onHostKeyDown(ev) {
  if (closed || status.value !== 'ready') return
  const ch = physicalKeyToPty(ev)
  if (ch === null) return
  ev.preventDefault()
  ev.stopImmediatePropagation()
  queueInput(ch)
}

async function flushInput() {
  if (inputFlushTimer) {
    clearTimeout(inputFlushTimer)
    inputFlushTimer = 0
  }
  if (inputInFlight) await inputInFlight
  if (!inputBuf) return
  const data = inputBuf
  inputBuf = ''
  inputInFlight = postInput(data).finally(() => {
    inputInFlight = null
  })
  await inputInFlight
  if (inputBuf) queueInput('')
}

// Long commands go to a file in the container and are sourced, so the shell's line limit never applies.
async function runAsScript(script) {
  const { path } = await apiSend('POST', `/api/terminal/sessions/${sessionId.value}/script`, { script })
  runQuickCommand(`. ${path}`)
}

async function runScript() {
  if (status.value !== 'ready' || !scriptText.value.trim() || scriptSending.value) return
  scriptSending.value = true
  try {
    await runAsScript(scriptText.value)
    scriptOpen.value = false
  } catch (err) {
    showToast('failure', translateApiError(err))
  } finally {
    scriptSending.value = false
  }
}

// Commands handed in from other pages (?run=); held until the shell is ready.
let pendingCommand = props.initialCommand
function runCommand(cmd) {
  if (!cmd) return
  if (status.value !== 'ready') {
    pendingCommand = cmd
    return
  }
  if (cmd.length < 1000 && !cmd.includes('\n')) {
    runQuickCommand(cmd)
    return
  }
  runAsScript(cmd).catch((err) => showToast('failure', translateApiError(err)))
}

defineExpose({ runCommand })

function onScriptKeydown(ev) {
  if ((ev.metaKey || ev.ctrlKey) && ev.key === 'Enter') {
    ev.preventDefault()
    runScript()
  }
}

// Ctrl+U clears whatever is half-typed so the command runs alone.
function runQuickCommand(cmd) {
  if (status.value !== 'ready') return
  term?.scrollToBottom()
  queueInput(`\x15${cmd}\r`)
  term?.focus()
}

function addCustomCommand() {
  const cmd = newCommand.value.trim()
  newCommand.value = ''
  if (!cmd || customCommands.value.includes(cmd)) return
  customCommands.value = [...customCommands.value, cmd]
  saveCustomTerminalCommands(customCommands.value)
}

function removeCustomCommand(cmd) {
  customCommands.value = customCommands.value.filter((entry) => entry !== cmd)
  saveCustomTerminalCommands(customCommands.value)
}

function queueInput(data) {
  if (data) inputBuf += data
  if (!inputBuf) return
  if (shouldFlushNow(inputBuf)) {
    flushInput()
    return
  }
  if (inputFlushTimer) return
  inputFlushTimer = window.setTimeout(() => {
    inputFlushTimer = 0
    flushInput()
  }, 12)
}

async function sendResize() {
  if (!sessionId.value || !fitAddon || closed) return
  try {
    fitAddon.fit()
    const dims = fitAddon.proposeDimensions?.() || null
    const cols = dims?.cols || term?.cols || 120
    const rows = dims?.rows || term?.rows || 32
    await apiSend('POST', `/api/terminal/sessions/${sessionId.value}/resize`, { cols, rows })
  } catch (_) {}
}

function onWinResize() {
  if (resizeTimer) clearTimeout(resizeTimer)
  resizeTimer = setTimeout(() => {
    resizeTimer = null
    sendResize()
  }, 80)
}

function teardownIo() {
  closed = true
  stopOutputStream()
  if (writeFrame) {
    cancelAnimationFrame(writeFrame)
    writeFrame = 0
  }
  writeQueue = []
  if (resizeTimer) clearTimeout(resizeTimer)
  if (inputFlushTimer) clearTimeout(inputFlushTimer)
  hostObserver?.disconnect()
  hostObserver = null
  themeObserver?.disconnect()
  themeObserver = null
  window.removeEventListener('resize', onWinResize)
  window.removeEventListener('keydown', onFindShortcut, true)
  hostEl.value?.removeEventListener('keydown', onHostKeyDown, true)
  hostEl.value?.removeEventListener('compositionstart', onImeNoise, true)
  hostEl.value?.removeEventListener('compositionupdate', onImeNoise, true)
  hostEl.value?.removeEventListener('compositionend', onImeNoise, true)
  hostEl.value?.removeEventListener('beforeinput', onBeforeInput, true)
}

async function closeSession() {
  teardownIo()
  const id = sessionId.value
  sessionId.value = ''
  if (id) {
    try {
      await apiSend('DELETE', `/api/terminal/sessions/${id}`)
    } catch (_) {}
  }
  if (term) {
    term.dispose()
    term = null
  }
  emit('close')
}

onMounted(async () => {
  try {
    const created = await apiSend('POST', '/api/terminal/sessions', {
      server_key: props.serverKey,
      cols: 120,
      rows: 32,
    })
    sessionId.value = created.session_id
    cwdLabel.value = typeof created.cwd === 'string' ? created.cwd : ''
    status.value = 'ready'

    term = new Terminal({
      allowProposedApi: true,
      cursorBlink: true,
      fontSize: 13,
      fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace',
      scrollback: 4000,
      theme: terminalThemeFromDocument(),
    })
    fitAddon = new FitAddon()
    searchAddon = new SearchAddon()
    // busybox `clear` sends only ESC[H ESC[J (no ESC[3J), so the scrollback survived it.
    term.parser.registerCsiHandler({ final: 'J' }, (params) => {
      const buf = term.buffer.active
      if (!params[0] && buf.type === 'normal' && buf.cursorX === 0 && buf.cursorY === 0) term.write('\x1b[3J')
      return false
    })
    term.loadAddon(fitAddon)
    term.loadAddon(searchAddon)
    searchAddon.onDidChangeResults(({ resultIndex: index, resultCount: count }) => {
      resultIndex.value = index
      resultCount.value = count
    })
    term.open(hostEl.value)
    fitAddon.fit()
    applyEnglishImeAttrs(hostEl.value)
    term.element?.addEventListener('focusin', () => applyEnglishImeAttrs(hostEl.value))
    term.focus()
    term.onData(onPtyData)
    hostEl.value.addEventListener('keydown', onHostKeyDown, true)
    hostEl.value.addEventListener('compositionstart', onImeNoise, true)
    hostEl.value.addEventListener('compositionupdate', onImeNoise, true)
    hostEl.value.addEventListener('compositionend', onImeNoise, true)
    hostEl.value.addEventListener('beforeinput', onBeforeInput, true)
    hostEl.value.addEventListener('mousedown', () => term?.focus())
    window.addEventListener('resize', onWinResize)
    window.addEventListener('keydown', onFindShortcut, true)
    hostObserver = new ResizeObserver(() => onWinResize())
    hostObserver.observe(hostEl.value)
    themeObserver = new MutationObserver(() => applyTerminalTheme())
    themeObserver.observe(document.documentElement, {
      attributes: true,
      attributeFilter: ['data-theme', 'data-surface', 'data-primary', 'style'],
    })
    await sendResize()
    startOutputStream()
    const first = pendingCommand
    pendingCommand = ''
    runCommand(first)
  } catch (err) {
    status.value = 'error'
    showToast('failure', translateApiError(err))
    emit('close')
  }
})

// A hidden tab releases its php-fpm worker; `since=offset` resumes without losing output.
onDeactivated(stopOutputStream)
onActivated(startOutputStream)

onBeforeUnmount(() => {
  teardownIo()
  if (sessionId.value) {
    apiSend('DELETE', `/api/terminal/sessions/${sessionId.value}`).catch(() => {})
    sessionId.value = ''
  }
  if (term) {
    term.dispose()
    term = null
  }
})
</script>

<template>
  <section
    ref="panelEl"
    class="terminal-panel"
    :class="{ 'terminal-panel-page': page }"
    data-tour="docker-terminal"
  >
    <div class="terminal-panel-header">
      <div class="terminal-panel-copy">
        <h3 v-if="!page">{{ title || $t('terminal.title') }}</h3>
        <p class="terminal-hint">
          {{ $t('terminal.hint') }}
          <template v-if="cwdLabel">
            <span class="terminal-hint-sep" aria-hidden="true">·</span>
            <code>{{ cwdLabel }}</code>
          </template>
        </p>
      </div>
      <div class="terminal-panel-actions">
        <Tag v-if="!page && status !== 'ready'" :severity="statusSeverity()" :value="$t(statusLabelKey())" />
        <Button
          v-if="!page"
          type="button"
          :label="$t('terminal.close')"
          severity="secondary"
          outlined
          size="small"
          @click="closeSession"
        />
      </div>
    </div>
    <div class="terminal-screen">
      <div class="terminal-toolbar">
        <div class="terminal-tools">
          <Button
            v-if="data.servers?.[serverKey]?.has_artisan"
            type="button"
            icon="pi pi-list"
            label="Artisan"
            severity="secondary"
            :text="!artisanOpen"
            size="small"
            :aria-expanded="artisanOpen"
            :disabled="status !== 'ready'"
            @click="toggleArtisan"
          />
          <Button
            type="button"
            icon="pi pi-align-left"
            :label="$t('terminal.script_toggle')"
            severity="secondary"
            :text="!scriptOpen"
            size="small"
            :aria-expanded="scriptOpen"
            :disabled="status !== 'ready'"
            @click="scriptOpen = !scriptOpen; artisanOpen = false"
          />
        </div>
        <form class="terminal-search" @submit.prevent>
          <InputText
            ref="searchInputEl"
            v-model="searchQuery"
            class="terminal-search-input"
            type="search"
            :placeholder="$t('terminal.search_placeholder')"
            autocomplete="off"
            @keydown="onSearchKeydown"
          />
          <span
            v-if="searchQuery"
            class="terminal-search-count"
            :class="{ 'is-empty': resultCount === 0 }"
          >{{
            resultCount === 0
              ? $t('terminal.search_none')
              : resultIndex >= 0
                ? `${resultIndex + 1}/${resultCount}`
                : String(resultCount)
          }}</span>
          <Button
            type="button"
            icon="pi pi-chevron-up"
            severity="secondary"
            text
            rounded
            size="small"
            :disabled="!searchQuery"
            :aria-label="$t('terminal.search_prev')"
            :title="$t('terminal.search_prev')"
            @click="runSearch('previous')"
          />
          <Button
            type="button"
            icon="pi pi-chevron-down"
            severity="secondary"
            text
            rounded
            size="small"
            :disabled="!searchQuery"
            :aria-label="$t('terminal.search_next')"
            :title="$t('terminal.search_next')"
            @click="runSearch('next')"
          />
        </form>
      </div>
      <div class="terminal-quick" :aria-label="$t('terminal.quick_label')">
        <Button
          v-for="cmd in presetCommands"
          :key="`preset:${cmd}`"
          type="button"
          class="terminal-quick-cmd"
          :label="cmd"
          severity="secondary"
          outlined
          size="small"
          :disabled="status !== 'ready'"
          @click="runQuickCommand(cmd)"
        />
        <span v-for="cmd in customCommands" :key="`custom:${cmd}`" class="terminal-quick-custom">
          <Button
            type="button"
            class="terminal-quick-cmd"
            :label="cmd"
            size="small"
            outlined
            :disabled="status !== 'ready'"
            @click="runQuickCommand(cmd)"
          />
          <Button
            type="button"
            icon="pi pi-times"
            severity="secondary"
            text
            rounded
            size="small"
            :aria-label="$t('terminal.quick_remove', { cmd })"
            :title="$t('terminal.quick_remove', { cmd })"
            @click="removeCustomCommand(cmd)"
          />
        </span>
        <form class="terminal-quick-add" @submit.prevent="addCustomCommand">
          <InputText
            v-model="newCommand"
            class="terminal-quick-input"
            size="small"
            :placeholder="$t('terminal.quick_add_placeholder')"
            :aria-label="$t('terminal.quick_add_placeholder')"
            autocomplete="off"
          />
          <Button
            type="submit"
            icon="pi pi-plus"
            severity="secondary"
            text
            rounded
            size="small"
            :disabled="!newCommand.trim()"
            :aria-label="$t('terminal.quick_add')"
            :title="$t('terminal.quick_add')"
          />
        </form>
      </div>
      <ArtisanPanel v-if="artisanSeen" v-show="artisanOpen" :server-key="serverKey" @run="runArtisan" />
      <form v-if="scriptOpen" class="terminal-script" @submit.prevent="runScript">
        <Textarea
          v-model="scriptText"
          class="terminal-script-input"
          rows="6"
          spellcheck="false"
          autocomplete="off"
          :placeholder="$t('terminal.script_placeholder')"
          :aria-label="$t('terminal.script_toggle')"
          @keydown="onScriptKeydown"
        />
        <div class="terminal-script-actions">
          <small>{{ $t('terminal.script_hint') }}</small>
          <Button
            type="submit"
            icon="pi pi-play"
            :label="$t('terminal.script_run')"
            size="small"
            :loading="scriptSending"
            :disabled="status !== 'ready' || !scriptText.trim()"
          />
        </div>
      </form>
      <div ref="hostEl" class="terminal-host" lang="en" />
    </div>
  </section>
</template>
