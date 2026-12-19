import assert from 'node:assert/strict'
import { filterPalette } from './paletteSearch.js'

const items = [
  { id: 'services', label: 'Dịch vụ', hint: 'Trang' },
  { id: 'spa-log', label: 'spa-fnb-retail.test', hint: 'Log' },
  { id: 'spa-term', label: 'spa-fnb-retail.test', hint: 'Terminal' },
  { id: 'api', label: 'manage-api.test', hint: 'Log · spa' },
  { id: 'php', label: 'PHP 8.2', hint: 'Phiên bản PHP' },
]
const ids = (list) => list.map((item) => item.id)

assert.deepEqual(ids(filterPalette(items, '')), ['services', 'spa-log', 'spa-term', 'api', 'php'])
assert.deepEqual(ids(filterPalette(items, '', 2)), ['services', 'spa-log'])
// Label prefix first, hint-only match last.
assert.deepEqual(ids(filterPalette(items, 'spa')), ['spa-log', 'spa-term', 'api'])
// All words must match, across label and hint.
assert.deepEqual(ids(filterPalette(items, 'spa term')), ['spa-term'])
// Accents and case do not matter.
assert.deepEqual(ids(filterPalette(items, 'dich VU')), ['services'])
assert.deepEqual(ids(filterPalette(items, 'phien ban')), ['php'])
assert.deepEqual(ids(filterPalette(items, 'nothing-here')), [])

console.log('paletteSearch checks passed')
