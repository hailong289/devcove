// Second batch of data tools: codecs, signatures, timestamps, CSV / query string, code generation, JSON Schema.
import { JsonNum, parseJson, stringifyJson } from './dataTools.js'

function toolError(code, params = {}) {
  const error = new Error(code)
  error.code = code
  error.params = params
  return error
}

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v) && !(v instanceof JsonNum)
const scalarText = (v) => (v === null || v === undefined ? '' : v instanceof JsonNum ? v.raw : typeof v === 'object' ? stringifyJson(v, { indent: 0 }) : String(v))

// ---- HMAC ----

/**
 * The text that gets signed. 'query': top-level keys sorted, joined as k=v&k=v (nested values as compact JSON);
 * 'json-sorted': compact JSON with keys sorted at every level; 'raw': the input as pasted.
 */
export function canonicalString(input, mode, { skipEmpty = false } = {}) {
  if (mode === 'raw') return input
  const value = parseJson(input, { lenient: true }).value
  if (mode === 'json-sorted') return stringifyJson(value, { indent: 0, sortKeys: true })
  if (!isObject(value)) throw toolError('need_object')
  return Object.keys(value)
    .sort()
    .filter((k) => !skipEmpty || (value[k] !== null && value[k] !== ''))
    .map((k) => `${k}=${scalarText(value[k])}`)
    .join('&')
}

export async function hmac(message, secret, algorithm = 'SHA-256', encoding = 'hex') {
  const enc = new TextEncoder()
  const key = await crypto.subtle.importKey('raw', enc.encode(secret), { name: 'HMAC', hash: algorithm }, false, ['sign'])
  const bytes = new Uint8Array(await crypto.subtle.sign('HMAC', key, enc.encode(message)))
  if (encoding === 'base64') return btoa(String.fromCharCode(...bytes))
  return [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('')
}

// ---- Base64 / URL ----

export function encodeBase64(text, { urlSafe = false } = {}) {
  const bytes = new TextEncoder().encode(text)
  let binary = ''
  for (let i = 0; i < bytes.length; i += 0x8000) binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000))
  const b64 = btoa(binary)
  return urlSafe ? b64.replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '') : b64
}

/** Accepts standard and URL-safe alphabets, with or without padding or line breaks. */
export function decodeBase64(text) {
  let b64 = text.replace(/\s+/g, '').replace(/-/g, '+').replace(/_/g, '/')
  if (!/^[A-Za-z0-9+/]*={0,2}$/.test(b64)) throw toolError('bad_base64')
  b64 += '='.repeat((4 - (b64.length % 4)) % 4)
  let binary
  try {
    binary = atob(b64)
  } catch {
    throw toolError('bad_base64')
  }
  return new TextDecoder('utf-8').decode(Uint8Array.from(binary, (c) => c.charCodeAt(0)))
}

export function decodeUrl(text) {
  try {
    // Form encoding writes spaces as "+".
    return decodeURIComponent(text.replace(/\+/g, ' '))
  } catch {
    throw toolError('bad_url_encoding')
  }
}

// ---- JWT ----

const TIME_CLAIMS = ['exp', 'iat', 'nbf', 'auth_time']

export function decodeJwt(token) {
  const parts = token.trim().replace(/^Bearer\s+/i, '').split('.')
  if (parts.length < 2) throw toolError('bad_jwt')
  const part = (s) => {
    try {
      return parseJson(decodeBase64(s)).value
    } catch {
      throw toolError('bad_jwt')
    }
  }
  const header = part(parts[0])
  const payload = part(parts[1])
  const times = {}
  if (isObject(payload)) {
    for (const claim of TIME_CLAIMS) {
      if (typeof payload[claim] === 'number') times[claim] = formatDate(new Date(payload[claim] * 1000))
    }
  }
  const expired = isObject(payload) && typeof payload.exp === 'number' ? payload.exp * 1000 < Date.now() : null
  return { header, payload, signature: parts[2] || '', times, expired }
}

const JWT_HMAC = { HS256: 'SHA-256', HS384: 'SHA-384', HS512: 'SHA-512' }

/** true / false for an HS256/384/512 token signed with `secret`; null for other algorithms (RS256, ES256, none…). */
export async function verifyJwt(token, secret) {
  const parts = token.trim().replace(/^Bearer\s+/i, '').split('.')
  const algorithm = JWT_HMAC[decodeJwt(token).header?.alg]
  if (!algorithm || parts.length !== 3) return null
  const expected = await hmac(`${parts[0]}.${parts[1]}`, secret, algorithm, 'base64')
  return expected.replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '') === parts[2]
}

// ---- Timestamps ----

const pad2 = (n) => String(n).padStart(2, '0')

/** Local wall time with its UTC offset, e.g. 2026-12-16 10:21:04 +07:00. */
export function formatDate(date) {
  const offset = -date.getTimezoneOffset()
  const sign = offset >= 0 ? '+' : '-'
  const abs = Math.abs(offset)
  return (
    `${date.getFullYear()}-${pad2(date.getMonth() + 1)}-${pad2(date.getDate())} ` +
    `${pad2(date.getHours())}:${pad2(date.getMinutes())}:${pad2(date.getSeconds())} ${sign}${pad2(Math.floor(abs / 60))}:${pad2(abs % 60)}`
  )
}

function parseMoment(raw) {
  const t = raw.trim()
  if (/^-?\d{9,11}(\.\d+)?$/.test(t)) return { date: new Date(Number(t) * 1000), unit: 's' }
  if (/^-?\d{12,14}$/.test(t)) return { date: new Date(Number(t)), unit: 'ms' }
  if (/^-?\d{15,17}$/.test(t)) return { date: new Date(Number(t) / 1000), unit: 'µs' }
  // "2026-12-16 10:21:04" (MySQL style) reads as local time.
  const date = new Date(/^\d{4}-\d{2}-\d{2} \d/.test(t) ? t.replace(' ', 'T') : t)
  return Number.isNaN(date.getTime()) ? null : { date, unit: 'date' }
}

/** One result per non-empty line: { input, ok, local, utc, seconds, millis }. */
export function convertTimes(text) {
  return text
    .split('\n')
    .map((line) => line.trim())
    .filter(Boolean)
    .map((input) => {
      const moment = parseMoment(input)
      if (!moment) return { input, ok: false }
      const ms = moment.date.getTime()
      return { input, ok: true, unit: moment.unit, local: formatDate(moment.date), utc: moment.date.toISOString(), seconds: Math.floor(ms / 1000), millis: ms }
    })
}

/** Tooltip for numbers that look like Unix timestamps (seconds or milliseconds, years 2001–2099). */
export function timestampHint(value) {
  if (typeof value !== 'number' || !Number.isInteger(value)) return ''
  if (value >= 1e9 && value < 4.1e9) return formatDate(new Date(value * 1000))
  if (value >= 1e12 && value < 4.1e12) return formatDate(new Date(value))
  return ''
}

// ---- CSV ----

function detectDelimiter(text) {
  const first = text.split('\n', 1)[0]
  return [',', ';', '\t', '|'].sort((a, b) => first.split(b).length - first.split(a).length)[0]
}

export function jsonToCsv(value, { delimiter = ',' } = {}) {
  const sep = delimiter === 'auto' ? ',' : delimiter
  const rows = Array.isArray(value) ? value : [value]
  if (rows.every(Array.isArray)) return rows.map((r) => r.map((c) => csvCell(c, sep)).join(sep)).join('\n')
  const columns = []
  for (const row of rows) {
    if (!isObject(row)) throw toolError('need_rows')
    for (const k of Object.keys(row)) if (!columns.includes(k)) columns.push(k)
  }
  return [columns.map((c) => csvCell(c, sep)).join(sep), ...rows.map((row) => columns.map((c) => csvCell(row[c], sep)).join(sep))].join('\n')
}

function csvCell(v, sep) {
  const s = scalarText(v)
  return s.includes(sep) || s.includes('"') || s.includes('\n') || s.includes('\r') ? `"${s.replace(/"/g, '""')}"` : s
}

/** RFC 4180: quoted fields may hold the delimiter, quotes ("") and line breaks. First row is the header. */
export function csvToJson(text, { delimiter = 'auto' } = {}) {
  const sep = delimiter === 'auto' ? detectDelimiter(text) : delimiter
  const rows = []
  let row = []
  let cell = ''
  let quoted = false
  for (let i = 0; i < text.length; i++) {
    const c = text[i]
    if (quoted) {
      if (c === '"' && text[i + 1] === '"') {
        cell += '"'
        i++
      } else if (c === '"') quoted = false
      else cell += c
    } else if (c === '"' && cell === '') quoted = true
    else if (c === sep) {
      row.push(cell)
      cell = ''
    } else if (c === '\n' || c === '\r') {
      if (c === '\r' && text[i + 1] === '\n') i++
      row.push(cell)
      rows.push(row)
      row = []
      cell = ''
    } else cell += c
  }
  if (cell !== '' || row.length) {
    row.push(cell)
    rows.push(row)
  }
  const data = rows.filter((r) => r.some((c) => c !== ''))
  if (!data.length) throw toolError('empty')
  const header = data[0].map((h, i) => h.trim() || `col_${i + 1}`)
  return data.slice(1).map((r) => Object.fromEntries(header.map((h, i) => [h, r[i] ?? ''])))
}

// ---- Query string (PHP http_build_query / parse_str style) ----

export function jsonToQuery(value) {
  if (!isObject(value) && !Array.isArray(value)) throw toolError('need_object')
  const pairs = []
  const walk = (v, key) => {
    if (Array.isArray(v) || isObject(v)) {
      for (const k of Object.keys(v)) walk(v[k], key ? `${key}[${k}]` : k)
    } else if (v !== null) {
      pairs.push(`${encodeURIComponent(key).replace(/%5B/g, '[').replace(/%5D/g, ']')}=${encodeURIComponent(v === true ? '1' : v === false ? '0' : scalarText(v))}`)
    }
  }
  walk(value, '')
  return pairs.join('&')
}

export function queryToJson(text) {
  let source = text.trim()
  const q = source.indexOf('?')
  if (q >= 0) source = source.slice(q + 1)
  source = source.replace(/#.*$/, '')
  const out = {}
  for (const part of source.split('&')) {
    if (!part) continue
    const eq = part.indexOf('=')
    const rawKey = decodeUrl(eq < 0 ? part : part.slice(0, eq))
    const value = eq < 0 ? '' : decodeUrl(part.slice(eq + 1))
    const m = /^([^[]*)((?:\[[^\]]*\])*)$/.exec(rawKey)
    const path = [m ? m[1] : rawKey, ...(m ? [...m[2].matchAll(/\[([^\]]*)\]/g)].map((x) => x[1]) : [])]
    let node = out
    path.forEach((key, i) => {
      const last = i === path.length - 1
      if (Array.isArray(node) && key === '') key = String(node.length)
      if (last) {
        if (Array.isArray(node)) node.push(value)
        else node[key] = value
        return
      }
      const nextIsPush = path[i + 1] === ''
      if (node[key] === undefined || typeof node[key] !== 'object') node[key] = nextIsPush ? [] : {}
      node = node[key]
    })
  }
  return out
}

// ---- Type inference shared by code generation and JSON Schema ----

function typeOf(v) {
  if (v === null) return { kind: 'null' }
  if (v instanceof JsonNum) return { kind: /[.eE]/.test(v.raw) ? 'float' : 'int', big: true }
  if (Array.isArray(v)) return { kind: 'array', item: v.reduce((acc, x) => mergeType(acc, typeOf(x)), null) || { kind: 'any' } }
  if (isObject(v)) {
    const fields = {}
    for (const k of Object.keys(v)) fields[k] = { type: typeOf(v[k]), optional: false }
    return { kind: 'object', fields }
  }
  if (typeof v === 'number') return { kind: Number.isInteger(v) ? 'int' : 'float' }
  return { kind: typeof v === 'boolean' ? 'bool' : 'string' }
}

function mergeType(a, b) {
  if (!a) return b
  if (!b) return a
  if (a.kind === 'null') return { ...b, nullable: true }
  if (b.kind === 'null') return { ...a, nullable: true }
  const nullable = a.nullable || b.nullable
  if (a.kind === b.kind) {
    if (a.kind === 'object') {
      const fields = {}
      for (const k of new Set([...Object.keys(a.fields), ...Object.keys(b.fields)])) {
        const fa = a.fields[k]
        const fb = b.fields[k]
        fields[k] = { type: mergeType(fa?.type, fb?.type), optional: !fa || !fb || fa.optional || fb.optional }
      }
      return { kind: 'object', fields, nullable }
    }
    if (a.kind === 'array') return { kind: 'array', item: mergeType(a.item, b.item), nullable }
    return { ...a, nullable, big: a.big || b.big }
  }
  if ((a.kind === 'int' && b.kind === 'float') || (a.kind === 'float' && b.kind === 'int')) return { kind: 'float', nullable }
  return { kind: 'any', nullable }
}

export function inferType(value) {
  return typeOf(value)
}

const pascal = (s) =>
  String(s)
    .replace(/[^A-Za-z0-9]+(.)?/g, (_, c) => (c ? c.toUpperCase() : ''))
    .replace(/^./, (c) => c.toUpperCase())
    .replace(/^(\d)/, '_$1') || 'Item'
const camel = (s) => pascal(s).replace(/^./, (c) => c.toLowerCase())
const singular = (s) => (/ies$/i.test(s) ? s.replace(/ies$/i, 'y') : /ses$/i.test(s) ? s.replace(/es$/i, '') : /s$/i.test(s) ? s.slice(0, -1) : `${s}Item`)

/** Collects named object types depth-first so nested classes come after the one that uses them. */
function collectClasses(type, name, out = [], used = new Set()) {
  if (type?.kind === 'array') return collectClasses(type.item, singular(name), out, used)
  if (type?.kind !== 'object') return out
  let className = pascal(name)
  for (let n = 2; used.has(className); n++) className = `${pascal(name)}${n}`
  used.add(className)
  const entry = { name: className, type, fieldClasses: {} }
  out.push(entry)
  for (const [key, field] of Object.entries(type.fields)) {
    const before = out.length
    collectClasses(field.type, key, out, used)
    if (out.length > before) entry.fieldClasses[key] = out[before].name
  }
  return out
}

export function generateTypeScript(value, rootName = 'Root') {
  const classes = collectClasses(typeOf(value), rootName)
  if (!classes.length) throw toolError('need_object')
  const ts = (type, cls) => {
    if (!type) return 'unknown'
    const base =
      type.kind === 'object'
        ? cls
        : type.kind === 'array'
          ? `${ts(type.item, cls)}[]`
          : { string: 'string', int: type.big ? 'string' : 'number', float: 'number', bool: 'boolean', null: 'null', any: 'unknown' }[type.kind]
    return type.nullable ? `${base} | null` : base
  }
  return classes
    .map(({ name, type, fieldClasses }) => {
      const lines = Object.entries(type.fields).map(([k, f]) => {
        const key = /^[A-Za-z_$][\w$]*$/.test(k) ? k : JSON.stringify(k)
        return `  ${key}${f.optional ? '?' : ''}: ${ts(f.type, fieldClasses[k])}`
      })
      return `export interface ${name} {\n${lines.join('\n')}\n}`
    })
    .join('\n\n')
}

export function generatePhpClasses(value, rootName = 'Root') {
  const classes = collectClasses(typeOf(value), rootName)
  if (!classes.length) throw toolError('need_object')
  const phpType = (type, cls) => {
    const base = !type ? 'mixed' : type.kind === 'object' ? cls : type.kind === 'array' ? 'array' : { string: 'string', int: type.big ? 'string' : 'int', float: 'float', bool: 'bool', null: 'mixed', any: 'mixed' }[type.kind]
    return base !== 'mixed' && type?.nullable ? `?${base}` : base
  }
  const fromValue = (type, cls, access, optional) => {
    if (type?.kind === 'object') return optional ? `isset(${access}) ? ${cls}::fromArray(${access}) : null` : `${cls}::fromArray(${access})`
    if (type?.kind === 'array' && type.item?.kind === 'object') return `array_map(static fn (array $item): ${cls} => ${cls}::fromArray($item), ${access} ?? [])`
    if (type?.big) return optional ? `isset(${access}) ? (string) ${access} : null` : `(string) ${access}`
    return optional ? `${access} ?? null` : access
  }
  return (
    '<?php\n\n' +
    classes
      .map(({ name, type, fieldClasses }) => {
        const fields = Object.entries(type.fields).map(([k, f]) => ({
          access: `$data['${k.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}']`,
          prop: camel(k),
          f,
          cls: fieldClasses[k],
          optional: f.optional || !!f.type?.nullable || f.type?.kind === 'null',
        }))
        // Optional (= null) parameters go last: PHP deprecates optional-before-required.
        const params = [...fields].sort((a, b) => a.optional - b.optional).map(({ prop, f, cls, optional }) => {
          const doc = f.type?.kind === 'array' ? `        /** @var list<${f.type.item?.kind === 'object' ? cls : phpType(f.type.item)}> */\n` : ''
          let typeName = phpType(f.type, cls)
          if (optional && typeName !== 'mixed' && !typeName.startsWith('?')) typeName = `?${typeName}`
          return `${doc}        public readonly ${typeName} $${prop}${optional ? ' = null' : ''},`
        })
        const args = fields.map(({ access, prop, f, cls, optional }) => `            ${prop}: ${fromValue(f.type, cls, access, optional)},`)
        return (
          `final class ${name}\n{\n    public function __construct(\n${params.join('\n')}\n    ) {\n    }\n\n` +
          `    public static function fromArray(array $data): self\n    {\n        return new self(\n${args.join('\n')}\n        );\n    }\n}`
        )
      })
      .join('\n\n')
  )
}

export function generateLaravelRules(value) {
  const root = typeOf(value)
  if (root.kind !== 'object' && root.kind !== 'array') throw toolError('need_object')
  const rules = []
  const ruleFor = (type, optional) => {
    const nullable = type?.nullable || type?.kind === 'null'
    const parts = optional ? ['sometimes'] : nullable ? [] : ['required']
    if (nullable) parts.push('nullable')
    const kind = { string: 'string', int: type?.big ? 'string' : 'integer', float: 'numeric', bool: 'boolean', object: 'array', array: 'array' }[type?.kind]
    if (kind) parts.push(kind)
    return parts.join('|')
  }
  const walk = (type, path) => {
    if (type?.kind === 'object') {
      for (const [k, f] of Object.entries(type.fields)) {
        const key = path ? `${path}.${k}` : k
        rules.push([key, ruleFor(f.type, f.optional)])
        walk(f.type, key)
      }
    } else if (type?.kind === 'array') {
      const key = path ? `${path}.*` : '*'
      if (type.item && type.item.kind !== 'object' && type.item.kind !== 'any') rules.push([key, ruleFor(type.item, false)])
      walk(type.item, key)
    }
  }
  walk(root, '')
  return `[\n${rules.map(([k, r]) => `    '${k}' => '${r}',`).join('\n')}\n]`
}

// ---- curl ----

const shellQuote = (s) => `'${String(s).replace(/'/g, `'\\''`)}'`

export function buildCurl({ method = 'POST', url = '', headers = '', json = true, body = '' }) {
  const lines = [`curl -X ${method} ${shellQuote(url || 'https://example.test/api')}`]
  if (json && body.trim()) lines.push(`-H ${shellQuote('Content-Type: application/json')}`)
  for (const header of headers.split('\n').map((h) => h.trim()).filter(Boolean)) lines.push(`-H ${shellQuote(header)}`)
  if (body.trim()) lines.push(`--data-raw ${shellQuote(body)}`)
  return lines.join(' \\\n  ')
}

// ---- JSON Schema ----

function typeToSchema(type) {
  if (!type || type.kind === 'any') return {}
  // Schema describes the JSON itself, where a 20-digit id is still an integer.
  const names = { string: 'string', int: 'integer', float: 'number', bool: 'boolean', null: 'null', object: 'object', array: 'array' }
  const schema = { type: type.nullable && type.kind !== 'null' ? [names[type.kind], 'null'] : names[type.kind] }
  if (type.kind === 'object') {
    schema.properties = Object.fromEntries(Object.entries(type.fields).map(([k, f]) => [k, typeToSchema(f.type)]))
    const required = Object.entries(type.fields).filter(([, f]) => !f.optional).map(([k]) => k)
    if (required.length) schema.required = required
  }
  if (type.kind === 'array') schema.items = typeToSchema(type.item)
  return schema
}

export function inferSchema(value) {
  return { $schema: 'https://json-schema.org/draft/2020-12/schema', ...typeToSchema(typeOf(value)) }
}

const jsonType = (v) => {
  if (v === null) return 'null'
  if (Array.isArray(v)) return 'array'
  if (v instanceof JsonNum) return /[.eE]/.test(v.raw) ? 'number' : 'integer'
  if (typeof v === 'number') return Number.isInteger(v) ? 'integer' : 'number'
  return typeof v === 'object' ? 'object' : typeof v
}

/** Common JSON Schema keywords (types, properties, required, items, enum/const, bounds, pattern, combinators, local $ref). */
export function validateSchema(value, schema) {
  const errors = []
  const resolve = (ref) => {
    if (!ref.startsWith('#')) throw toolError('schema_ref', { ref })
    let node = schema
    for (const raw of ref.slice(1).split('/').filter(Boolean)) {
      const key = raw.replace(/~1/g, '/').replace(/~0/g, '~')
      if (!isObject(node) || !(key in node)) throw toolError('schema_ref', { ref })
      node = node[key]
    }
    return node
  }
  const check = (v, s, path, out) => {
    if (s === true || s === undefined) return
    if (s === false) return out.push({ path, code: 'false' })
    if (s.$ref) return check(v, resolve(s.$ref), path, out)
    const t = jsonType(v)
    if (s.type !== undefined) {
      const types = Array.isArray(s.type) ? s.type : [s.type]
      if (!types.some((x) => x === t || (x === 'number' && t === 'integer'))) return out.push({ path, code: 'type', params: { expected: types.join(' | '), actual: t } })
    }
    if (s.enum && !s.enum.some((x) => stringifyJson(x, { indent: 0 }) === stringifyJson(v, { indent: 0 }))) out.push({ path, code: 'enum', params: { values: s.enum.map((x) => stringifyJson(x, { indent: 0 })).join(', ') } })
    if (s.const !== undefined && stringifyJson(s.const, { indent: 0 }) !== stringifyJson(v, { indent: 0 })) out.push({ path, code: 'const', params: { value: stringifyJson(s.const, { indent: 0 }) } })
    if (t === 'integer' || t === 'number') {
      const n = v instanceof JsonNum ? Number(v.raw) : v
      if (s.minimum !== undefined && n < s.minimum) out.push({ path, code: 'minimum', params: { limit: s.minimum } })
      if (s.maximum !== undefined && n > s.maximum) out.push({ path, code: 'maximum', params: { limit: s.maximum } })
    }
    if (t === 'string') {
      const len = [...v].length
      if (s.minLength !== undefined && len < s.minLength) out.push({ path, code: 'minLength', params: { limit: s.minLength } })
      if (s.maxLength !== undefined && len > s.maxLength) out.push({ path, code: 'maxLength', params: { limit: s.maxLength } })
      if (s.pattern !== undefined && !new RegExp(s.pattern, 'u').test(v)) out.push({ path, code: 'pattern', params: { pattern: s.pattern } })
    }
    if (t === 'object') {
      for (const k of s.required || []) if (!Object.hasOwn(v, k)) out.push({ path, code: 'required', params: { key: k } })
      for (const [k, sub] of Object.entries(s.properties || {})) if (Object.hasOwn(v, k)) check(v[k], sub, `${path}.${k}`, out)
      if (s.additionalProperties !== undefined && s.additionalProperties !== true) {
        for (const k of Object.keys(v)) {
          if (s.properties && Object.hasOwn(s.properties, k)) continue
          if (s.additionalProperties === false) out.push({ path, code: 'additional', params: { key: k } })
          else check(v[k], s.additionalProperties, `${path}.${k}`, out)
        }
      }
    }
    if (t === 'array') {
      if (s.minItems !== undefined && v.length < s.minItems) out.push({ path, code: 'minItems', params: { limit: s.minItems } })
      if (s.maxItems !== undefined && v.length > s.maxItems) out.push({ path, code: 'maxItems', params: { limit: s.maxItems } })
      if (isObject(s.items) || typeof s.items === 'boolean') v.forEach((x, i) => check(x, s.items, `${path}[${i}]`, out))
    }
    for (const sub of s.allOf || []) check(v, sub, path, out)
    const passes = (sub) => {
      const tmp = []
      check(v, sub, path, tmp)
      return tmp.length === 0
    }
    if (s.anyOf && !s.anyOf.some(passes)) out.push({ path, code: 'anyOf' })
    if (s.oneOf && s.oneOf.filter(passes).length !== 1) out.push({ path, code: 'oneOf' })
    if (s.not && passes(s.not)) out.push({ path, code: 'not' })
  }
  if (!isObject(schema) && typeof schema !== 'boolean') throw toolError('need_object')
  check(value, schema, '$', errors)
  return errors
}

// ---- SQL INSERT ----

const SQL_BATCH = 500
const sqlIdent = (name) => `\`${String(name).replace(/`/g, '``')}\``
// MySQL's default sql_mode treats backslash as an escape, so it is doubled along with the quote.
const sqlString = (s) => `'${s.replace(/\\/g, '\\\\').replace(/'/g, "''").replace(/\n/g, '\\n').replace(/\r/g, '\\r').replace(/\0/g, '\\0')}'`
function sqlValue(v) {
  if (v === undefined) return 'DEFAULT'
  if (v === null) return 'NULL'
  if (v instanceof JsonNum) return v.raw
  if (typeof v === 'boolean') return v ? '1' : '0'
  if (typeof v === 'number') return String(v)
  return sqlString(typeof v === 'string' ? v : stringifyJson(v, { indent: 0 }))
}

/** MySQL INSERT statements for an array of objects (or one object), 500 rows per statement; nested values become JSON text. */
export function jsonToSql(value, table = 'items') {
  const rows = isObject(value) ? [value] : value
  if (!Array.isArray(rows) || !rows.length || !rows.every(isObject)) throw toolError('need_rows')
  const columns = [...new Set(rows.flatMap((row) => Object.keys(row)))]
  const head = `INSERT INTO ${sqlIdent(table || 'items')} (${columns.map(sqlIdent).join(', ')}) VALUES`
  const statements = []
  for (let i = 0; i < rows.length; i += SQL_BATCH) {
    const values = rows.slice(i, i + SQL_BATCH).map((row) => `  (${columns.map((c) => sqlValue(row[c])).join(', ')})`)
    statements.push(`${head}\n${values.join(',\n')};`)
  }
  return statements.join('\n\n')
}

// ---- IDs and random strings ----

const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'
export const RANDOM_ALPHABETS = {
  alnum: 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789',
  hex: '0123456789abcdef',
  symbols: 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789!@#$%^&*()-_=+[]{};:,.?',
}
const hexOf = (bytes) => [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('')

function uuidV7(now) {
  const bytes = crypto.getRandomValues(new Uint8Array(16))
  let ms = now
  for (let i = 5; i >= 0; i--) {
    bytes[i] = ms % 256
    ms = Math.floor(ms / 256)
  }
  bytes[6] = 0x70 | (bytes[6] & 0x0f)
  bytes[8] = 0x80 | (bytes[8] & 0x3f)
  const h = hexOf(bytes)
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`
}

function ulid(now) {
  let time = ''
  let ms = now
  for (let i = 0; i < 10; i++) {
    time = CROCKFORD[ms % 32] + time
    ms = Math.floor(ms / 32)
  }
  return time + [...crypto.getRandomValues(new Uint8Array(16))].map((b) => CROCKFORD[b % 32]).join('')
}

/** Unbiased: bytes that would favour the first letters of the alphabet are thrown away. */
function randomString(length, alphabet) {
  const limit = 256 - (256 % alphabet.length)
  let out = ''
  while (out.length < length) {
    for (const b of crypto.getRandomValues(new Uint8Array(length * 2))) {
      if (b < limit && out.length < length) out += alphabet[b % alphabet.length]
    }
  }
  return out
}

/** `count` values of `kind`: uuid4, uuid7, ulid or random (with `length` and an alphabet from RANDOM_ALPHABETS). */
export function generateIds(kind, count = 1, { length = 32, alphabet = 'alnum' } = {}) {
  const n = Math.min(Math.max(Math.trunc(Number(count)) || 1, 1), 1000)
  const size = Math.min(Math.max(Math.trunc(Number(length)) || 32, 1), 4096)
  const now = Date.now()
  return Array.from({ length: n }, () => {
    if (kind === 'uuid7') return uuidV7(now)
    if (kind === 'ulid') return ulid(now)
    if (kind === 'random') return randomString(size, RANDOM_ALPHABETS[alphabet] || RANDOM_ALPHABETS.alnum)
    return crypto.randomUUID()
  })
}

// ---- Cron ----

const CRON_FIELDS = [
  { name: 'minute', min: 0, max: 59 },
  { name: 'hour', min: 0, max: 23 },
  { name: 'day', min: 1, max: 31 },
  { name: 'month', min: 1, max: 12, names: ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'] },
  { name: 'weekday', min: 0, max: 7, names: ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'] },
]
const CRON_MACROS = { '@yearly': '0 0 1 1 *', '@annually': '0 0 1 1 *', '@monthly': '0 0 1 * *', '@weekly': '0 0 * * 0', '@daily': '0 0 * * *', '@midnight': '0 0 * * *', '@hourly': '0 * * * *' }

function cronNumber(token, field) {
  const index = field.names?.indexOf(token.toLowerCase()) ?? -1
  if (index >= 0) return index + (field.name === 'month' ? 1 : 0)
  if (!/^\d+$/.test(token)) throw toolError('cron_invalid', { detail: `${field.name}: ${token}` })
  const n = Number(token)
  if (n < field.min || n > field.max) throw toolError('cron_invalid', { detail: `${field.name}: ${token} (${field.min}-${field.max})` })
  return n
}

function cronField(text, field) {
  const values = new Set()
  for (const part of text.split(',')) {
    const [range, stepText] = part.split('/')
    const step = stepText === undefined ? 1 : Number(stepText)
    if (!Number.isInteger(step) || step < 1) throw toolError('cron_invalid', { detail: `${field.name}: ${part}` })
    let [from, to] = range === '*' ? [field.min, field.max] : range.split('-').map((token) => cronNumber(token, field))
    // "5/15" means from 5 to the end, like Vixie cron.
    if (to === undefined) to = stepText === undefined ? from : field.max
    if (from > to) throw toolError('cron_invalid', { detail: `${field.name}: ${part}` })
    for (let n = from; n <= to; n += step) values.add(field.name === 'weekday' && n === 7 ? 0 : n)
  }
  return { name: field.name, all: text.startsWith('*') && !text.includes('/'), values: [...values].sort((a, b) => a - b) }
}

/** One crontab line (5 fields or a macro, then an optional command) split into its fields' values. */
export function parseCron(line) {
  const trimmed = line.trim()
  const macro = /^@\w+/.exec(trimmed)?.[0]
  if (macro === '@reboot') throw toolError('cron_reboot')
  const expanded = macro ? `${CRON_MACROS[macro.toLowerCase()] ?? ''}${trimmed.slice(macro.length)}` : trimmed
  if (macro && !CRON_MACROS[macro.toLowerCase()]) throw toolError('cron_invalid', { detail: macro })
  const tokens = expanded.split(/\s+/)
  if (tokens.length < 5) throw toolError('cron_invalid', { detail: trimmed })
  return { expression: macro || tokens.slice(0, 5).join(' '), command: tokens.slice(5).join(' '), fields: CRON_FIELDS.map((field, i) => cronField(tokens[i], field)) }
}

/** The next `count` local times the cron fires after `from`; empty if it never does within 5 years (e.g. 30 Feb). */
export function nextCronRuns(cron, from = new Date(), count = 5) {
  const [minute, hour, day, month, weekday] = cron.fields.map((f) => new Set(f.values))
  const [dayAll, weekdayAll] = [cron.fields[2].all, cron.fields[4].all]
  // Vixie cron: when both day fields are restricted, either one matching is enough.
  const dayMatches = (d) => (dayAll || weekdayAll ? day.has(d.getDate()) && weekday.has(d.getDay()) : day.has(d.getDate()) || weekday.has(d.getDay()))
  const d = new Date(from)
  d.setSeconds(0, 0)
  d.setMinutes(d.getMinutes() + 1)
  const stop = from.getTime() + 5 * 366 * 86400000
  const out = []
  while (out.length < count && d.getTime() < stop) {
    if (!month.has(d.getMonth() + 1)) {
      d.setMonth(d.getMonth() + 1, 1)
      d.setHours(0, 0, 0, 0)
    } else if (!dayMatches(d)) {
      d.setDate(d.getDate() + 1)
      d.setHours(0, 0, 0, 0)
    } else if (!hour.has(d.getHours())) {
      d.setHours(d.getHours() + 1, 0, 0, 0)
    } else if (!minute.has(d.getMinutes())) {
      d.setMinutes(d.getMinutes() + 1, 0, 0)
    } else {
      out.push(new Date(d))
      d.setMinutes(d.getMinutes() + 1)
    }
  }
  return out
}

// ---- URL parts ----

const safeDecode = (s) => {
  try {
    return decodeURIComponent(s)
  } catch {
    return s
  }
}

/** One URL per line split into scheme, host, port, path, query (PHP style) and fragment. */
export function parseUrls(text) {
  const parse = (raw) => {
    let u
    try {
      u = new URL(raw)
    } catch {
      throw toolError('bad_url', { url: raw.slice(0, 80) })
    }
    return {
      scheme: u.protocol.replace(/:$/, ''),
      ...(u.username ? { user: safeDecode(u.username) } : {}),
      ...(u.password ? { password: safeDecode(u.password) } : {}),
      host: u.hostname,
      port: u.port ? Number(u.port) : null,
      path: safeDecode(u.pathname),
      query: u.search ? queryToJson(u.search) : {},
      fragment: u.hash ? safeDecode(u.hash.slice(1)) : null,
    }
  }
  const lines = text.split('\n').map((s) => s.trim()).filter(Boolean)
  return lines.length === 1 ? parse(lines[0]) : lines.map(parse)
}

// ---- SQL result table -> JSON ----

// NULL stays null, safe integers become numbers, decimals and huge ids keep every digit; "0901…" stays text.
function sqlCell(cell) {
  if (cell === undefined || cell === 'NULL') return null
  if (!/^-?(0|[1-9]\d*)(\.\d+)?$/.test(cell)) return cell
  return Number.isSafeInteger(Number(cell)) && !cell.includes('.') ? Number(cell) : new JsonNum(cell)
}

/** A MySQL CLI table (+----+ / | a | b |) or tab-separated rows (mysql -B, copied from a GUI grid), header first. */
export function sqlTableToJson(text) {
  const lines = text.split(/\r?\n/).filter((l) => l.trim())
  let rows
  // ponytail: a cell that itself contains " | " splits wrongly; use tab-separated output for such data.
  if (lines.some((l) => /^\s*\|/.test(l))) rows = lines.filter((l) => /^\s*\|/.test(l)).map((l) => l.trim().replace(/^\||\|$/g, '').split('|').map((c) => c.trim()))
  else if (lines[0]?.includes('\t')) rows = lines.map((l) => l.split('\t'))
  else throw toolError('need_sql_table')
  const [head, ...body] = rows
  return body.map((cells) => Object.fromEntries(head.map((name, i) => [name, sqlCell(cells[i])])))
}
