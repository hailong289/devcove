const RECORD_RE = /^\[?\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/
const LEVEL_RE =
  /\.(EMERGENCY|ALERT|CRITICAL|ERROR|WARNING|NOTICE|INFO|DEBUG)\b|\[(EMERGENCY|ALERT|CRITICAL|ERROR|WARN|WARNING|NOTICE|INFO|DEBUG)\]|^(?:\[.*?\]\s*)?(EMERGENCY|ALERT|CRITICAL|ERROR|WARN|WARNING|NOTICE|INFO|DEBUG)\b/i

function escapeHtml(value) {
  return String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
}

function normalizeLevel(word) {
  const level = String(word || '').toLowerCase()
  if (level === 'emergency' || level === 'alert' || level === 'critical' || level === 'error') {
    return 'error'
  }
  if (level === 'warning' || level === 'warn') return 'warning'
  if (level === 'notice' || level === 'info') return 'info'
  if (level === 'debug') return 'debug'
  return ''
}

function levelOf(line) {
  const match = line.slice(0, 160).match(LEVEL_RE)
  if (!match) return ''
  return normalizeLevel(match[1] || match[2] || match[3])
}

/**
 * Escape log text and wrap each line. Stack lines keep the level of the
 * record they belong to until the next timestamped line.
 * @param {string} content
 */
export function highlightLog(content) {
  const lines = String(content || '').split(/\r\n|\n|\r/)
  let current = ''
  return lines
    .map((line) => {
      if (RECORD_RE.test(line) || levelOf(line)) {
        current = levelOf(line)
      }
      const kind = current ? ` log-line-${current}` : ''
      return `<span class="log-line${kind}">${escapeHtml(line) || ' '}</span>`
    })
    .join('')
}

const LEVEL_RANK = { debug: 0, info: 1, warning: 2, error: 3 }

/**
 * Keeps whole records (a timestamped line plus its stack lines) at or above `level`
 * ('all' | 'warning' | 'error') that contain `query` (case-insensitive).
 * @returns {{ text: string, shown: number, total: number }}
 */
export function filterLog(content, { level = 'all', query = '' } = {}) {
  const records = []
  for (const line of String(content || '').split(/\r\n|\n|\r/)) {
    if (!records.length || RECORD_RE.test(line) || levelOf(line)) {
      records.push({ level: levelOf(line), lines: [line] })
    } else {
      records[records.length - 1].lines.push(line)
    }
  }
  const min = level === 'error' ? 3 : level === 'warning' ? 2 : -1
  const needle = query.trim().toLowerCase()
  const kept = records.filter(
    (record) =>
      (LEVEL_RANK[record.level] ?? -1) >= min && (!needle || record.lines.join('\n').toLowerCase().includes(needle)),
  )
  return { text: kept.map((record) => record.lines.join('\n')).join('\n'), shown: kept.length, total: records.length }
}

// A followed log stays open for hours; keep only the tail so the page doesn't grow without bound.
const FOLLOW_MAX_CHARS = 500_000

/** Append streamed text, dropping whole lines from the front past FOLLOW_MAX_CHARS. */
export function appendLog(previous, chunk, max = FOLLOW_MAX_CHARS) {
  const content = `${previous || ''}${chunk || ''}`
  if (content.length <= max) return content
  const cut = content.indexOf('\n', content.length - max)
  return cut === -1 ? content.slice(-max) : content.slice(cut + 1)
}
