// Pure helpers behind the data tools page (JSON / XML / HTML). Browser-only parts use DOMParser.

/** localStorage key of the last tool opened; /tools reopens it. */
export const DATA_TOOLS_LAST_KEY = 'data-tools-last'

/** Tool ids in sidebar order; labels live in i18n under data_tools.tool.<id>. */
export const DATA_TOOL_GROUPS = ['json', 'convert', 'codec', 'text', 'xml', 'html']

export const DATA_TOOLS = [
  { id: 'json-format', group: 'json', icon: 'pi-align-left' },
  { id: 'json-tree', group: 'json', icon: 'pi-sitemap' },
  { id: 'json-escape', group: 'json', icon: 'pi-code' },
  { id: 'json-diff', group: 'json', icon: 'pi-arrow-right-arrow-left' },
  { id: 'json-path', group: 'json', icon: 'pi-search' },
  { id: 'json-schema', group: 'json', icon: 'pi-verified' },
  { id: 'json-php', group: 'convert', icon: 'pi-sync' },
  { id: 'json-serialize', group: 'convert', icon: 'pi-sync' },
  { id: 'json-yaml', group: 'convert', icon: 'pi-sync' },
  { id: 'json-csv', group: 'convert', icon: 'pi-table' },
  { id: 'json-query', group: 'convert', icon: 'pi-link' },
  { id: 'json-codegen', group: 'convert', icon: 'pi-file-edit' },
  { id: 'json-curl', group: 'convert', icon: 'pi-send' },
  { id: 'json-sql', group: 'convert', icon: 'pi-database' },
  { id: 'json-hmac', group: 'codec', icon: 'pi-key' },
  { id: 'json-jwt', group: 'codec', icon: 'pi-id-card' },
  { id: 'json-base64', group: 'codec', icon: 'pi-lock' },
  { id: 'json-time', group: 'codec', icon: 'pi-clock' },
  { id: 'text-hash', group: 'codec', icon: 'pi-hashtag' },
  { id: 'text-id', group: 'codec', icon: 'pi-ticket' },
  { id: 'qr-make', group: 'codec', icon: 'pi-qrcode' },
  { id: 'qr-read', group: 'codec', icon: 'pi-camera' },
  { id: 'text-diff', group: 'text', icon: 'pi-clone' },
  { id: 'text-regex', group: 'text', icon: 'pi-asterisk' },
  { id: 'text-cron', group: 'text', icon: 'pi-calendar-clock' },
  { id: 'text-url', group: 'text', icon: 'pi-globe' },
  { id: 'md-preview', group: 'text', icon: 'pi-book' },
  { id: 'xml-format', group: 'xml', icon: 'pi-align-left' },
  { id: 'xml-json', group: 'xml', icon: 'pi-sync' },
  { id: 'xml-xpath', group: 'xml', icon: 'pi-search' },
  { id: 'xml-xsd', group: 'xml', icon: 'pi-verified' },
  { id: 'html-format', group: 'html', icon: 'pi-align-left' },
  { id: 'html-json', group: 'html', icon: 'pi-sync' },
  { id: 'html-extract', group: 'html', icon: 'pi-filter' },
  { id: 'html-entities', group: 'html', icon: 'pi-code' },
]

/**
 * Puts `input` (and `opts`, merged over the saved ones) into a tool and returns the route that opens it; `load` makes an already open tab re-read it.
 * The caller pushes the route.
 */
export function handOffToDataTools(tool, input, opts = null) {
  const key = `data-tools:${tool}`
  try {
    const saved = JSON.parse(localStorage.getItem(key) || '{}') || {}
    localStorage.setItem(key, JSON.stringify({ ...saved, input, ...(opts && { opts: { ...saved.opts, ...opts } }) }))
  } catch {
    /* private window: the tool opens empty */
  }
  return { name: 'data-tool', params: { tool }, query: { load: String(Date.now()) } }
}

const PHP_RUN_INSERT_KEY = 'php-run-insert'

/** Queues `snippet` for the Run PHP page of `service` and returns its route; the page inserts it once loaded. */
export function handOffToPhpRun(service, snippet) {
  try {
    localStorage.setItem(PHP_RUN_INSERT_KEY, snippet)
  } catch {
    /* private window: nothing is inserted */
  }
  return { name: 'php-version-run', params: { service }, query: { insert: String(Date.now()) } }
}

/** Takes the queued snippet (once) for Run PHP. */
export function takePhpRunHandOff() {
  try {
    const snippet = localStorage.getItem(PHP_RUN_INSERT_KEY) || ''
    localStorage.removeItem(PHP_RUN_INSERT_KEY)
    return snippet
  } catch {
    return ''
  }
}

/** Non-blank lines of `text` with their 1-based line numbers, at most `max` of them (`more` counts the rest). */
export function batchLines(text, max = 500) {
  const lines = text
    .split('\n')
    .map((line, i) => ({ n: i + 1, text: line.replace(/\r$/, '') }))
    .filter((line) => line.text.trim())
  return { lines: lines.slice(0, max), more: Math.max(0, lines.length - max) }
}

/** A number JavaScript cannot hold exactly (e.g. a 19-digit order id); printed back verbatim. */
export class JsonNum {
  constructor(raw) {
    this.raw = raw
  }
}

function toolError(code, params = {}) {
  const error = new Error(code)
  error.code = code
  error.params = params
  return error
}

/**
 * Parses JSON keeping big numbers exact. With `lenient`, also accepts what people paste from code and logs:
 * comments, single quotes, unquoted keys, trailing or missing commas, Python True/False/None.
 */
export function parseJson(text, { lenient = false } = {}) {
  const n = text.length
  let i = 0
  let repaired = false

  function fail(code, params = {}) {
    const before = text.slice(0, i)
    throw toolError(code, { line: before.split('\n').length, col: i - before.lastIndexOf('\n'), ...params })
  }

  function fix() {
    if (!lenient) return false
    repaired = true
    return true
  }

  function ws() {
    for (;;) {
      while (i < n && (text[i] === ' ' || text[i] === '\n' || text[i] === '\r' || text[i] === '\t' || text[i] === '﻿')) i++
      const c = text[i]
      if (c === '/' && (text[i + 1] === '/' || text[i + 1] === '*')) {
        if (!fix()) fail('comment')
        if (text[i + 1] === '/') {
          while (i < n && text[i] !== '\n') i++
        } else {
          const end = text.indexOf('*/', i + 2)
          i = end < 0 ? n : end + 2
        }
        continue
      }
      if (c === '#' && lenient) {
        repaired = true
        while (i < n && text[i] !== '\n') i++
        continue
      }
      if (lenient && /\s/.test(c || '')) {
        i++
        continue
      }
      return
    }
  }

  function set(obj, key, value) {
    if (key === '__proto__') Object.defineProperty(obj, key, { value, enumerable: true, writable: true, configurable: true })
    else obj[key] = value
  }

  function string() {
    const quote = text[i]
    if (quote === "'" && !fix()) fail('single_quote')
    i++
    let out = ''
    for (;;) {
      if (i >= n) fail('unterminated_string')
      const c = text[i++]
      if (c === quote) return out
      if (c === '\\') {
        const e = text[i++]
        const simple = { '"': '"', '\\': '\\', '/': '/', b: '\b', f: '\f', n: '\n', r: '\r', t: '\t' }
        if (e in simple) out += simple[e]
        else if (e === 'u') {
          const hex = text.slice(i, i + 4)
          if (!/^[0-9a-fA-F]{4}$/.test(hex)) fail('bad_escape')
          out += String.fromCharCode(parseInt(hex, 16))
          i += 4
        } else if (fix()) out += e ?? ''
        else fail('bad_escape')
        continue
      }
      if (c < ' ' && !fix()) fail('control_char')
      out += c
    }
  }

  function number() {
    const m = /^[-+]?(?:\d+\.?\d*|\.\d+)(?:[eE][-+]?\d+)?/.exec(text.slice(i, i + 512))
    if (!m) fail('bad_number')
    let raw = m[0]
    if (!/^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][-+]?\d+)?$/.test(raw)) {
      if (!fix()) fail('bad_number')
      raw = raw.replace(/^\+/, '').replace(/^(-?)0+(?=\d)/, '$1').replace(/^(-?)\./, '$10.').replace(/\.(?=[eE]|$)/, '')
    }
    i += m[0].length
    return toNumber(raw)
  }

  function word() {
    const w = /^[A-Za-z_$][\w$]*/.exec(text.slice(i, i + 64))?.[0]
    const strict = { true: true, false: false, null: null }
    const loose = { True: true, False: false, None: null, TRUE: true, FALSE: false, NULL: null, undefined: null }
    if (w && w in strict) {
      i += w.length
      return strict[w]
    }
    if (w && w in loose && fix()) {
      i += w.length
      return loose[w]
    }
    fail(w ? 'unexpected_token' : i >= n ? 'unexpected_end' : 'unexpected_token', { token: w || text[i] || '' })
  }

  function key() {
    const c = text[i]
    if (c === '"' || c === "'") return string()
    const m = /^[\w$-]+/.exec(text.slice(i, i + 256))
    if (m && fix()) {
      i += m[0].length
      return m[0]
    }
    fail(m ? 'unquoted_key' : i >= n ? 'unexpected_end' : 'unexpected_token', { token: m?.[0] || c || '' })
  }

  function container(close) {
    i++
    const isArray = close === ']'
    const out = isArray ? [] : {}
    ws()
    if (text[i] === close) {
      i++
      return out
    }
    for (;;) {
      ws()
      if (isArray) out.push(value())
      else {
        const k = key()
        ws()
        if (text[i] !== ':') fail('expected_colon')
        i++
        set(out, k, value())
      }
      ws()
      if (text[i] === ',') {
        i++
        ws()
        if (text[i] === close) {
          if (!fix()) fail('trailing_comma')
          i++
          return out
        }
        continue
      }
      if (text[i] === close) {
        i++
        return out
      }
      // A missing comma between items on separate lines.
      if (i < n && text[i] !== ']' && text[i] !== '}' && fix()) continue
      fail(i >= n ? 'unexpected_end' : 'unexpected_token', { token: text[i] || '' })
    }
  }

  function value() {
    ws()
    const c = text[i]
    if (c === '{') return container('}')
    if (c === '[') return container(']')
    if (c === '"' || c === "'") return string()
    if (c === '-' || c === '+' || c === '.' || (c >= '0' && c <= '9')) return number()
    return word()
  }

  ws()
  if (i >= n) throw toolError('empty')
  const result = value()
  ws()
  if (i < n) fail('unexpected_token', { token: text[i] })
  return { value: result, repaired }
}

function toNumber(raw) {
  if (/^-?\d+$/.test(raw)) return Number.isSafeInteger(Number(raw)) ? Number(raw) : new JsonNum(raw)
  const digits = raw.replace(/[eE].*$/, '').replace(/[-.]/g, '').replace(/^0+/, '')
  return digits.length > 15 ? new JsonNum(raw) : Number(raw)
}

function isPlainObject(v) {
  return v !== null && typeof v === 'object' && !Array.isArray(v) && !(v instanceof JsonNum)
}

/** `indent`: number of spaces, 'tab', or 0 for one line. */
export function stringifyJson(value, { indent = 2, sortKeys = false } = {}) {
  const pad = indent === 'tab' ? '\t' : ' '.repeat(Number(indent) || 0)
  const nl = pad ? '\n' : ''
  const colon = pad ? ': ' : ':'
  function out(v, depth) {
    if (v instanceof JsonNum) return v.raw
    if (v === null || typeof v !== 'object') return typeof v === 'number' && !Number.isFinite(v) ? 'null' : JSON.stringify(v)
    const inner = pad.repeat(depth + 1)
    const close = nl + pad.repeat(depth)
    if (Array.isArray(v)) {
      return v.length ? `[${nl}${v.map((x) => inner + out(x, depth + 1)).join(`,${nl}`)}${close}]` : '[]'
    }
    const keys = sortKeys ? Object.keys(v).sort() : Object.keys(v)
    return keys.length
      ? `{${nl}${keys.map((k) => inner + JSON.stringify(k) + colon + out(v[k], depth + 1)).join(`,${nl}`)}${close}}`
      : '{}'
  }
  return out(value, 0)
}

/** `$.data.items[3]["odd key"]` */
export function formatPath(parts) {
  return (
    '$' +
    parts
      .map((p) => (typeof p === 'number' ? `[${p}]` : /^[A-Za-z_$][\w$]*$/.test(p) ? `.${p}` : `[${JSON.stringify(p)}]`))
      .join('')
  )
}

/** Paths of numbers that only survive because they were kept as text. */
export function bigNumberPaths(value, parts = [], out = []) {
  if (value instanceof JsonNum) out.push(formatPath(parts))
  else if (Array.isArray(value)) value.forEach((v, i) => bigNumberPaths(v, [...parts, i], out))
  else if (isPlainObject(value)) for (const k of Object.keys(value)) bigNumberPaths(value[k], [...parts, k], out)
  return out
}

/** Undoes JSON string escaping, as many levels as were applied ("{\"a\":1}" → {"a":1}). */
export function unescapeJson(text) {
  let source = text.trim()
  if (!(source.length > 1 && source.startsWith('"') && source.endsWith('"'))) source = `"${source}"`
  let value
  try {
    value = JSON.parse(source)
  } catch {
    // Real newlines inside the pasted text are fine to keep.
    try {
      value = JSON.parse(source.replace(/\r?\n/g, '\\n').replace(/\t/g, '\\t'))
    } catch {
      throw toolError('bad_escaped_string')
    }
  }
  let levels = 1
  while (typeof value === 'string') {
    const t = value.trim()
    if (!(t.length > 1 && t.startsWith('"') && t.endsWith('"'))) break
    try {
      value = JSON.parse(t)
      levels++
    } catch {
      break
    }
  }
  return { text: value, levels }
}

function matchBracket(s, start) {
  let quote = ''
  let depth = 0
  for (let i = start; i < s.length; i++) {
    const c = s[i]
    if (quote) {
      if (c === '\\') i++
      else if (c === quote) quote = ''
    } else if (c === '"' || c === "'") quote = c
    else if (c === '[' || c === '(') depth++
    else if (c === ']' || c === ')') {
      depth--
      if (depth === 0 && c === ']') return i
    }
  }
  throw toolError('path_syntax', { token: s.slice(start) })
}

function parseLiteral(raw) {
  const t = raw.trim()
  if (/^(['"]).*\1$/.test(t)) return t.slice(1, -1)
  if (t === 'true' || t === 'false') return t === 'true'
  if (t === 'null') return null
  if (/^-?\d+(\.\d+)?([eE][-+]?\d+)?$/.test(t)) return toNumber(t)
  throw toolError('path_syntax', { token: t })
}

function scalar(v) {
  return v instanceof JsonNum ? Number(v.raw) : v
}

function sameValue(a, b) {
  if (a instanceof JsonNum || b instanceof JsonNum) {
    const ra = a instanceof JsonNum ? a.raw : typeof a === 'number' ? String(a) : null
    const rb = b instanceof JsonNum ? b.raw : typeof b === 'number' ? String(b) : null
    return ra !== null && ra === rb
  }
  return a === b
}

function parseSelector(inner) {
  const t = inner.trim()
  if (t === '*') return { all: true }
  if (/^-?\d+$/.test(t)) return { index: Number(t) }
  const slice = /^(-?\d*):(-?\d*)$/.exec(t)
  if (slice) return { slice: [slice[1] === '' ? null : Number(slice[1]), slice[2] === '' ? null : Number(slice[2])] }
  if (/^(['"]).*\1$/.test(t)) return { key: t.slice(1, -1) }
  const filter = /^\?\(\s*@((?:\.[\w$-]+)*)\s*(?:(==|!=|<=|>=|<|>)\s*(.+?))?\s*\)$/.exec(t)
  if (filter) {
    return { filter: { path: filter[1].split('.').filter(Boolean), op: filter[2] || '', literal: filter[2] ? parseLiteral(filter[3]) : undefined } }
  }
  throw toolError('path_syntax', { token: t })
}

function children(node) {
  const v = node.value
  if (Array.isArray(v)) return v.map((x, i) => ({ parts: [...node.parts, i], value: x }))
  if (isPlainObject(v)) return Object.keys(v).map((k) => ({ parts: [...node.parts, k], value: v[k] }))
  return []
}

function descendantsAndSelf(node) {
  const out = [node]
  for (const child of children(node)) out.push(...descendantsAndSelf(child))
  return out
}

function testFilter(item, { path, op, literal }) {
  let v = item
  for (const key of path) {
    if (!isPlainObject(v) || !Object.hasOwn(v, key)) return false
    v = v[key]
  }
  if (!op) return true
  if (op === '==') return sameValue(v, literal) || (!(v instanceof JsonNum) && v === literal)
  if (op === '!=') return !(sameValue(v, literal) || (!(v instanceof JsonNum) && v === literal))
  const a = scalar(v)
  const b = scalar(literal)
  if (typeof a !== typeof b || (typeof a !== 'number' && typeof a !== 'string')) return false
  return op === '<' ? a < b : op === '>' ? a > b : op === '<=' ? a <= b : a >= b
}

function select(node, sel) {
  const v = node.value
  if (sel.all) return children(node)
  if (sel.key !== undefined) return isPlainObject(v) && Object.hasOwn(v, sel.key) ? [{ parts: [...node.parts, sel.key], value: v[sel.key] }] : []
  if (!Array.isArray(v)) return sel.filter ? children(node).filter((c) => testFilter(c.value, sel.filter)) : []
  if (sel.index !== undefined) {
    const i = sel.index < 0 ? v.length + sel.index : sel.index
    return i >= 0 && i < v.length ? [{ parts: [...node.parts, i], value: v[i] }] : []
  }
  if (sel.slice) {
    const norm = (x, fallback) => (x === null ? fallback : x < 0 ? Math.max(v.length + x, 0) : Math.min(x, v.length))
    const from = norm(sel.slice[0], 0)
    const to = norm(sel.slice[1], v.length)
    return children(node).slice(from, to)
  }
  return children(node).filter((c) => testFilter(c.value, sel.filter))
}

/** JSONPath subset: $ . .. * [n] [-n] [a:b] ['key'] [?(@.x op value)]. Returns [{ path, value }]. */
export function jsonPath(root, expr) {
  let s = expr.trim()
  if (s.startsWith('$')) s = s.slice(1)
  let nodes = [{ parts: [], value: root }]
  let i = 0
  while (i < s.length) {
    let recursive = false
    if (s.startsWith('..', i)) {
      recursive = true
      i += 2
    } else if (s[i] === '.') i++
    let sel
    if (s[i] === '[') {
      const end = matchBracket(s, i)
      sel = parseSelector(s.slice(i + 1, end))
      i = end + 1
    } else {
      const m = /^(\*|[^.[\]\s]+)/.exec(s.slice(i))
      if (!m) throw toolError('path_syntax', { token: s.slice(i) })
      sel = m[1] === '*' ? { all: true } : { key: m[1] }
      i += m[1].length
    }
    if (recursive) nodes = nodes.flatMap(descendantsAndSelf)
    nodes = nodes.flatMap((node) => select(node, sel))
  }
  return nodes.map((node) => ({ path: formatPath(node.parts), value: node.value }))
}

/** Structural differences, ignoring key order: [{ kind: added|removed|changed, path, a, b }]. */
export function diffJson(a, b, parts = [], out = []) {
  if (isPlainObject(a) && isPlainObject(b)) {
    for (const k of Object.keys(a)) {
      if (!Object.hasOwn(b, k)) out.push({ kind: 'removed', path: formatPath([...parts, k]), a: a[k] })
      else diffJson(a[k], b[k], [...parts, k], out)
    }
    for (const k of Object.keys(b)) if (!Object.hasOwn(a, k)) out.push({ kind: 'added', path: formatPath([...parts, k]), b: b[k] })
  } else if (Array.isArray(a) && Array.isArray(b)) {
    for (let i = 0; i < Math.max(a.length, b.length); i++) {
      if (i >= a.length) out.push({ kind: 'added', path: formatPath([...parts, i]), b: b[i] })
      else if (i >= b.length) out.push({ kind: 'removed', path: formatPath([...parts, i]), a: a[i] })
      else diffJson(a[i], b[i], [...parts, i], out)
    }
  } else if (!(sameValue(a, b) || (a === null && b === null))) {
    out.push({ kind: 'changed', path: formatPath(parts), a, b })
  }
  return out
}

// ---- XML / HTML (browser only) ----

const escText = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
const escAttr = (s) => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;')

export function parseXml(text) {
  if (!text.trim()) throw toolError('empty')
  const doc = new DOMParser().parseFromString(text, 'application/xml')
  const error = doc.getElementsByTagName('parsererror')[0]
  if (error) {
    const detail = /(?:error on )?line \d+ at column \d+:[^\n]*/i.exec(error.textContent)?.[0] || error.textContent.trim().split('\n')[0]
    // WebKit/Chrome say "line 3 at column 5", jsdom "3:5:".
    const at = /line (\d+) at column (\d+)/i.exec(detail) || /^(\d+):(\d+)/.exec(detail)
    throw toolError('xml_invalid', { detail: detail.slice(0, 300), ...(at ? { line: Number(at[1]), col: Number(at[2]) } : {}) })
  }
  return doc
}

function attrsOf(el) {
  return [...el.attributes].map((a) => ` ${a.name}="${escAttr(a.value)}"`).join('')
}

function indentOf(indent) {
  return indent === 'tab' ? '\t' : ' '.repeat(Number(indent) || 0)
}

export function formatXml(text, { indent = 2 } = {}) {
  const doc = parseXml(text)
  const pad = indentOf(indent)
  const nl = pad ? '\n' : ''
  function node(n, depth) {
    const at = pad.repeat(depth)
    switch (n.nodeType) {
      case 1: {
        const kids = [...n.childNodes].filter((c) => !(c.nodeType === 3 && !c.nodeValue.trim()))
        const open = `${at}<${n.tagName}${attrsOf(n)}`
        if (!kids.length) return `${open}/>`
        if (kids.every((c) => c.nodeType === 3 || c.nodeType === 4)) {
          return `${open}>${kids.map((c) => (c.nodeType === 4 ? `<![CDATA[${c.nodeValue}]]>` : escText(c.nodeValue.trim()))).join('')}</${n.tagName}>`
        }
        return `${open}>${nl}${kids.map((c) => node(c, depth + 1)).join(nl)}${nl}${at}</${n.tagName}>`
      }
      case 3:
        return at + escText(n.nodeValue.trim())
      case 4:
        return `${at}<![CDATA[${n.nodeValue}]]>`
      case 7:
        return `${at}<?${n.target} ${n.data}?>`
      case 8:
        return `${at}<!--${n.nodeValue}-->`
      case 10:
        return `<!DOCTYPE ${n.name}${n.publicId ? ` PUBLIC "${n.publicId}" "${n.systemId}"` : n.systemId ? ` SYSTEM "${n.systemId}"` : ''}>`
      default:
        return ''
    }
  }
  // DOMParser drops the <?xml ...?> declaration; keep the one that was pasted.
  const declaration = /^\s*(<\?xml[^?]*\?>)/.exec(text)?.[1]
  return [declaration, ...[...doc.childNodes].map((c) => node(c, 0))].filter(Boolean).join(nl || '')
}

function elementToJson(el) {
  const obj = {}
  for (const a of el.attributes) obj[`@${a.name}`] = a.value
  const text = [...el.childNodes]
    .filter((c) => c.nodeType === 3 || c.nodeType === 4)
    .map((c) => c.nodeValue)
    .join('')
    .trim()
  if (!el.children.length) {
    if (!el.attributes.length) return text
    if (text) obj['#text'] = text
    return obj
  }
  const repeated = new Set()
  for (const child of el.children) {
    const k = child.tagName
    const v = elementToJson(child)
    if (!Object.hasOwn(obj, k)) obj[k] = v
    else if (repeated.has(k)) obj[k].push(v)
    else {
      obj[k] = [obj[k], v]
      repeated.add(k)
    }
  }
  if (text) obj['#text'] = text
  return obj
}

/** Attributes become "@name", text next to child elements "#text", repeated tags arrays. */
export function xmlToJson(text) {
  const root = parseXml(text).documentElement
  return { [root.tagName]: elementToJson(root) }
}

const xmlName = (k) => {
  const name = String(k).replace(/[^\w.:-]/g, '_')
  return /^[A-Za-z_]/.test(name) ? name : `_${name}`
}

export function jsonToXml(value, { indent = 2 } = {}) {
  const pad = indentOf(indent)
  const nl = pad ? '\n' : ''
  const scalarText = (v) => (v instanceof JsonNum ? v.raw : String(v))
  function build(name, v, depth) {
    const at = pad.repeat(depth)
    const tag = xmlName(name)
    if (Array.isArray(v)) return v.map((x) => build(name, x, depth)).join(nl)
    if (v === null) return `${at}<${tag}/>`
    if (!isPlainObject(v)) return `${at}<${tag}>${escText(scalarText(v))}</${tag}>`
    const keys = Object.keys(v)
    const attrs = keys
      .filter((k) => k.startsWith('@'))
      .map((k) => ` ${xmlName(k.slice(1))}="${escAttr(v[k] === null ? '' : scalarText(v[k]))}"`)
      .join('')
    const text = Object.hasOwn(v, '#text') && v['#text'] !== null ? escText(scalarText(v['#text'])) : ''
    const kids = keys.filter((k) => !k.startsWith('@') && k !== '#text')
    if (!kids.length) return text ? `${at}<${tag}${attrs}>${text}</${tag}>` : `${at}<${tag}${attrs}/>`
    const body = kids.map((k) => build(k, v[k], depth + 1))
    if (text) body.push(pad.repeat(depth + 1) + text)
    return `${at}<${tag}${attrs}>${nl}${body.join(nl)}${nl}${at}</${tag}>`
  }
  const keys = isPlainObject(value) ? Object.keys(value) : []
  const body = keys.length === 1 && !Array.isArray(value[keys[0]]) ? build(keys[0], value[keys[0]], 0) : build('root', value, 0)
  return `<?xml version="1.0" encoding="UTF-8"?>${nl || '\n'}${body}`
}

const VOID = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'])
const RAW = new Set(['script', 'style', 'pre', 'textarea'])
const INLINE = new Set(['a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'dfn', 'em', 'i', 'img', 'kbd', 'label', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr'])

/** Whole documents go through DOMParser; fragments through <template>, which adds no <html>/<body>. */
export function parseHtml(text) {
  if (!text.trim()) throw toolError('empty')
  if (/^\s*(?:<!--[\s\S]*?-->\s*)*(?:<!doctype|<html[\s>])/i.test(text)) {
    const doc = new DOMParser().parseFromString(text, 'text/html')
    return [doc.doctype, doc.documentElement].filter(Boolean)
  }
  const template = document.createElement('template')
  template.innerHTML = text
  return [...template.content.childNodes]
}

const htmlText = (s) => escText(s).replace(/ /g, '&nbsp;')

function htmlAttrs(el) {
  return [...el.attributes].map((a) => (a.value === '' ? ` ${a.name}` : ` ${a.name}="${escAttr(a.value)}"`)).join('')
}

export function formatHtml(text, { indent = 2 } = {}) {
  const pad = indentOf(indent)
  const nl = pad ? '\n' : ''
  const isInline = (n) => n.nodeType === 3 || n.nodeType === 8 || (n.nodeType === 1 && INLINE.has(n.localName))
  function inline(n) {
    if (n.nodeType === 3) return htmlText(n.nodeValue.replace(/\s+/g, ' '))
    if (n.nodeType === 8) return `<!--${n.nodeValue}-->`
    const tag = n.localName
    if (VOID.has(tag)) return `<${tag}${htmlAttrs(n)}>`
    return `<${tag}${htmlAttrs(n)}>${[...n.childNodes].map(inline).join('')}</${tag}>`
  }
  function node(n, depth) {
    const at = pad.repeat(depth)
    if (n.nodeType === 10) return `<!DOCTYPE ${n.name}>`
    if (n.nodeType === 3) return at + htmlText(n.nodeValue.replace(/\s+/g, ' ').trim())
    if (n.nodeType === 8) return `${at}<!--${n.nodeValue}-->`
    if (n.nodeType !== 1) return ''
    const tag = n.localName
    const open = `${at}<${tag}${htmlAttrs(n)}>`
    if (VOID.has(tag)) return open
    if (RAW.has(tag)) return `${open}${tag === 'pre' || tag === 'textarea' ? n.innerHTML : n.textContent}</${tag}>`
    const kids = [...(tag === 'template' ? n.content.childNodes : n.childNodes)].filter((c) => !(c.nodeType === 3 && !c.nodeValue.trim()))
    if (!kids.length) return `${open}</${tag}>`
    if (kids.every(isInline)) return `${open}${kids.map(inline).join('').trim()}</${tag}>`
    return `${open}${nl}${kids.map((c) => node(c, depth + 1)).join(nl)}${nl}${at}</${tag}>`
  }
  return parseHtml(text)
    .filter((c) => !(c.nodeType === 3 && !c.nodeValue.trim()))
    .map((c) => node(c, 0))
    .join(nl)
}

function nodeToJson(n) {
  if (n.nodeType === 3) {
    const t = n.nodeValue.replace(/\s+/g, ' ').trim()
    return t || undefined
  }
  if (n.nodeType !== 1) return undefined
  const out = { tag: n.localName }
  if (n.attributes.length) out.attrs = Object.fromEntries([...n.attributes].map((a) => [a.name, a.value]))
  if (RAW.has(n.localName)) {
    if (n.textContent) out.text = n.textContent
    return out
  }
  const kids = [...(n.localName === 'template' ? n.content.childNodes : n.childNodes)].map(nodeToJson).filter((c) => c !== undefined)
  if (kids.length === 1 && typeof kids[0] === 'string') out.text = kids[0]
  else if (kids.length) out.children = kids
  return out
}

function tableToJson(table) {
  const rows = [...table.rows]
  const cells = (row) => [...row.cells].map((c) => c.textContent.replace(/\s+/g, ' ').trim())
  if (!rows.length) return []
  const headerRow = table.tHead?.rows[0] || rows[0]
  const seen = new Map()
  const keys = cells(headerRow).map((name, i) => {
    const base = name || `col_${i + 1}`
    const count = (seen.get(base) || 0) + 1
    seen.set(base, count)
    return count > 1 ? `${base}_${count}` : base
  })
  return rows
    .filter((row) => row !== headerRow)
    .map((row) => Object.fromEntries(cells(row).map((v, i) => [keys[i] ?? `col_${i + 1}`, v])))
}

/** mode 'tree': elements as { tag, attrs, text|children }; mode 'tables': each <table> as an array of row objects. */
export function htmlToJson(text, mode = 'tree') {
  const nodes = parseHtml(text)
  if (mode === 'tables') {
    const tables = nodes.flatMap((n) => (n.nodeType !== 1 ? [] : n.localName === 'table' ? [n] : [...n.querySelectorAll('table')]))
    if (!tables.length) throw toolError('no_table')
    if (tables.length === 1) return tableToJson(tables[0])
    return Object.fromEntries(tables.map((t, i) => [t.id || `table_${i + 1}`, tableToJson(t)]))
  }
  const json = nodes.map(nodeToJson).filter((c) => c !== undefined)
  return json.length === 1 ? json[0] : json
}

/** XPath over XML. Prefixes resolve from the root element; elements in a default namespace use the prefix "d". */
export function xpathQuery(text, expr) {
  const doc = parseXml(text)
  const root = doc.documentElement
  const resolver = { lookupNamespaceURI: (prefix) => (prefix === 'd' ? root.namespaceURI : root.lookupNamespaceURI(prefix)) }
  let result
  try {
    result = doc.evaluate(expr, doc, resolver, 0, null)
  } catch (error) {
    throw toolError('xpath_invalid', { detail: String(error.message || error).slice(0, 200) })
  }
  if (result.resultType === 1) return { count: 1, items: [String(result.numberValue)] }
  if (result.resultType === 2) return { count: 1, items: [result.stringValue] }
  if (result.resultType === 3) return { count: 1, items: [String(result.booleanValue)] }
  const items = []
  const serializer = new XMLSerializer()
  for (let node = result.iterateNext(); node; node = result.iterateNext()) {
    if (node.nodeType === 1) {
      const xml = serializer.serializeToString(node)
      try {
        items.push(formatXml(xml))
      } catch {
        items.push(xml)
      }
    } else items.push(node.nodeValue ?? node.textContent ?? '')
  }
  return { count: items.length, items }
}

const BLOCK = /^(address|article|aside|blockquote|br|dd|div|dl|dt|fieldset|figcaption|figure|footer|form|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|table|tbody|td|tfoot|th|thead|tr|ul)$/

function plainText(nodes) {
  let out = ''
  const walk = (n) => {
    if (n.nodeType === 3) out += n.nodeValue.replace(/\s+/g, ' ')
    if (n.nodeType !== 1 || n.localName === 'script' || n.localName === 'style') return
    const block = BLOCK.test(n.localName)
    if (block) out += '\n'
    for (const c of n.localName === 'template' ? n.content.childNodes : n.childNodes) walk(c)
    if (block) out += '\n'
  }
  nodes.forEach(walk)
  return out
    .split('\n')
    .map((line) => line.trim())
    .filter(Boolean)
    .join('\n')
}

/** mode: links | images | text | selector (CSS selector, matches as { tag, attrs, text|children }). */
export function extractHtml(text, mode, selector = '') {
  const nodes = parseHtml(text)
  const all = (sel) => {
    try {
      return nodes.flatMap((n) => (n.nodeType !== 1 ? [] : [...(n.matches(sel) ? [n] : []), ...n.querySelectorAll(sel)]))
    } catch {
      throw toolError('selector_invalid', { selector: sel })
    }
  }
  if (mode === 'text') return plainText(nodes)
  if (mode === 'links') return all('a[href]').map((a) => ({ text: a.textContent.replace(/\s+/g, ' ').trim(), href: a.getAttribute('href') }))
  if (mode === 'images') return all('img[src]').map((img) => ({ src: img.getAttribute('src'), alt: img.getAttribute('alt') || '' }))
  if (!selector.trim()) return []
  return all(selector).map(nodeToJson)
}

export function encodeEntities(text) {
  return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;')
}

/** A <textarea> decodes entities without running or loading anything. */
export function decodeEntities(text) {
  const area = document.createElement('textarea')
  area.innerHTML = text
  return area.value
}
