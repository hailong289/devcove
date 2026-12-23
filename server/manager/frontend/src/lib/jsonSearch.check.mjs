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

// filterTableRows: matches cell text including JsonNum, preserves all rows on empty query.
const rows = [
  { id: new JsonNum('99999999999999999991'), name: 'Alpha', note: null },
  { id: 2, name: 'Beta', note: 'priority' },
]
const cellText = (v) => (v === undefined ? '' : v === null ? 'null' : v instanceof JsonNum ? v.raw : String(v))
assert.equal(filterTableRows(rows, ['id', 'name', 'note'], '', cellText).length, 2)
assert.equal(filterTableRows(rows, ['id', 'name', 'note'], '99991', cellText).length, 1)
assert.equal(filterTableRows(rows, ['id', 'name', 'note'], 'PRIOR', cellText)[0].name, 'Beta')
assert.equal(filterTableRows(rows, ['id', 'name', 'note'], 'missing', cellText).length, 0)

// filterDiffChanges: matches path, kind, old value (a), or new value (b).
const changes = diffJson(
  parseJson('{"order_id": 12345678901234567890, "status": "pending", "old_key": 1}').value,
  parseJson('{"order_id": 12345678901234567899, "status": "paid", "new_key": "ok"}').value,
)
const preview = (v) => (v === undefined ? '' : v instanceof JsonNum ? v.raw : JSON.stringify(v))
assert.equal(filterDiffChanges(changes, '', preview).length, 4)
assert.equal(filterDiffChanges(changes, '$.status', preview).length, 1)
assert.equal(filterDiffChanges(changes, '7899', preview).length, 1)
assert.equal(filterDiffChanges(changes, 'pending', preview).length, 1)
assert.equal(filterDiffChanges(changes, 'new_key', preview).length, 1)
assert.equal(filterDiffChanges(changes, 'nope', preview).length, 0)

console.log('jsonSearch checks passed')
