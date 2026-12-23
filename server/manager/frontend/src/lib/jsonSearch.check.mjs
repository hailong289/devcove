import assert from 'node:assert/strict'
import { JsonNum, diffJson, parseJson } from './dataTools.js'
import { filterDiffChanges, filterJsonTree, filterTableRows, highlightSegments } from './jsonSearch.js'

// highlightSegments: empty query, case-insensitive literal matches, special regex/HTML chars.
assert.deepEqual(highlightSegments('Hello World', ''), [{ text: 'Hello World', match: false }])
assert.deepEqual(highlightSegments('Hello World', '   '), [{ text: 'Hello World', match: false }])
assert.deepEqual(highlightSegments('Order_ID and id', 'id'), [
  { text: 'Order_', match: false },
  { text: 'ID', match: true },
  { text: ' and ', match: false },
  { text: 'id', match: true },
])
assert.deepEqual(highlightSegments('<tag>[0].*(x)', '[0].*'), [
  { text: '<tag>', match: false },
  { text: '[0].*', match: true },
  { text: '(x)', match: false },
])

// filterJsonTree: empty/whitespace query returns null (no active filter).
const sample = parseJson(
  '{"order_id": 1234567890123456789012, "user": {"name": "Alice", "email": "alice@example.com"}, "address": {"city": "Hanoi", "zip": "10000"}, "tags": ["vip", "<script>alert(1)</script>"]}',
).value
assert.equal(filterJsonTree(sample, ''), null)
assert.equal(filterJsonTree(sample, '   '), null)

// Big integer JsonNum matches verbatim on raw digits.
const bigMatch = filterJsonTree(sample, '789012')
assert.equal(bigMatch.matchCount, 1)
assert.equal(bigMatch.node.hasMatchingDescendant, true)
assert.equal(bigMatch.node.children.length, 1)
assert.equal(bigMatch.node.children[0].key, 'order_id')
assert.equal(bigMatch.node.children[0].matchedValue, true)
assert.ok(bigMatch.node.children[0].value instanceof JsonNum)

// Deep scalar match prunes non-matching siblings and marks ancestors hasMatchingDescendant.
const deepMatch = filterJsonTree(sample, 'alice@example')
assert.equal(deepMatch.matchCount, 1)
assert.equal(deepMatch.node.children.length, 1)
assert.equal(deepMatch.node.children[0].key, 'user')
assert.equal(deepMatch.node.children[0].totalChildren, 2)
assert.equal(deepMatch.node.children[0].children.length, 1)
assert.equal(deepMatch.node.children[0].children[0].key, 'email')

// Branch key match with zero matching descendants keeps children: null (preserves real subtree).
const branchKeyMatch = filterJsonTree(sample, 'address')
assert.equal(branchKeyMatch.matchCount, 1)
assert.equal(branchKeyMatch.node.children.length, 1)
assert.equal(branchKeyMatch.node.children[0].key, 'address')
assert.equal(branchKeyMatch.node.children[0].matchedKey, true)
assert.equal(branchKeyMatch.node.children[0].hasMatchingDescendant, false)
assert.equal(branchKeyMatch.node.children[0].children, null)

// Path query matches nested node by formatted JSONPath.
const pathMatch = filterJsonTree(sample, '$.user.name')
assert.equal(pathMatch.matchCount, 1)
assert.equal(pathMatch.node.children[0].children[0].key, 'name')
assert.equal(pathMatch.node.children[0].children[0].matchedPath, true)

// HTML / regex metacharacters in string values match literally.
const htmlMatch = filterJsonTree(sample, '<script>')
assert.equal(htmlMatch.matchCount, 1)
assert.equal(htmlMatch.node.children[0].key, 'tags')
assert.equal(htmlMatch.node.children[0].children[0].key, 1)

// Items beyond pagination index 200 in big arrays are found.
const bigArray = Array.from({ length: 260 }, (_, i) => ({ id: i, label: i === 250 ? 'needle' : 'other' }))
const lateMatch = filterJsonTree(bigArray, 'needle')
assert.equal(lateMatch.matchCount, 1)
assert.equal(lateMatch.node.totalChildren, 260)
assert.equal(lateMatch.node.children.length, 1)
assert.equal(lateMatch.node.children[0].key, 250)

// No match returns { node: null, matchCount: 0 }.
assert.deepEqual(filterJsonTree(sample, 'does-not-exist-xyz'), { node: null, matchCount: 0 })

// Bare "$" or "$." must not falsely match root and collapse the tree; real "$" in values still matches.
assert.deepEqual(filterJsonTree(sample, '$'), { node: null, matchCount: 0 })
assert.deepEqual(filterJsonTree(sample, '$.'), { node: null, matchCount: 0 })
const dollarValue = filterJsonTree({ price: '$100', name: 'Alice' }, '$')
assert.equal(dollarValue.matchCount, 1)
assert.equal(dollarValue.node.hasMatchingDescendant, true)
assert.equal(dollarValue.node.children[0].key, 'price')

// Escaped quotes/newlines in JSON-stringified display text highlight cleanly when searching raw text.
assert.deepEqual(highlightSegments('"say \\"hi\\""', 'say "hi"'), [
  { text: '"', match: false },
  { text: 'say \\"hi\\"', match: true },
  { text: '"', match: false },
])

// Unicode case-fold length changes (e.g. Turkish İ -> i + combining dot) preserve exact UTF-16 slice boundaries.
assert.deepEqual(highlightSegments('İd', 'd'), [
  { text: 'İ', match: false },
  { text: 'd', match: true },
])
assert.deepEqual(highlightSegments('İd', 'İ'), [
  { text: 'İ', match: true },
  { text: 'd', match: false },
])
assert.deepEqual(highlightSegments('İd', 'i'), [
  { text: 'İ', match: true },
  { text: 'd', match: false },
])

// filterTableRows: matches full untruncated cell values including JsonNum & nested objects >120 chars.
const longNested = { pad: 'x'.repeat(150), secret: 'deep-value' }
const rows = [
  { id: new JsonNum('99999999999999999991'), name: 'Alpha', note: null, payload: longNested },
  { id: 2, name: 'Beta', note: 'priority', payload: { ok: true } },
]
assert.equal(filterTableRows(rows, ['id', 'name', 'note', 'payload'], '').length, 2)
assert.equal(filterTableRows(rows, ['id', 'name', 'note', 'payload'], '99991').length, 1)
assert.equal(filterTableRows(rows, ['id', 'name', 'note', 'payload'], 'PRIOR')[0].name, 'Beta')
assert.equal(filterTableRows(rows, ['id', 'name', 'note', 'payload'], 'deep-value')[0].name, 'Alpha')
assert.equal(filterTableRows(rows, ['id', 'name', 'note', 'payload'], '…').length, 0)
assert.equal(filterTableRows(rows, ['id', 'name', 'note', 'payload'], 'missing').length, 0)

// filterDiffChanges: matches path and untruncated old/new values (>160 chars, JsonNum), NOT raw English kind names.
const longText = `${'a'.repeat(180)}tail-marker`
const longObj = parseJson(`{"pad": "${'z'.repeat(170)}", "big": 9876543210987654321}`).value
const changes = diffJson(
  parseJson('{"order_id": 12345678901234567890, "status": "pending", "old_key": 1}').value,
  {
    order_id: new JsonNum('12345678901234567899'),
    status: 'paid',
    new_key: longText,
    extra: longObj,
  },
)
assert.equal(filterDiffChanges(changes, '').length, 5)
assert.equal(filterDiffChanges(changes, '$.status').length, 1)
assert.equal(filterDiffChanges(changes, '7899').length, 1)
assert.equal(filterDiffChanges(changes, 'pending').length, 1)
assert.equal(filterDiffChanges(changes, 'tail-marker').length, 1)
assert.equal(filterDiffChanges(changes, '9876543210987654321').length, 1)
assert.equal(filterDiffChanges(changes, '…').length, 0)
assert.equal(filterDiffChanges(changes, 'ed').length, 0)
assert.equal(filterDiffChanges(changes, 'removed').length, 0)
assert.equal(filterDiffChanges(changes, 'nope').length, 0)

console.log('jsonSearch checks passed')
