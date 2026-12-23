<script setup>
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import SelectButton from 'primevue/selectbutton'
import { apiSend } from '../api'
import JsonTree from '../components/JsonTree.vue'
import { useManager } from '../composables/useManager'
import {
  DATA_TOOLS,
  DATA_TOOL_GROUPS,
  DATA_TOOLS_LAST_KEY,
  JsonNum,
  batchLines,
  bigNumberPaths,
  decodeEntities,
  diffJson,
  encodeEntities,
  extractHtml,
  formatHtml,
  formatXml,
  handOffToDataTools,
  handOffToPhpRun,
  htmlToJson,
  jsonPath,
  jsonToXml,
  parseJson,
  stringifyJson,
  unescapeJson,
  xmlToJson,
  xpathQuery,
} from '../lib/dataTools'
import {
  buildCurl,
  canonicalString,
  convertTimes,
  csvToJson,
  decodeBase64,
  decodeJwt,
  decodeUrl,
  formatDate,
  encodeBase64,
  generateIds,
  generateLaravelRules,
  generatePhpClasses,
  generateTypeScript,
  hmac,
  inferSchema,
  jsonToCsv,
  jsonToQuery,
  jsonToSql,
  nextCronRuns,
  parseCron,
  parseUrls,
  queryToJson,
  sqlTableToJson,
  validateSchema,
  verifyJwt,
} from '../lib/dataConverters'
import { sampleFor } from '../lib/dataToolSamples'
import { filterDiffChanges, filterJsonTree, filterTableRows } from '../lib/jsonSearch'
import { filterPalette } from '../lib/paletteSearch'
import { QR_LEVELS, makeQr, qrPngBlob, readQr } from '../lib/qr'
import { removeTab, routeTabs, useTabActive } from '../lib/routeTabs'

const MonacoEditor = defineAsyncComponent(() => import('../components/MonacoEditor.vue'))
const MonacoDiff = defineAsyncComponent(() => import('../components/MonacoDiff.vue'))

const STORAGE_PREFIX = 'data-tools:'
const MAX_FILE_BYTES = 5 * 1024 * 1024
const DEFAULTS = {
  'json-format': { indent: 2, sortKeys: false, repair: true },
  'json-tree': {},
  'json-escape': { direction: 'unescape', format: true, minify: true },
  'json-diff': {},
  'json-path': { query: '$', paths: false },
  'json-schema': { mode: 'infer' },
  'json-php': { direction: 'json-php' },
  'json-serialize': { direction: 'json-serialize' },
  'json-yaml': { direction: 'json-yaml' },
  'json-csv': { direction: 'json-csv', delimiter: 'auto' },
  'json-query': { direction: 'json-query' },
  'json-codegen': { target: 'php', root: 'Root' },
  'json-curl': { method: 'POST', url: '', headers: '', json: true },
  'json-sql': { direction: 'json-sql', table: 'items' },
  'json-hmac': { algorithm: 'SHA-256', canonical: 'query', encoding: 'hex', skipEmpty: false },
  'json-jwt': {},
  'json-base64': { codec: 'base64', direction: 'decode', urlSafe: false },
  'json-time': {},
  'text-hash': {},
  'text-id': { kind: 'uuid4', count: 10, length: 32, alphabet: 'alnum' },
  'xml-format': { indent: 2 },
  'xml-json': { direction: 'xml-json', indent: 2 },
  'xml-xpath': { query: '//*' },
  'xml-xsd': {},
  'html-format': { indent: 2, view: 'code' },
  'html-json': { mode: 'tree' },
  'html-extract': { mode: 'links', selector: '' },
  'html-entities': { direction: 'decode' },
  'text-diff': { ignoreSpace: false, inline: false },
  'text-cron': {},
  'text-url': {},
  'md-preview': { view: 'preview' },
  'text-regex': { pattern: '/(\\d+)/u', mode: 'match', replacement: '' },
  'qr-make': { level: 'M' },
  'qr-read': {},
}
const DIRECTIONS = {
  'json-escape': ['unescape', 'escape'],
  'json-php': ['json-php', 'php-json'],
  'json-serialize': ['json-serialize', 'serialize-json'],
  'json-yaml': ['json-yaml', 'yaml-json'],
  'json-csv': ['json-csv', 'csv-json'],
  'json-query': ['json-query', 'query-json'],
  'json-sql': ['json-sql', 'sql-json'],
  'json-base64': ['decode', 'encode'],
  'xml-json': ['xml-json', 'json-xml'],
  'html-entities': ['decode', 'encode'],
}
const SERVER_OPS = new Set(['json-php', 'php-json', 'json-serialize', 'serialize-json'])
const SERVER_TOOLS = new Set(['xml-xsd', 'text-regex', 'text-hash'])
// Tools that need no pasted input (the generator) and the one that is its own editor (the text diff).
const NO_INPUT = new Set(['text-id'])
// Tools whose input is a picture instead of text; it stays in memory only.
const IMAGE_INPUT = new Set(['qr-read'])
// Single-value tools that can run once per input line ("One per line").
const BATCH_TOOLS = new Set(['json-format', 'json-escape', 'json-jwt', 'json-base64', 'html-entities', 'text-hash', 'qr-make'])
// ponytail: text-hash makes one server call per line; raise only with a batch endpoint.
const BATCH_MAX = { 'text-hash': 100 }
const EXTENSIONS = { json: 'json', xml: 'xml', html: 'html', php: 'php', yaml: 'yaml', typescript: 'ts', shell: 'sh', sql: 'sql' }

const route = useRoute()
const router = useRouter()
const { t, locale } = useI18n()
const { showToast, translateApiError } = useManager()

const tool = computed(() => (DEFAULTS[route.params.tool] ? String(route.params.tool) : 'json-format'))
const state = reactive({ input: '', input2: '', opts: {} })
// The HMAC secret stays in memory only; it never lands in localStorage.
const secret = ref('')
// Bumped by "Generate again" so the generator runs with the same options.
const nonce = ref(0)
const diffChanges = ref(null)
const qrImage = ref(null)

function setQrImage(file) {
  if (!file?.type?.startsWith('image/')) {
    if (file) showToast('failure', t('data_tools.err.qr_not_image'))
    return
  }
  if (qrImage.value) URL.revokeObjectURL(qrImage.value.url)
  qrImage.value = { blob: file, url: URL.createObjectURL(file), name: file.name || '' }
}

function clearQrImage() {
  if (qrImage.value) URL.revokeObjectURL(qrImage.value.url)
  qrImage.value = null
}

// ⌘V / Ctrl+V of a screenshot while the QR reader is open.
function onPaste(event) {
  if (tool.value !== 'qr-read') return
  const file = [...(event.clipboardData?.files || [])].find((f) => f.type.startsWith('image/'))
  if (!file) return
  event.preventDefault()
  setQrImage(file)
}
// Full screen: only the editor panes cover the window; an unclaimed Esc (Monaco claims its own) collapses it.
const expanded = ref(false)
const tabActive = useTabActive()
function onKeydown(event) {
  if (event.key === 'Escape' && expanded.value && tabActive.value && !event.defaultPrevented) expanded.value = false
}
watch(expanded, (value) => {
  document.body.style.overflow = value ? 'hidden' : ''
})

// Folder file list width: drag its right edge, or arrow keys on the handle.
const mdListWidth = ref(232)
let mdDrag = null
function mdListClamp(width, handle) {
  return Math.round(Math.min(Math.max(width, 160), Math.max(160, handle.parentElement.clientWidth - 240)))
}
function mdResizeStart(event) {
  event.currentTarget.setPointerCapture(event.pointerId)
  mdDrag = event.clientX - mdListWidth.value
}
function mdResizeMove(event) {
  if (mdDrag !== null) mdListWidth.value = mdListClamp(event.clientX - mdDrag, event.currentTarget)
}
function mdResizeEnd() {
  mdDrag = null
}
function mdResizeKey(event, step) {
  mdListWidth.value = mdListClamp(mdListWidth.value + step, event.currentTarget)
}

onMounted(() => {
  document.addEventListener('paste', onPaste)
  window.addEventListener('keydown', onKeydown)
})
onBeforeUnmount(() => {
  document.removeEventListener('paste', onPaste)
  window.removeEventListener('keydown', onKeydown)
  if (expanded.value) document.body.style.overflow = ''
  clearQrImage()
})

function load(id) {
  let saved = {}
  try {
    saved = JSON.parse(localStorage.getItem(STORAGE_PREFIX + id) || '{}') || {}
  } catch {
    saved = {}
  }
  state.input = typeof saved.input === 'string' ? saved.input : ''
  state.input2 = typeof saved.input2 === 'string' ? saved.input2 : ''
  state.opts = { ...DEFAULTS[id], ...(saved.opts || {}) }
  try {
    localStorage.setItem(DATA_TOOLS_LAST_KEY, id)
  } catch {
    /* private window */
  }
}
watch(tool, load, { immediate: true })
// Another page handed data over (handOffToDataTools): re-read it even if this tab was already open.
watch(
  () => route.query.load,
  (value, old) => {
    if (value && value !== old) load(tool.value)
  },
)

let saveTimer = null
watch(
  state,
  () => {
    clearTimeout(saveTimer)
    const id = tool.value
    const snapshot = JSON.stringify({ input: state.input, input2: state.input2, opts: state.opts })
    saveTimer = setTimeout(() => {
      try {
        localStorage.setItem(STORAGE_PREFIX + id, snapshot)
      } catch {
        /* quota: a huge paste just isn't remembered */
      }
    }, 400)
  },
  { deep: true },
)

const search = ref('')
const toolItems = computed(() =>
  DATA_TOOLS.map((item) => ({ ...item, label: t(`data_tools.tool.${item.id}`), hint: t(`data_tools.group.${item.group}`) })),
)
const groups = computed(() => {
  const visible = new Set(filterPalette(toolItems.value, search.value, toolItems.value.length).map((item) => item.id))
  return DATA_TOOL_GROUPS.map((group) => ({
    id: group,
    label: t(`data_tools.group.${group}`),
    items: toolItems.value.filter((item) => item.group === group && visible.has(item.id)),
  })).filter((group) => group.items.length)
})

// The open group's tools; a search lists matches from every group instead.
const openGroup = ref('json')
watch(tool, (id) => (openGroup.value = DATA_TOOLS.find((item) => item.id === id)?.group || 'json'), { immediate: true })
const groupTabs = computed(() => DATA_TOOL_GROUPS.map((id) => ({ id, label: t(`data_tools.group.${id}`) })))
const pills = computed(() => (search.value.trim() ? groups.value.flatMap((group) => group.items) : toolItems.value.filter((item) => item.group === openGroup.value)))

// The list switches the tool inside this tab; ⌘K opens tools in tabs of their own.
async function switchTool(id) {
  if (id === tool.value) return
  const current = route.path
  await router.push({ name: 'data-tool', params: { tool: id } })
  routeTabs.value = removeTab(routeTabs.value, current).list
}

const indentOptions = computed(() => [
  { value: 2, label: t('data_tools.indent_spaces', { n: 2 }) },
  { value: 4, label: t('data_tools.indent_spaces', { n: 4 }) },
  { value: 'tab', label: 'Tab' },
  { value: 0, label: t('data_tools.minify') },
])
const choice = (values, prefix) => values.map((value) => ({ value, label: t(`data_tools.${prefix}.${value}`) }))
const directionOptions = computed(() => choice(DIRECTIONS[tool.value] || [], 'direction'))
const showIndent = computed(() => ['json-format', 'xml-format', 'html-format'].includes(tool.value) || (tool.value === 'xml-json' && state.opts.direction === 'json-xml'))
const methodOptions = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'].map((value) => ({ value, label: value }))
const idKindOptions = ['uuid4', 'uuid7', 'ulid', 'random'].map((value) => ({ value, label: value === 'random' ? 'Random' : value.toUpperCase().replace(/(\d)$/, ' v$1') }))
const alphabetOptions = computed(() => choice(['alnum', 'hex', 'symbols'], 'alphabet'))
const algorithmOptions = ['SHA-256', 'SHA-512', 'SHA-1', 'SHA-384'].map((value) => ({ value, label: value }))
const delimiterOptions = computed(() => [
  { value: 'auto', label: t('data_tools.delimiter_auto') },
  { value: ',', label: ', (comma)' },
  { value: ';', label: '; (semicolon)' },
  { value: '\t', label: 'Tab' },
])

const twoInputs = computed(() => tool.value === 'json-diff' || tool.value === 'xml-xsd' || (tool.value === 'json-schema' && state.opts.mode === 'validate'))
const inputLabels = computed(
  () =>
    ({
      'json-diff': ['A', 'B'],
      'json-schema': ['JSON', 'Schema'],
      'xml-xsd': ['XML', 'XSD'],
      'qr-read': [t('data_tools.qr_image'), ''],
    })[tool.value] || [t('data_tools.input'), ''],
)
const inputLanguage = computed(() => {
  const d = state.opts.direction
  const byTool = {
    'json-escape': 'plaintext',
    'json-php': d === 'json-php' ? 'json' : 'php',
    'json-serialize': d === 'json-serialize' ? 'json' : 'plaintext',
    'json-yaml': d === 'json-yaml' ? 'json' : 'yaml',
    'json-csv': d === 'json-csv' ? 'json' : 'plaintext',
    'json-query': d === 'json-query' ? 'json' : 'plaintext',
    'json-hmac': state.opts.canonical === 'raw' ? 'plaintext' : 'json',
    'json-jwt': 'plaintext',
    'json-base64': 'plaintext',
    'json-time': 'plaintext',
    'xml-format': 'xml',
    'xml-json': d === 'xml-json' ? 'xml' : 'json',
    'xml-xpath': 'xml',
    'xml-xsd': 'xml',
    'html-format': 'html',
    'html-json': 'html',
    'html-extract': 'html',
    'html-entities': 'plaintext',
    'text-hash': 'plaintext',
    'text-regex': 'plaintext',
    'text-cron': 'shell',
    'text-url': 'plaintext',
    'md-preview': 'markdown',
    'json-sql': d === 'json-sql' ? 'json' : 'plaintext',
  }
  return byTool[tool.value] || 'json'
})
const input2Language = computed(() => (tool.value === 'xml-xsd' ? 'xml' : 'json'))

function describe(error) {
  const prefix = error?.side && error.side !== 'A' ? `${error.side}: ` : ''
  if (error?.code) {
    const { line, col } = error.params || {}
    const where = line ? ` (${t('data_tools.at', { line, col: col ?? 1 })})` : ''
    return prefix + t(`data_tools.err.${error.code}`, error.params || {}) + where
  }
  if (error?.payload) return prefix + translateApiError(error)
  return prefix + (error?.message || String(error))
}

/** Strict first; if only the lenient parser can read it, say we repaired it. `side` names the input in messages. */
function readJson(text, warnings, side = '') {
  try {
    return parseJson(text).value
  } catch (strictError) {
    try {
      const value = parseJson(text, { lenient: true }).value
      warnings.push(t('data_tools.repaired', { side: side ? ` ${side}` : '' }))
      return value
    } catch {
      strictError.side = side || 'A'
      throw strictError
    }
  }
}

function noteBigNumbers(value, warnings) {
  const paths = bigNumberPaths(value)
  if (paths.length) warnings.push(t('data_tools.big_numbers', { count: paths.length, example: paths[0] }, paths.length))
}

// YAML keeps big integers exact as BigInt; JsonNum is our own carrier for the same thing.
function toYamlValue(v) {
  if (v instanceof JsonNum) return /^-?\d+$/.test(v.raw) ? BigInt(v.raw) : Number(v.raw)
  if (Array.isArray(v)) return v.map(toYamlValue)
  if (v && typeof v === 'object') return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, toYamlValue(x)]))
  return v
}
function fromYamlValue(v) {
  if (typeof v === 'bigint') return Number.isSafeInteger(Number(v)) ? Number(v) : new JsonNum(String(v))
  if (v instanceof Date) return v.toISOString()
  if (Array.isArray(v)) return v.map(fromYamlValue)
  if (v && typeof v === 'object') return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, fromYamlValue(x)]))
  return v
}

function yamlError(error) {
  const pos = error?.linePos?.[0]
  const wrapped = new Error(error?.message)
  wrapped.code = 'yaml_invalid'
  wrapped.params = { detail: String(error?.message || '').split('\n')[0], ...(pos ? { line: pos.line, col: pos.col } : {}) }
  wrapped.side = 'A'
  return wrapped
}

const isRow = (v) => v !== null && typeof v === 'object' && !Array.isArray(v) && !(v instanceof JsonNum)

async function runTool(id, input, input2, o) {
  const warnings = []
  const info = []
  const done = (extra) => ({ kind: 'text', language: 'json', warnings, info, ...extra })
  const json = (value) => done({ text: stringifyJson(value), value })
  switch (id) {
    case 'json-format': {
      let value
      if (o.repair) value = readJson(input, warnings)
      else {
        try {
          value = parseJson(input).value
        } catch (error) {
          try {
            parseJson(input, { lenient: true })
            error.hint = t('data_tools.repair_hint')
          } catch {
            /* really broken */
          }
          error.side = 'A'
          throw error
        }
      }
      noteBigNumbers(value, warnings)
      return done({ text: stringifyJson(value, { indent: o.indent, sortKeys: o.sortKeys }), value })
    }
    case 'json-tree': {
      const value = readJson(input, warnings)
      noteBigNumbers(value, warnings)
      return done({ kind: 'tree', value, text: stringifyJson(value) })
    }
    case 'json-escape': {
      if (o.direction === 'escape') {
        let source = input
        if (o.minify) {
          try {
            source = stringifyJson(parseJson(input).value, { indent: 0 })
          } catch {
            /* not JSON: escape the text as it is */
          }
        }
        return done({ text: JSON.stringify(source), language: 'plaintext' })
      }
      const { text, levels } = unescapeJson(input)
      if (typeof text !== 'string') return json(text)
      if (levels > 1) info.push(t('data_tools.unescaped_levels', { n: levels }))
      if (o.format) {
        try {
          return json(parseJson(text).value)
        } catch {
          /* plain text after unescaping */
        }
      }
      return done({ text, language: 'plaintext' })
    }
    case 'json-diff': {
      if (!input2.trim()) return null
      const changes = diffJson(readJson(input, warnings, 'A'), readJson(input2, warnings, 'B'))
      return done({ kind: 'diff', changes, text: changes.map((c) => `${c.kind} ${c.path}`).join('\n') })
    }
    case 'json-path': {
      const value = readJson(input, warnings)
      const matches = jsonPath(value, o.query || '$')
      info.push(t('data_tools.matches', { count: matches.length }, matches.length))
      return json(o.paths ? Object.fromEntries(matches.map((m) => [m.path, m.value])) : matches.map((m) => m.value))
    }
    case 'json-schema': {
      if (o.mode === 'infer') return json(inferSchema(readJson(input, warnings)))
      if (!input2.trim()) return null
      const errors = validateSchema(readJson(input, warnings, 'A'), readJson(input2, warnings, 'B'))
      const issues = errors.map((e) => ({ where: e.path, message: t(`data_tools.schema.${e.code}`, e.params || {}) }))
      return done({ kind: 'issues', issues, text: issues.map((i) => `${i.where}: ${i.message}`).join('\n') })
    }
    case 'json-php':
    case 'json-serialize': {
      const op = o.direction
      const payload = await apiSend('POST', '/api/data-tools/convert', { op, input })
      const output = String(payload.output ?? '')
      if (op === 'php-json' || op === 'serialize-json') return json(parseJson(output).value)
      return done({ text: output, language: op === 'json-php' ? 'php' : 'plaintext' })
    }
    case 'json-yaml': {
      const YAML = await import('yaml')
      if (o.direction === 'json-yaml') return done({ text: YAML.stringify(toYamlValue(readJson(input, warnings))), language: 'yaml' })
      let parsed
      try {
        parsed = YAML.parse(input, { intAsBigInt: true })
      } catch (error) {
        throw yamlError(error)
      }
      return json(fromYamlValue(parsed))
    }
    case 'json-csv':
      if (o.direction === 'json-csv') return done({ text: jsonToCsv(readJson(input, warnings), { delimiter: o.delimiter }), language: 'plaintext', ext: 'csv' })
      return json(csvToJson(input, { delimiter: o.delimiter }))
    case 'json-query':
      if (o.direction === 'json-query') return done({ text: jsonToQuery(readJson(input, warnings)), language: 'plaintext' })
      return json(queryToJson(input))
    case 'json-codegen': {
      const value = readJson(input, warnings)
      const root = o.root?.trim() || 'Root'
      if (o.target === 'ts') return done({ text: generateTypeScript(value, root), language: 'typescript' })
      if (o.target === 'laravel') return done({ text: generateLaravelRules(value), language: 'php' })
      return done({ text: generatePhpClasses(value, root), language: 'php' })
    }
    case 'json-curl': {
      let body = input
      try {
        body = stringifyJson(parseJson(input).value, { indent: 0 })
      } catch {
        /* not JSON: send the body as typed */
      }
      return done({ text: buildCurl({ method: o.method, url: o.url, headers: o.headers, json: o.json, body }), language: 'shell' })
    }
    case 'json-sql':
      if (o.direction === 'sql-json') return json(sqlTableToJson(input))
      return done({ text: jsonToSql(readJson(input, warnings), o.table?.trim() || 'items'), language: 'sql' })
    case 'text-url':
      return json(parseUrls(input))
    case 'text-cron': {
      info.push(t('data_tools.cron_tz', { tz: Intl.DateTimeFormat().resolvedOptions().timeZone }))
      return done({ text: input.split('\n').filter((l) => l.trim() && !/^\s*(#|[A-Za-z_]\w*\s*=)/.test(l)).map(explainCron).join('\n\n'), language: 'plaintext' })
    }
    case 'json-hmac': {
      if (!secret.value) return done({ text: '', language: 'plaintext', info: [t('data_tools.need_secret')] })
      const message = canonicalString(input, o.canonical, { skipEmpty: o.skipEmpty })
      const signature = await hmac(message, secret.value, o.algorithm, o.encoding)
      return done({ text: signature, language: 'plaintext', before: [{ label: t('data_tools.hmac_string'), text: message }] })
    }
    case 'json-jwt': {
      const { header, payload, signature, times, expired } = decodeJwt(input)
      for (const [claim, date] of Object.entries(times)) info.push(`${claim}: ${date}`)
      if (expired !== null) (expired ? warnings : info).push(t(expired ? 'data_tools.jwt_expired' : 'data_tools.jwt_valid'))
      if (secret.value) {
        const ok = await verifyJwt(input, secret.value)
        if (ok === null) info.push(t('data_tools.jwt_sig_unsupported', { alg: String(header?.alg ?? '?') }))
        else (ok ? info : warnings).push(t(ok ? 'data_tools.jwt_sig_ok' : 'data_tools.jwt_sig_bad'))
      }
      return json({ header, payload, signature })
    }
    case 'json-base64': {
      if (o.direction === 'encode') return done({ text: o.codec === 'url' ? encodeURIComponent(input) : encodeBase64(input, { urlSafe: o.urlSafe }), language: 'plaintext' })
      const text = o.codec === 'url' ? decodeUrl(input.trim()) : decodeBase64(input)
      try {
        return json(parseJson(text).value)
      } catch {
        return done({ text, language: 'plaintext' })
      }
    }
    case 'json-time': {
      const rows = convertTimes(input)
      const width = Math.max(...rows.map((r) => r.input.length))
      const text = rows.map((r) => `${r.input.padEnd(width)}  →  ${r.ok ? `${r.local}   ${r.utc}   ${r.seconds}   ${r.millis}` : t('data_tools.time_unreadable')}`).join('\n')
      return done({ text, language: 'plaintext', value: rows.map(({ input: raw, local, utc, seconds, millis }) => ({ input: raw, local, utc, seconds, millis })) })
    }
    case 'text-hash': {
      const payload = await apiSend('POST', '/api/data-tools/convert', { op: 'hash', input })
      const hashes = Object.entries(JSON.parse(payload.output || '{}'))
      return done({ text: hashes.map(([algo, hash]) => `${algo.padEnd(7)} ${hash}`).join('\n'), language: 'plaintext', value: hashes.map(([algorithm, hash]) => ({ algorithm, hash })) })
    }
    case 'qr-make': {
      const qr = await makeQr(input, o.level)
      info.push(`${qr.size}×${qr.size}`)
      return done({ kind: 'qr', qr })
    }
    case 'qr-read': {
      const texts = await readQr(qrImage.value.blob)
      if (!texts.length) throw Object.assign(new Error('qr_not_found'), { code: 'qr_not_found' })
      if (texts.length > 1) info.push(t('data_tools.qr_found', { count: texts.length }, texts.length))
      return done({ text: texts.join('\n'), language: 'plaintext' })
    }
    case 'text-id':
      return done({ text: generateIds(o.kind, o.count, { length: o.length, alphabet: o.alphabet }).join('\n'), language: 'plaintext' })
    case 'text-regex': {
      const extra = JSON.stringify({ pattern: o.pattern, mode: o.mode, replacement: o.replacement })
      const payload = await apiSend('POST', '/api/data-tools/convert', { op: 'regex', input, extra })
      const report = JSON.parse(payload.output || '{}')
      info.push(t(o.mode === 'replace' ? 'data_tools.replaced' : 'data_tools.matches', { count: report.count }, report.count))
      if (o.mode === 'replace') return done({ text: report.output, language: 'plaintext' })
      return json(report.matches)
    }
    case 'xml-format':
      return done({ text: formatXml(input, { indent: o.indent }), language: 'xml' })
    case 'xml-json':
      if (o.direction === 'json-xml') return done({ text: jsonToXml(readJson(input, warnings), { indent: o.indent }), language: 'xml' })
      return json(xmlToJson(input))
    case 'xml-xpath': {
      const { count, items } = xpathQuery(input, o.query || '/')
      info.push(t('data_tools.matches', { count }, count))
      return done({ text: items.join('\n\n'), language: 'xml' })
    }
    case 'xml-xsd': {
      if (!input2.trim()) return null
      const payload = await apiSend('POST', '/api/data-tools/convert', { op: 'xml-xsd', input, extra: input2 })
      const report = JSON.parse(payload.output || '{}')
      const issues = (report.errors || []).map((e) => ({ where: t('data_tools.line', { line: e.line }), message: e.message }))
      return done({ kind: 'issues', issues, text: issues.map((i) => `${i.where}: ${i.message}`).join('\n') })
    }
    case 'html-format': {
      const text = formatHtml(input, { indent: o.indent })
      return done(o.view === 'preview' ? { kind: 'html', html: input, text, language: 'html' } : { text, language: 'html' })
    }
    case 'html-json':
      return json(htmlToJson(input, o.mode))
    case 'html-extract': {
      const out = extractHtml(input, o.mode, o.selector)
      if (typeof out === 'string') return done({ text: out, language: 'plaintext' })
      info.push(t('data_tools.matches', { count: out.length }, out.length))
      return json(out)
    }
    case 'md-preview': {
      const { marked } = await import('marked')
      const html = marked.parse(input, { gfm: true })
      return done(o.view === 'preview' ? { kind: 'html', html: markdownPage(html), text: html, language: 'html' } : { text: html, language: 'html' })
    }
    case 'html-entities':
      return done({ text: o.direction === 'encode' ? encodeEntities(input) : decodeEntities(input), language: o.direction === 'encode' ? 'html' : 'plaintext' })
    default:
      return null
  }
}

/** Runs a single-value tool on each line; a bad line becomes a warning instead of failing the rest. */
async function runLines(id, input, o) {
  const max = BATCH_MAX[id] || 500
  const { lines, more } = batchLines(input, max)
  const warnings = more ? [t('data_tools.lines_more', { max, more })] : []
  const ok = []
  let firstError = null
  for (const line of lines) {
    const where = t('data_tools.line', { line: line.n })
    try {
      const out = await runTool(id, line.text, '', o)
      if (!out) continue
      for (const w of out.warnings || []) warnings.push(`${where}: ${w}`)
      ok.push({ line, out })
    } catch (error) {
      firstError ??= Object.assign(error, { params: { ...error.params, line: line.n } })
      warnings.push(`${where}: ${describe(error)}`)
    }
  }
  if (!ok.length && firstError) throw firstError
  const info = [t('data_tools.lines_count', { count: ok.length }, ok.length)]
  if (id === 'qr-make') return { kind: 'qr-list', warnings, info, items: ok.map(({ line, out }) => ({ n: line.n, label: line.text, qr: out.qr })) }
  if (ok.every(({ out }) => out.language === 'json')) {
    const values = ok.map(({ out }) => out.value)
    return { kind: 'text', language: 'json', warnings, info, value: values, text: stringifyJson(values, { indent: o.indent ?? 2, sortKeys: o.sortKeys }) }
  }
  const multiLine = ok.some(({ out }) => out.text.includes('\n'))
  return {
    kind: 'text',
    language: 'plaintext',
    warnings,
    info,
    text: ok.map(({ line, out }) => (multiLine ? `# ${line.text}\n${out.text}` : out.text)).join(multiLine ? '\n\n' : '\n'),
    value: ok.map(({ line, out }) => ({ input: line.text, ...(id === 'text-hash' ? Object.fromEntries(out.value.map((h) => [h.algorithm, h.hash])) : { output: out.text }) })),
  }
}

// ponytail: relative image paths in the Markdown do not load (the preview has no base URL); map them to the picked folder if asked.
const MARKDOWN_CSS = `
:root { color-scheme: light dark; }
body { margin: 0; padding: 20px 28px; font: 14px/1.6 -apple-system, BlinkMacSystemFont, 'Segoe UI', system-ui, sans-serif; }
main { max-width: 760px; }
h1, h2 { padding-bottom: 0.3em; border-bottom: 1px solid #8884; }
code, pre { font: 12.5px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace; background: #8881; border-radius: 4px; }
code { padding: 0.15em 0.35em; }
pre { padding: 12px; overflow: auto; }
pre code { padding: 0; background: none; }
table { border-collapse: collapse; }
th, td { padding: 6px 12px; border: 1px solid #8886; }
blockquote { margin: 0; padding: 0 1em; border-left: 4px solid #8886; color: #888; }
img { max-width: 100%; }
`
const markdownPage = (html) => `<!doctype html><meta charset="utf-8"><style>${MARKDOWN_CSS}</style><main>${html}</main>`

const weekdayName = (n) => new Date(2023, 0, 1 + n).toLocaleDateString(locale.value, { weekday: 'long' })
const monthName = (n) => new Date(2023, n - 1, 1).toLocaleDateString(locale.value, { month: 'long' })

/** A field's values in words: "every", "every 15 (0–45)", or runs like "9–17" / "Monday–Friday". */
function cronValues(field) {
  if (field.all) return t('data_tools.cron_every')
  const v = field.values
  const label = (n) => (field.name === 'weekday' ? weekdayName(n) : field.name === 'month' ? monthName(n) : String(n))
  const step = v[1] - v[0]
  if (v.length > 2 && step > 1 && v.every((x, i) => i === 0 || x - v[i - 1] === step)) return t('data_tools.cron_step', { step, from: label(v[0]), to: label(v.at(-1)) })
  const parts = []
  for (let i = 0; i < v.length; ) {
    let j = i
    while (j + 1 < v.length && v[j + 1] === v[j] + 1) j++
    parts.push(j - i >= 2 ? `${label(v[i])}–${label(v[j])}` : v.slice(i, j + 1).map(label).join(', '))
    i = j + 1
  }
  return parts.join(', ')
}

function explainCron(line) {
  let cron
  try {
    cron = parseCron(line)
  } catch (error) {
    return `${line.trim()}\n  ⚠ ${describe(error)}`
  }
  const head = cron.command ? `${cron.expression}   → ${cron.command}` : cron.expression
  const fields = cron.fields.map((f) => `  ${t(`data_tools.cron_field.${f.name}`).padEnd(12)} ${cronValues(f)}`)
  const runs = nextCronRuns(cron).map((d) => `    ${formatDate(d).slice(0, 16)}  ${weekdayName(d.getDay())}`)
  return [head, ...fields, `  ${t('data_tools.cron_next')}`, ...(runs.length ? runs : [`    ${t('data_tools.cron_never')}`])].join('\n')
}

const result = ref(null)
const busy = ref(false)
let runSeq = 0
let runTimer = null
watch(
  () => [tool.value, state.input, state.input2, JSON.stringify(state.opts), secret.value, nonce.value, qrImage.value],
  () => {
    clearTimeout(runTimer)
    const id = tool.value
    const server = SERVER_OPS.has(state.opts.direction) || SERVER_TOOLS.has(id)
    runTimer = setTimeout(run, server ? 450 : 200, id)
  },
  { immediate: true },
)

async function run(id) {
  const seq = ++runSeq
  if (IMAGE_INPUT.has(id) ? !qrImage.value : !state.input.trim() && !NO_INPUT.has(id)) {
    result.value = null
    busy.value = false
    return
  }
  busy.value = true
  let next
  try {
    const o = { ...state.opts }
    next = BATCH_TOOLS.has(id) && o.lines ? await runLines(id, state.input, o) : await runTool(id, state.input, state.input2, o)
  } catch (error) {
    const { line, col } = error?.params || {}
    next = {
      error: describe(error) + (error?.hint ? ` ${error.hint}` : ''),
      errorPos: line ? { side: error.side === 'B' ? 'B' : 'A', line, col: col || 1, message: describe(error) } : null,
      warnings: [],
      info: [],
    }
  }
  if (seq !== runSeq) return
  result.value = next
  busy.value = false
}

// ---- Error markers in the input editors ----
const editors = { A: null, B: null }
let monacoApi = null
async function applyMarkers() {
  if (!editors.A && !editors.B) return
  monacoApi ??= await import('monaco-editor/esm/vs/editor/editor.api')
  const pos = result.value?.errorPos
  for (const side of ['A', 'B']) {
    const model = editors[side]?.getModel()
    if (!model) continue
    const markers =
      pos?.side === side
        ? [{ severity: monacoApi.MarkerSeverity.Error, message: pos.message, startLineNumber: pos.line, startColumn: pos.col, endLineNumber: pos.line, endColumn: pos.col + 1 }]
        : []
    monacoApi.editor.setModelMarkers(model, 'data-tools', markers)
  }
}
function onEditorReady(side, editor) {
  editors[side] = editor
  applyMarkers()
}
watch(result, applyMarkers)

// ---- Table view for arrays of objects & result search ----
const outputView = ref('code')
const sortKey = ref('')
const sortDesc = ref(false)
const resultEditor = ref(null)
const resultSearch = ref('')
const TABLE_ROWS = 500
const tableData = computed(() => {
  const rows = result.value?.value
  if (!Array.isArray(rows) || !rows.length || !rows.every(isRow)) return null
  const columns = []
  for (const row of rows) for (const k of Object.keys(row)) if (!columns.includes(k) && columns.length < 50) columns.push(k)
  return { columns, rows }
})
function cellText(v) {
  if (v === undefined) return ''
  if (v === null) return 'null'
  if (v instanceof JsonNum) return v.raw
  if (typeof v === 'object') {
    const s = stringifyJson(v, { indent: 0 })
    return s.length > 120 ? `${s.slice(0, 120)}…` : s
  }
  return String(v)
}
const filteredTableRows = computed(() => {
  const data = tableData.value
  if (!data) return []
  return filterTableRows(data.rows, data.columns, resultSearch.value, cellText)
})
const sortedRows = computed(() => {
  const rows = filteredTableRows.value
  if (!rows.length) return []
  if (!sortKey.value) return rows.slice(0, TABLE_ROWS)
  const key = sortKey.value
  const num = (v) => (v instanceof JsonNum ? Number(v.raw) : typeof v === 'number' ? v : typeof v === 'string' && v.trim() !== '' && !Number.isNaN(Number(v)) ? Number(v) : null)
  return [...rows]
    .sort((a, b) => {
      const nx = num(a[key])
      const ny = num(b[key])
      const cmp = nx !== null && ny !== null ? nx - ny : cellText(a[key]).localeCompare(cellText(b[key]), undefined, { numeric: true })
      return sortDesc.value ? -cmp : cmp
    })
    .slice(0, TABLE_ROWS)
})
function sortBy(key) {
  if (sortKey.value === key) sortDesc.value = !sortDesc.value
  else {
    sortKey.value = key
    sortDesc.value = false
  }
}
watch(tool, () => {
  diffChanges.value = null
  outputView.value = 'code'
  sortKey.value = ''
  resultSearch.value = ''
})

const isTextResult = computed(() => !!result.value && !result.value.error && result.value.kind === 'text')
const showTable = computed(() => isTextResult.value && !!tableData.value && outputView.value === 'table')
const showCodeOutput = computed(() => isTextResult.value && !showTable.value && Boolean(result.value?.text))
const showInlineResultSearch = computed(() =>
  Boolean(
    result.value &&
      !result.value.error &&
      (result.value.kind === 'tree' || showTable.value || (result.value.kind === 'diff' && result.value.changes?.length)),
  ),
)
const filteredTree = computed(() => (result.value?.kind === 'tree' ? filterJsonTree(result.value.value, resultSearch.value) : null))
const filteredDiffChanges = computed(() => (result.value?.kind === 'diff' ? filterDiffChanges(result.value.changes, resultSearch.value, preview) : []))
const resultSearchMeta = computed(() => {
  if (!resultSearch.value.trim()) return null
  if (result.value?.kind === 'tree') {
    const count = filteredTree.value?.matchCount || 0
    return { count, text: t('data_tools.result_search_count', { count }, count) }
  }
  if (showTable.value && tableData.value) {
    const shown = filteredTableRows.value.length
    return { count: shown, text: t('data_tools.result_search_filtered', { shown, total: tableData.value.rows.length }) }
  }
  if (result.value?.kind === 'diff') {
    const shown = filteredDiffChanges.value.length
    return { count: shown, text: t('data_tools.result_search_filtered', { shown, total: result.value.changes.length }) }
  }
  return null
})
function onResultSearchKeydown(event) {
  if (event.key === 'Escape' && resultSearch.value) {
    event.preventDefault()
    event.stopPropagation()
    resultSearch.value = ''
  }
}
function openResultFind() {
  resultEditor.value?.openFind()
}

// Tools that read this result as input, by its language, with the options that make them read it that way.
const SEND_TARGETS = {
  json: [['json-path'], ['json-tree'], ['json-php', { direction: 'json-php' }], ['json-yaml', { direction: 'json-yaml' }], ['json-csv', { direction: 'json-csv' }], ['json-codegen']],
  plaintext: [['json-base64', { codec: 'base64', direction: 'encode' }], ['text-hash'], ['qr-make'], ['text-regex']],
  xml: [['xml-xpath'], ['xml-json', { direction: 'xml-json' }], ['xml-format']],
  html: [['html-extract'], ['html-format']],
}
const sendTargets = computed(() =>
  isTextResult.value && result.value.text ? (SEND_TARGETS[result.value.language] || []).filter(([id]) => id !== tool.value) : [],
)
const sendOptions = computed(() => [
  ...sendTargets.value.map(([id, opts]) => ({ label: t(`data_tools.tool.${id}`), send: () => router.push(handOffToDataTools(id, result.value.text, opts)) })),
  ...(isTextResult.value && result.value.language === 'json' && result.value.text ? [{ label: t('data_tools.send_to_php'), send: sendToPhp }] : []),
])
const sendChoice = ref(null)
function onSend(option) {
  sendChoice.value = null
  option?.send()
}

const sample = computed(() => sampleFor(tool.value, state.opts))
function useSample() {
  const [a, b = ''] = Array.isArray(sample.value) ? sample.value : [sample.value]
  state.input = a
  if (b) state.input2 = b
}

function swap() {
  const [first, second] = DIRECTIONS[tool.value] || []
  if (!first) return
  if (result.value?.text && !result.value.error) state.input = result.value.text
  state.opts.direction = state.opts.direction === first ? second : first
}

async function copyText(text, message) {
  try {
    await navigator.clipboard.writeText(text)
    showToast('success', message)
  } catch {
    showToast('failure', t('php_controller.run_copy_failed'))
  }
}

const copyOutput = () => copyText(result.value?.text || '', t('data_tools.copied'))
const copyPath = (path) => copyText(path, t('data_tools.path_copied', { path }))

/** Inserts a ready `$data = json_decode(...)` line into the last Run PHP session; copies it when there is none. */
async function sendToPhp() {
  const snippet = `$data = json_decode(<<<'JSON_DATA'\n${result.value?.text || ''}\nJSON_DATA, true, 512, JSON_BIGINT_AS_STRING);\n`
  let service = ''
  try {
    service = localStorage.getItem('php-run-last') || ''
  } catch {
    /* private window */
  }
  if (service) router.push(handOffToPhpRun(service, snippet))
  else await copyText(snippet, t('data_tools.sent_to_php'))
}

function saveBlob(blob, name) {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = name
  link.click()
  // The desktop app saves downloads asynchronously; keep the blob alive until it has read it.
  setTimeout(() => URL.revokeObjectURL(url), 60000)
}

function download() {
  const ext = result.value?.ext || EXTENSIONS[result.value?.language] || 'txt'
  saveBlob(new Blob([result.value?.text || ''], { type: 'text/plain;charset=utf-8' }), `${tool.value}.${ext}`)
}

async function downloadQr(format, qr = result.value?.qr, name = 'qr') {
  if (!qr) return
  saveBlob(format === 'svg' ? new Blob([qr.svg], { type: 'image/svg+xml' }) : await qrPngBlob(qr.dark), `${name}.${format}`)
}

async function copyQr() {
  try {
    await navigator.clipboard.write([new ClipboardItem({ 'image/png': qrPngBlob(result.value.qr.dark) })])
    showToast('success', t('data_tools.qr_copied'))
  } catch {
    showToast('failure', t('php_controller.run_copy_failed'))
  }
}

const qrLevelOptions = computed(() => QR_LEVELS.map((value) => ({ value, label: t(`data_tools.qr_level.${value}`) })))
const imageInput = ref(null)
function onImagePicked(event) {
  setQrImage(event.target.files?.[0])
  event.target.value = ''
}

// Markdown files of a picked folder: kept in memory only, like the QR image.
const folderInput = ref(null)
const mdFiles = ref([])
const mdCurrent = ref('')
const mdFilter = ref('')
const mdName = (file) => file.webkitRelativePath.split('/').slice(1).join('/') || file.name
const mdRoot = computed(() => mdFiles.value[0]?.webkitRelativePath.split('/')[0] || '')
/** Files grouped by their folder, the folder's own files first; the filter matches the path. */
const mdGroups = computed(() => {
  const query = mdFilter.value.trim().toLowerCase()
  const groups = new Map()
  for (const file of mdFiles.value) {
    const path = mdName(file)
    if (query && !path.toLowerCase().includes(query)) continue
    const cut = path.lastIndexOf('/')
    const dir = cut < 0 ? '' : path.slice(0, cut)
    if (!groups.has(dir)) groups.set(dir, [])
    groups.get(dir).push({ file, name: path.slice(cut + 1) })
  }
  return [...groups]
    .sort(([a], [b]) => (a === '' ? -1 : b === '' ? 1 : a.localeCompare(b)))
    .map(([dir, files]) => ({ dir, files }))
})
function onFolderPicked(event) {
  mdFiles.value = [...(event.target.files || [])]
    .filter((file) => /\.(md|markdown)$/i.test(file.name) && !/(^|\/)(node_modules|vendor|\.[^/]+)\//.test(file.webkitRelativePath))
    .sort((a, b) => a.webkitRelativePath.localeCompare(b.webkitRelativePath))
  event.target.value = ''
  mdFilter.value = ''
  if (!mdFiles.value.length) {
    showToast('failure', t('data_tools.md_no_files'))
    return
  }
  openMd(mdFiles.value.find((file) => /^readme\.md$/i.test(mdName(file))) || mdFiles.value[0])
}
async function openMd(file) {
  if (file.size > MAX_FILE_BYTES) {
    showToast('failure', t('data_tools.file_too_large'))
    return
  }
  mdCurrent.value = file.webkitRelativePath
  state.input = await file.text()
}

const fileInput = ref(null)
let fileSide = 'A'
function pickFile(side) {
  fileSide = side
  fileInput.value?.click()
}
async function readFile(file, side) {
  if (!file) return
  if (file.size > MAX_FILE_BYTES) {
    showToast('failure', t('data_tools.file_too_large'))
    return
  }
  const text = await file.text()
  if (side === 'B') state.input2 = text
  else state.input = text
}
function onFilePicked(event) {
  readFile(event.target.files?.[0], fileSide)
  event.target.value = ''
}
function onDrop(event, side) {
  if (IMAGE_INPUT.has(tool.value)) setQrImage(event.dataTransfer?.files?.[0])
  else readFile(event.dataTransfer?.files?.[0], side)
}
// The diff is one editor: a file dropped on its right half fills B.
function onDiffDrop(event) {
  const box = event.currentTarget.getBoundingClientRect()
  onDrop(event, !state.opts.inline && event.clientX > box.left + box.width / 2 ? 'B' : 'A')
}

function preview(value) {
  if (value === undefined) return ''
  const text = stringifyJson(value, { indent: 0 })
  return text.length > 160 ? `${text.slice(0, 160)}…` : text
}
</script>

<template>
  <section class="panel data-tools-page" :class="{ 'is-expanded': expanded }" data-tour="data-tools-panel">

    <div class="data-tools-main">
      <input ref="fileInput" type="file" hidden @change="onFilePicked" />
      <input ref="imageInput" type="file" accept="image/*" hidden @change="onImagePicked" />
      <input ref="folderInput" type="file" webkitdirectory hidden @change="onFolderPicked" />
      <nav class="data-tools-tabs" :aria-label="t('nav.data_tools')">
        <div class="data-tools-group-tabs">
          <button
            v-for="group in groupTabs"
            :key="group.id"
            type="button"
            class="data-tools-group-tab"
            :aria-pressed="!search.trim() && group.id === openGroup"
            @click="(openGroup = group.id), (search = '')"
          >
            {{ group.label }}
          </button>
          <InputText v-model="search" size="small" class="data-tools-search" :placeholder="t('data_tools.search')" :aria-label="t('data_tools.search')" />
        </div>
        <div class="data-tools-pills">
          <button
            v-for="item in pills"
            :key="item.id"
            type="button"
            class="data-tools-item"
            :aria-current="item.id === tool ? 'page' : undefined"
            @click="switchTool(item.id)"
          >
            <i :class="['pi', item.icon]" aria-hidden="true"></i>
            <span>{{ item.label }}</span>
          </button>
          <span v-if="!pills.length" class="data-tools-info">{{ t('data_tools.no_match') }}</span>
        </div>
      </nav>

      <div class="data-tools-toolbar">
        <div class="data-tools-toolbar-head">
          <div class="data-tools-title">
            <strong>{{ t(`data_tools.tool.${tool}`) }}</strong>
            <span>{{ t(`data_tools.desc.${tool}`) }}</span>
          </div>
          <div v-if="!NO_INPUT.has(tool)" class="data-tools-toolbar-end">
            <Button
              v-if="sample && !state.input && !state.input2"
              type="button"
              size="small"
              severity="secondary"
              text
              icon="pi pi-file-import"
              :label="t('data_tools.use_sample')"
              @click="useSample"
            />
            <Button
              type="button"
              size="small"
              severity="secondary"
              text
              :icon="IMAGE_INPUT.has(tool) ? 'pi pi-image' : 'pi pi-folder-open'"
              :label="t(IMAGE_INPUT.has(tool) ? 'data_tools.qr_pick' : 'data_tools.open_file')"
              @click="IMAGE_INPUT.has(tool) ? imageInput?.click() : pickFile('A')"
            />
            <Button v-if="tool === 'md-preview'" type="button" size="small" severity="secondary" text icon="pi pi-folder" :label="t('data_tools.open_folder')" @click="folderInput?.click()" />
            <Button
              type="button"
              size="small"
              severity="secondary"
              text
              icon="pi pi-eraser"
              :label="t('data_tools.clear')"
              :disabled="IMAGE_INPUT.has(tool) ? !qrImage : !state.input && !state.input2"
              @click="IMAGE_INPUT.has(tool) ? clearQrImage() : ((state.input = ''), (state.input2 = ''), (mdFiles = []))"
            />
          </div>
        </div>
        <div class="data-tools-options">
          <SelectButton
            v-if="tool === 'json-base64'"
            v-model="state.opts.codec"
            :options="choice(['base64', 'url'], 'codec')"
            option-label="label"
            option-value="value"
            :allow-empty="false"
            size="small"
          />
          <template v-if="directionOptions.length">
            <SelectButton v-model="state.opts.direction" :options="directionOptions" option-label="label" option-value="value" :allow-empty="false" size="small" />
            <Button
              type="button"
              size="small"
              severity="secondary"
              text
              rounded
              icon="pi pi-arrow-right-arrow-left"
              :aria-label="t('data_tools.swap')"
              :title="t('data_tools.swap')"
              @click="swap"
            />
          </template>
          <Select v-if="showIndent" v-model="state.opts.indent" :options="indentOptions" option-label="label" option-value="value" size="small" :aria-label="t('data_tools.indent')" />
          <label v-if="tool === 'json-format'" class="data-tools-check"><input v-model="state.opts.sortKeys" type="checkbox" /> {{ t('data_tools.sort_keys') }}</label>
          <label v-if="tool === 'json-format'" class="data-tools-check" :title="t('data_tools.repair_title')"><input v-model="state.opts.repair" type="checkbox" /> {{ t('data_tools.repair') }}</label>
          <label v-if="BATCH_TOOLS.has(tool)" class="data-tools-check" :title="t('data_tools.lines_title')"><input v-model="state.opts.lines" type="checkbox" /> {{ t('data_tools.lines') }}</label>
          <label v-if="tool === 'json-escape' && state.opts.direction === 'unescape'" class="data-tools-check"><input v-model="state.opts.format" type="checkbox" /> {{ t('data_tools.format_result') }}</label>
          <label v-if="tool === 'json-escape' && state.opts.direction === 'escape'" class="data-tools-check"><input v-model="state.opts.minify" type="checkbox" /> {{ t('data_tools.minify_first') }}</label>
          <label v-if="tool === 'json-base64' && state.opts.codec === 'base64' && state.opts.direction === 'encode'" class="data-tools-check"><input v-model="state.opts.urlSafe" type="checkbox" /> {{ t('data_tools.url_safe') }}</label>
          <template v-if="tool === 'json-path' || tool === 'xml-xpath'">
            <InputText v-model="state.opts.query" size="small" class="data-tools-query" spellcheck="false" :placeholder="tool === 'json-path' ? '$.data[*].id' : '//item/@sku'" :aria-label="t('data_tools.query')" />
            <label v-if="tool === 'json-path'" class="data-tools-check"><input v-model="state.opts.paths" type="checkbox" /> {{ t('data_tools.show_paths') }}</label>
          </template>
          <SelectButton v-if="tool === 'json-schema'" v-model="state.opts.mode" :options="choice(['infer', 'validate'], 'schema_mode')" option-label="label" option-value="value" :allow-empty="false" size="small" />
          <Select v-if="tool === 'json-csv'" v-model="state.opts.delimiter" :options="delimiterOptions" option-label="label" option-value="value" size="small" :aria-label="t('data_tools.delimiter')" />
          <template v-if="tool === 'json-codegen'">
            <SelectButton v-model="state.opts.target" :options="choice(['php', 'laravel', 'ts'], 'target')" option-label="label" option-value="value" :allow-empty="false" size="small" />
            <InputText v-if="state.opts.target !== 'laravel'" v-model="state.opts.root" size="small" class="data-tools-short" spellcheck="false" :aria-label="t('data_tools.root_name')" :title="t('data_tools.root_name')" />
          </template>
          <template v-if="tool === 'json-curl'">
            <Select v-model="state.opts.method" :options="methodOptions" option-label="label" option-value="value" size="small" :aria-label="t('data_tools.method')" />
            <InputText v-model="state.opts.url" size="small" class="data-tools-query" spellcheck="false" placeholder="https://api.example.test/orders" aria-label="URL" />
            <label class="data-tools-check"><input v-model="state.opts.json" type="checkbox" /> JSON</label>
            <textarea v-model="state.opts.headers" class="data-tools-headers" rows="2" spellcheck="false" :placeholder="t('data_tools.headers_placeholder')" :aria-label="t('data_tools.headers')"></textarea>
          </template>
          <InputText v-if="tool === 'json-sql' && state.opts.direction === 'json-sql'" v-model="state.opts.table" size="small" class="data-tools-short" spellcheck="false" :aria-label="t('data_tools.table_name')" :title="t('data_tools.table_name')" />
          <InputText v-if="tool === 'json-jwt'" v-model="secret" type="password" size="small" class="data-tools-query" autocomplete="off" :placeholder="t('data_tools.jwt_secret')" :aria-label="t('data_tools.jwt_secret')" />
          <SelectButton
            v-if="tool === 'qr-make'"
            v-model="state.opts.level"
            :options="qrLevelOptions"
            option-label="label"
            option-value="value"
            :allow-empty="false"
            size="small"
            :title="t('data_tools.qr_level_title')"
          />
          <template v-if="tool === 'text-id'">
            <SelectButton v-model="state.opts.kind" :options="idKindOptions" option-label="label" option-value="value" :allow-empty="false" size="small" />
            <label class="data-tools-check">{{ t('data_tools.id_count') }} <InputText v-model.number="state.opts.count" type="number" min="1" max="1000" size="small" class="data-tools-number" /></label>
            <template v-if="state.opts.kind === 'random'">
              <label class="data-tools-check">{{ t('data_tools.id_length') }} <InputText v-model.number="state.opts.length" type="number" min="1" max="4096" size="small" class="data-tools-number" /></label>
              <Select v-model="state.opts.alphabet" :options="alphabetOptions" option-label="label" option-value="value" size="small" :aria-label="t('data_tools.alphabet_label')" />
            </template>
            <Button type="button" size="small" severity="secondary" icon="pi pi-refresh" :label="t('data_tools.regenerate')" @click="nonce++" />
          </template>
          <template v-if="tool === 'text-regex'">
            <InputText v-model="state.opts.pattern" size="small" class="data-tools-query" spellcheck="false" placeholder="/(?<sku>SP\d+)/u" :aria-label="t('data_tools.pattern')" />
            <SelectButton v-model="state.opts.mode" :options="choice(['match', 'replace'], 'regex_mode')" option-label="label" option-value="value" :allow-empty="false" size="small" />
            <InputText v-if="state.opts.mode === 'replace'" v-model="state.opts.replacement" size="small" class="data-tools-short" spellcheck="false" placeholder="[$1]" :aria-label="t('data_tools.replacement')" />
          </template>
          <template v-if="tool === 'text-diff'">
            <label class="data-tools-check"><input v-model="state.opts.ignoreSpace" type="checkbox" /> {{ t('data_tools.ignore_space') }}</label>
            <label class="data-tools-check"><input v-model="state.opts.inline" type="checkbox" /> {{ t('data_tools.inline_diff') }}</label>
            <span v-if="diffChanges !== null" class="data-tools-info">{{ diffChanges ? t('data_tools.diff_count', { count: diffChanges }, diffChanges) : t('data_tools.diff_same') }}</span>
          </template>
          <template v-if="tool === 'json-hmac'">
            <Select v-model="state.opts.algorithm" :options="algorithmOptions" option-label="label" option-value="value" size="small" :aria-label="t('data_tools.algorithm')" />
            <Select v-model="state.opts.canonical" :options="choice(['query', 'json-sorted', 'raw'], 'canonical')" option-label="label" option-value="value" size="small" :aria-label="t('data_tools.canonical_label')" />
            <SelectButton v-model="state.opts.encoding" :options="[{ value: 'hex', label: 'hex' }, { value: 'base64', label: 'base64' }]" option-label="label" option-value="value" :allow-empty="false" size="small" />
            <InputText v-model="secret" type="password" size="small" class="data-tools-short" autocomplete="off" :placeholder="t('data_tools.secret')" :aria-label="t('data_tools.secret')" />
            <label v-if="state.opts.canonical === 'query'" class="data-tools-check"><input v-model="state.opts.skipEmpty" type="checkbox" /> {{ t('data_tools.skip_empty') }}</label>
          </template>
          <SelectButton v-if="tool === 'html-format' || tool === 'md-preview'" v-model="state.opts.view" :options="choice(['code', 'preview'], 'view')" option-label="label" option-value="value" :allow-empty="false" size="small" />
          <SelectButton v-if="tool === 'html-json'" v-model="state.opts.mode" :options="choice(['tree', 'tables'], 'html_mode')" option-label="label" option-value="value" :allow-empty="false" size="small" />
          <template v-if="tool === 'html-extract'">
            <SelectButton v-model="state.opts.mode" :options="choice(['links', 'images', 'text', 'selector'], 'extract')" option-label="label" option-value="value" :allow-empty="false" size="small" />
            <InputText v-if="state.opts.mode === 'selector'" v-model="state.opts.selector" size="small" class="data-tools-query" spellcheck="false" placeholder="table.orders td.price" :aria-label="t('data_tools.selector')" />
          </template>
        </div>
      </div>

      <div v-if="tool === 'text-diff'" class="data-tools-split is-single" @dragover.capture.prevent @drop.capture.prevent.stop="onDiffDrop">
        <div class="data-tools-pane">
          <div class="data-tools-pane-head">
            <span>A</span>
            <span class="data-tools-head-tools">
              B
              <button type="button" class="php-run-output-icon" :aria-label="expanded ? t('editor.collapse') : t('editor.expand')" :title="expanded ? t('editor.collapse') : t('editor.expand')" @click="expanded = !expanded">
                <i :class="expanded ? 'pi pi-window-minimize' : 'pi pi-window-maximize'" aria-hidden="true"></i>
              </button>
            </span>
          </div>
          <div class="data-tools-editor">
            <MonacoDiff
              v-model:original="state.input"
              v-model:modified="state.input2"
              :options="{ ignoreTrimWhitespace: state.opts.ignoreSpace, renderSideBySide: !state.opts.inline }"
              @changes="(n) => (diffChanges = n)"
            />
          </div>
        </div>
      </div>
      <div v-else class="data-tools-split" :class="{ 'is-double': twoInputs, 'is-single': NO_INPUT.has(tool) }">
        <div v-if="!NO_INPUT.has(tool)" class="data-tools-pane" @dragover.capture.prevent @drop.capture.prevent.stop="onDrop($event, 'A')">
          <div class="data-tools-pane-head">{{ inputLabels[0] }}</div>
          <div
            v-if="IMAGE_INPUT.has(tool)"
            class="data-tools-image-drop"
            role="button"
            tabindex="0"
            :aria-label="t('data_tools.qr_pick')"
            @click="imageInput?.click()"
            @keydown.enter.space.prevent="imageInput?.click()"
          >
            <img v-if="qrImage" :src="qrImage.url" :alt="qrImage.name || t('data_tools.qr_image')" />
            <span v-else>
              <i class="pi pi-image" aria-hidden="true"></i>
              {{ t('data_tools.qr_drop') }}
            </span>
          </div>
          <div v-else-if="tool === 'md-preview' && mdFiles.length" class="data-tools-files-row">
            <div class="data-tools-files" :style="{ flexBasis: `${mdListWidth}px` }">
              <div class="data-tools-files-head">
                <i class="pi pi-folder-open" aria-hidden="true"></i>
                <strong :title="mdRoot">{{ mdRoot }}</strong>
                <span>{{ mdFiles.length }}</span>
              </div>
              <InputText v-if="mdFiles.length > 8" v-model="mdFilter" size="small" class="data-tools-files-filter" :placeholder="t('data_tools.md_filter')" :aria-label="t('data_tools.md_filter')" />
              <nav class="data-tools-files-list" :aria-label="t('data_tools.md_files')">
                <div v-for="group in mdGroups" :key="group.dir" class="data-tools-files-group">
                  <div v-if="group.dir" class="data-tools-files-dir" :title="group.dir">
                    <i class="pi pi-folder" aria-hidden="true"></i>
                    <span>{{ group.dir }}</span>
                  </div>
                  <button
                    v-for="entry in group.files"
                    :key="entry.file.webkitRelativePath"
                    type="button"
                    class="data-tools-file"
                    :class="{ 'is-nested': group.dir }"
                    :aria-current="entry.file.webkitRelativePath === mdCurrent ? 'true' : undefined"
                    :title="mdName(entry.file)"
                    @click="openMd(entry.file)"
                  >
                    <i class="pi pi-file" aria-hidden="true"></i>
                    <span>{{ entry.name }}</span>
                  </button>
                </div>
                <p v-if="!mdGroups.length" class="data-tools-files-empty">{{ t('data_tools.no_match') }}</p>
              </nav>
            </div>
            <div
              class="data-tools-files-resize"
              role="separator"
              tabindex="0"
              aria-orientation="vertical"
              :aria-valuenow="mdListWidth"
              :aria-label="t('data_tools.md_resize')"
              :title="t('data_tools.md_resize')"
              @pointerdown.prevent="mdResizeStart"
              @pointermove="mdResizeMove"
              @pointerup="mdResizeEnd"
              @pointercancel="mdResizeEnd"
              @keydown.left.prevent="mdResizeKey($event, -16)"
              @keydown.right.prevent="mdResizeKey($event, 16)"
            ></div>
            <div class="data-tools-editor">
              <MonacoEditor v-model="state.input" language="markdown" min-height="0" :options="{ tabSize: 2, wordWrap: 'on' }" @ready="(editor) => onEditorReady('A', editor)" />
            </div>
          </div>
          <div v-else class="data-tools-editor">
            <MonacoEditor v-model="state.input" :language="inputLanguage" min-height="0" :options="{ tabSize: 2 }" @ready="(editor) => onEditorReady('A', editor)" />
          </div>
        </div>
        <div v-if="twoInputs" class="data-tools-pane" @dragover.capture.prevent @drop.capture.prevent.stop="onDrop($event, 'B')">
          <div class="data-tools-pane-head">
            {{ inputLabels[1] }}
            <span class="data-tools-head-tools">
              <button type="button" class="php-run-output-icon" :aria-label="t('data_tools.open_file')" :title="t('data_tools.open_file')" @click="pickFile('B')">
                <i class="pi pi-folder-open" aria-hidden="true"></i>
              </button>
            </span>
          </div>
          <div class="data-tools-editor">
            <MonacoEditor v-model="state.input2" :language="input2Language" min-height="0" :options="{ tabSize: 2 }" @ready="(editor) => onEditorReady('B', editor)" />
          </div>
        </div>

        <div class="data-tools-pane data-tools-output" :class="{ 'is-error': result?.error }">
          <div class="data-tools-pane-head">
            <span v-if="busy" class="data-tools-status">{{ t('action.working') }}</span>
            <span v-else-if="result?.error" class="data-tools-status is-error"><i class="pi pi-times-circle" aria-hidden="true"></i> {{ t('data_tools.invalid') }}</span>
            <span v-else-if="result" class="data-tools-status is-ok"><i class="pi pi-check-circle" aria-hidden="true"></i> {{ t('data_tools.result') }}</span>
            <span v-else class="data-tools-status">{{ t('data_tools.result') }}</span>
            <span v-for="line in result?.info || []" :key="line" class="data-tools-info">{{ line }}</span>
            <span class="data-tools-head-tools">
              <Select
                v-if="sendOptions.length"
                v-model="sendChoice"
                :options="sendOptions"
                option-label="label"
                size="small"
                class="data-tools-send"
                :placeholder="t('data_tools.send_to')"
                :aria-label="t('data_tools.send_to')"
                @update:model-value="onSend"
              />
              <SelectButton
                v-if="isTextResult && tableData"
                v-model="outputView"
                :options="choice(['code', 'table'], 'view')"
                option-label="label"
                option-value="value"
                :allow-empty="false"
                size="small"
              />
              <template v-if="result?.kind === 'qr'">
                <button type="button" class="php-run-output-icon" :aria-label="t('data_tools.qr_download_png')" :title="t('data_tools.qr_download_png')" @click="downloadQr('png')">
                  <i class="pi pi-download" aria-hidden="true"></i>
                </button>
                <button type="button" class="php-run-output-icon is-text" :aria-label="t('data_tools.qr_download_svg')" :title="t('data_tools.qr_download_svg')" @click="downloadQr('svg')">SVG</button>
                <button type="button" class="php-run-output-icon" :aria-label="t('data_tools.qr_copy')" :title="t('data_tools.qr_copy')" @click="copyQr">
                  <i class="pi pi-copy" aria-hidden="true"></i>
                </button>
              </template>
              <button v-if="showCodeOutput" type="button" class="php-run-output-icon" :aria-label="t('data_tools.result_find')" :title="t('data_tools.result_find')" @click="openResultFind">
                <i class="pi pi-search" aria-hidden="true"></i>
              </button>
              <button v-if="result?.text && !result.error" type="button" class="php-run-output-icon" :aria-label="t('data_tools.download')" :title="t('data_tools.download')" @click="download">
                <i class="pi pi-download" aria-hidden="true"></i>
              </button>
              <button v-if="result?.text && !result.error" type="button" class="php-run-output-icon" :aria-label="t('php_controller.run_copy')" :title="t('php_controller.run_copy')" @click="copyOutput">
                <i class="pi pi-copy" aria-hidden="true"></i>
              </button>
              <button type="button" class="php-run-output-icon" :aria-label="expanded ? t('editor.collapse') : t('editor.expand')" :title="expanded ? t('editor.collapse') : t('editor.expand')" @click="expanded = !expanded">
                <i :class="expanded ? 'pi pi-window-minimize' : 'pi pi-window-maximize'" aria-hidden="true"></i>
              </button>
            </span>
          </div>
          <ul v-if="result?.warnings?.length" class="data-tools-warnings">
            <li v-for="line in result.warnings" :key="line"><i class="pi pi-exclamation-triangle" aria-hidden="true"></i> {{ line }}</li>
          </ul>
          <div v-for="block in result?.before || []" :key="block.label" class="data-tools-before">
            <span>{{ block.label }}</span>
            <code>{{ block.text }}</code>
          </div>
          <div v-if="showInlineResultSearch" class="data-tools-result-search">
            <i class="pi pi-search" aria-hidden="true"></i>
            <InputText
              v-model="resultSearch"
              size="small"
              class="data-tools-result-search-input"
              :placeholder="t('data_tools.result_search_placeholder')"
              :aria-label="t('data_tools.result_search_placeholder')"
              autocomplete="off"
              spellcheck="false"
              @keydown="onResultSearchKeydown"
            />
            <span v-if="resultSearchMeta" class="data-tools-result-search-count" :class="{ 'is-empty': resultSearchMeta.count === 0 }">{{ resultSearchMeta.text }}</span>
            <button
              v-if="resultSearch"
              type="button"
              class="data-tools-result-search-clear"
              :aria-label="t('data_tools.result_search_clear')"
              :title="t('data_tools.result_search_clear')"
              @click="resultSearch = ''"
            >
              <i class="pi pi-times" aria-hidden="true"></i>
            </button>
          </div>
          <p v-if="!result" class="data-tools-empty">{{ t(twoInputs ? 'data_tools.placeholder_two' : IMAGE_INPUT.has(tool) ? 'data_tools.qr_placeholder' : 'data_tools.placeholder') }}</p>
          <pre v-else-if="result.error" class="data-tools-error">{{ result.error }}</pre>
          <div v-else-if="result.kind === 'tree'" class="data-tools-tree">
            <p v-if="filteredTree && !filteredTree.node" class="data-tools-empty">{{ t('data_tools.result_search_no_match') }}</p>
            <JsonTree v-else :value="result.value" :filtered="filteredTree?.node || null" :query="resultSearch" @pick="copyPath" />
          </div>
          <div v-else-if="result.kind === 'diff'" class="data-tools-diff">
            <p v-if="!result.changes.length" class="data-tools-empty">{{ t('data_tools.diff_same') }}</p>
            <p v-else-if="!filteredDiffChanges.length" class="data-tools-empty">{{ t('data_tools.result_search_no_match') }}</p>
            <template v-else>
              <p class="data-tools-diff-count">{{ t('data_tools.diff_count', { count: result.changes.length }, result.changes.length) }}</p>
              <div v-for="change in filteredDiffChanges" :key="change.kind + change.path" class="data-tools-diff-row" :class="`is-${change.kind}`">
                <span class="data-tools-diff-kind">{{ t(`data_tools.diff_${change.kind}`) }}</span>
                <button type="button" class="data-tools-diff-path" :title="t('data_tools.tree_copy_path')" @click="copyPath(change.path)">{{ change.path }}</button>
                <code v-if="change.kind !== 'added'" class="data-tools-diff-a">{{ preview(change.a) }}</code>
                <span v-if="change.kind === 'changed'" aria-hidden="true">→</span>
                <code v-if="change.kind !== 'removed'" class="data-tools-diff-b">{{ preview(change.b) }}</code>
              </div>
            </template>
          </div>
          <div v-else-if="result.kind === 'issues'" class="data-tools-diff">
            <p v-if="!result.issues.length" class="data-tools-valid"><i class="pi pi-check-circle" aria-hidden="true"></i> {{ t('data_tools.valid') }}</p>
            <template v-else>
              <p class="data-tools-diff-count">{{ t('data_tools.issue_count', { count: result.issues.length }, result.issues.length) }}</p>
              <div v-for="(issue, index) in result.issues" :key="index" class="data-tools-diff-row is-removed">
                <span class="data-tools-diff-kind">{{ issue.where }}</span>
                <span>{{ issue.message }}</span>
              </div>
            </template>
          </div>
          <!-- SVG built locally by qrcode-generator from the module matrix: no user markup reaches it. -->
          <div v-else-if="result.kind === 'qr'" class="data-tools-qr" v-html="result.qr.svg"></div>
          <div v-else-if="result.kind === 'qr-list'" class="data-tools-qr-list">
            <figure v-for="item in result.items" :key="item.n">
              <!-- Same locally built SVG as the single code above. -->
              <div v-html="item.qr.svg"></div>
              <figcaption :title="item.label">{{ item.label }}</figcaption>
              <button type="button" class="php-run-output-icon" :aria-label="`${t('data_tools.qr_download_png')}: ${item.label}`" :title="t('data_tools.qr_download_png')" @click="downloadQr('png', item.qr, `qr-${item.n}`)">
                <i class="pi pi-download" aria-hidden="true"></i>
              </button>
            </figure>
          </div>
          <!-- Empty sandbox: pasted HTML renders but its scripts, forms and links stay inert. -->
          <iframe v-else-if="result.kind === 'html'" class="data-tools-preview" sandbox="" :srcdoc="result.html" :title="t('data_tools.view.preview')"></iframe>
          <div v-else-if="showTable" class="data-tools-table-wrap">
            <p v-if="!sortedRows.length" class="data-tools-empty">{{ t('data_tools.result_search_no_match') }}</p>
            <table v-else class="data-tools-table">
              <thead>
                <tr>
                  <th v-for="column in tableData.columns" :key="column" :aria-sort="sortKey === column ? (sortDesc ? 'descending' : 'ascending') : undefined">
                    <button type="button" class="data-tools-sort" @click="sortBy(column)">
                      {{ column }}
                      <i v-if="sortKey === column" :class="['pi', sortDesc ? 'pi-sort-amount-down' : 'pi-sort-amount-up-alt']" aria-hidden="true"></i>
                    </button>
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(row, index) in sortedRows" :key="index">
                  <td v-for="column in tableData.columns" :key="column" :class="{ 'is-null': row[column] === null }">{{ cellText(row[column]) }}</td>
                </tr>
              </tbody>
            </table>
            <p v-if="filteredTableRows.length > sortedRows.length" class="data-tools-diff-count">{{ t('data_tools.table_limited', { shown: sortedRows.length, total: filteredTableRows.length }) }}</p>
          </div>
          <div v-else-if="result.text" class="data-tools-editor">
            <MonacoEditor ref="resultEditor" :model-value="result.text" :language="result.language" read-only min-height="0" :options="{ tabSize: 2 }" />
          </div>
          <p v-else-if="!result.info?.length" class="data-tools-empty">{{ t('data_tools.no_output') }}</p>
        </div>
      </div>
    </div>

  </section>
</template>
