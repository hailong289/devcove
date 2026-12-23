// Pure search, filter, and safe highlight helpers for JSON results in Data Tools.

import { JsonNum, formatPath } from './dataTools.js'

function isBranchValue(value) {
  return value !== null && typeof value === 'object' && !(value instanceof JsonNum)
}

function scalarDisplayText(value) {
  if (value instanceof JsonNum) return value.raw
  if (value === null) return 'null'
  if (typeof value === 'string') return JSON.stringify(value)
  return String(value)
}

function keyMatches(key, query) {
  if (key === null || key === undefined) return false
  const raw = String(key).toLowerCase()
  if (raw.includes(query)) return true
  return typeof key === 'string' && JSON.stringify(key).toLowerCase().includes(query)
}

function scalarMatches(value, query) {
  if (scalarDisplayText(value).toLowerCase().includes(query)) return true
  return typeof value === 'string' && value.toLowerCase().includes(query)
}

/**
 * Splits `text` into literal case-insensitive match segments for safe `<mark>` rendering (no `v-html`).
 * @param {string} text
 * @param {string} rawQuery
 * @returns {Array<{ text: string, match: boolean }>}
 */
export function highlightSegments(text, rawQuery) {
  const source = String(text ?? '')
  const query = String(rawQuery ?? '').trim()
  if (!query || !source) return [{ text: source, match: false }]

  const lowerSource = source.toLowerCase()
  const lowerQuery = query.toLowerCase()
  const segments = []
  let cursor = 0

  while (cursor < source.length) {
    const idx = lowerSource.indexOf(lowerQuery, cursor)
    if (idx === -1) {
      segments.push({ text: source.slice(cursor), match: false })
      break
    }
    if (idx > cursor) segments.push({ text: source.slice(cursor, idx), match: false })
    segments.push({ text: source.slice(idx, idx + query.length), match: true })
    cursor = idx + query.length
  }

  return segments
}

/**
 * Filters a parsed JSON value for tree display without mutating it.
 * Returns `null` when `rawQuery` is empty/whitespace (meaning: render unfiltered).
 * Otherwise returns `{ node, matchCount }`, where `node` is `null` if nothing matched.
 *
 * When a branch itself matches (by key or path) with zero matching descendants, `node.children` is `null`
 * so the tree view keeps the branch's real subtree expandable instead of showing an empty `{0}`.
 */
export function filterJsonTree(value, rawQuery) {
  const query = String(rawQuery ?? '').trim().toLowerCase()
  if (!query) return null

  const pathLike = query.startsWith('$') || query.includes('.') || query.includes('[')
  let matchCount = 0

  function walk(nodeValue, key, parts, parentPathMatched) {
    const branch = isBranchValue(nodeValue)
    const isArray = Array.isArray(nodeValue)
    const matchedKey = keyMatches(key, query)
    const matchedValue = !branch && scalarMatches(nodeValue, query)

    let pathMatchedNow = false
    if (pathLike) {
      const path = formatPath(parts).toLowerCase()
      pathMatchedNow = path.includes(query)
    }
    const matchedPath = pathMatchedNow && !parentPathMatched && !matchedKey && !matchedValue
    const selfMatched = matchedKey || matchedValue || matchedPath

    if (!branch) {
      if (!selfMatched) return null
      matchCount++
      return {
        key,
        parts,
        value: nodeValue,
        isBranch: false,
        isArray: false,
        totalChildren: 0,
        matchedKey,
        matchedValue,
        matchedPath,
        hasMatchingDescendant: false,
        children: null,
      }
    }

    const keys = isArray ? nodeValue.map((_, i) => i) : Object.keys(nodeValue)
    const matchedChildren = []
    for (const childKey of keys) {
      const child = walk(nodeValue[childKey], childKey, [...parts, childKey], pathMatchedNow)
      if (child) matchedChildren.push(child)
    }

    if (selfMatched) matchCount++
    if (!selfMatched && !matchedChildren.length) return null

    const hasMatchingDescendant = matchedChildren.length > 0
    return {
      key,
      parts,
      value: nodeValue,
      isBranch: true,
      isArray,
      totalChildren: keys.length,
      matchedKey,
      matchedValue: false,
      matchedPath,
      hasMatchingDescendant,
      children: hasMatchingDescendant ? matchedChildren : null,
    }
  }

  const node = walk(value, null, [], false)
  return { node, matchCount }
}

/**
 * Filters an array of table row objects by case-insensitive substring match across `columns`.
 */
export function filterTableRows(rows, columns, rawQuery, cellTextFn) {
  const query = String(rawQuery ?? '').trim().toLowerCase()
  if (!query) return rows
  return rows.filter((row) =>
    columns.some((col) => {
      const val = row[col]
      if (typeof val === 'string' && val.toLowerCase().includes(query)) return true
      return String(cellTextFn(val) ?? '').toLowerCase().includes(query)
    }),
  )
}

/**
 * Filters `diffJson` change entries by path, kind, or previewed old/new value.
 */
export function filterDiffChanges(changes, rawQuery, previewFn) {
  const query = String(rawQuery ?? '').trim().toLowerCase()
  if (!query) return changes
  return changes.filter((change) => {
    if (String(change.path ?? '').toLowerCase().includes(query)) return true
    if (String(change.kind ?? '').toLowerCase().includes(query)) return true
    if (change.kind !== 'added' && String(previewFn(change.a) ?? '').toLowerCase().includes(query)) return true
    if (change.kind !== 'removed' && String(previewFn(change.b) ?? '').toLowerCase().includes(query)) return true
    return false
  })
}
