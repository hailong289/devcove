import assert from 'node:assert/strict'
import { JsonNum, batchLines, bigNumberPaths, diffJson, jsonPath, parseJson, stringifyJson, unescapeJson } from './dataTools.js'

const strict = (text) => parseJson(text).value
const code = (fn) => {
  try {
    fn()
  } catch (error) {
    return error.code
  }
  return ''
}

// Big ids survive a round trip; safe numbers stay plain numbers.
const order = strict('{"order_id": 1234567890123456789012, "total": 45000.5, "ok": true}')
assert.ok(order.order_id instanceof JsonNum)
assert.equal(order.total, 45000.5)
assert.equal(stringifyJson(order, { indent: 0 }), '{"order_id":1234567890123456789012,"total":45000.5,"ok":true}')
assert.deepEqual(bigNumberPaths(order), ['$.order_id'])

assert.equal(stringifyJson({ b: 1, a: [1, { d: 2, c: 3 }] }, { indent: 2, sortKeys: true }), '{\n  "a": [\n    1,\n    {\n      "c": 3,\n      "d": 2\n    }\n  ],\n  "b": 1\n}')
assert.equal(stringifyJson({ a: [] }, { indent: 'tab' }), '{\n\t"a": []\n}')

// Strict mode reports the first problem with its position.
assert.equal(code(() => strict('{"a": 1,}')), 'trailing_comma')
assert.equal(code(() => strict("{'a': 1}")), 'single_quote')
assert.equal(code(() => strict('{a: 1}')), 'unquoted_key')
assert.equal(code(() => strict('')), 'empty')
assert.equal(code(() => strict('{"a": 1} x')), 'unexpected_token')
try {
  strict('{\n  "a": tru\n}')
} catch (error) {
  assert.deepEqual([error.code, error.params.line, error.params.col], ['unexpected_token', 2, 8])
}

// Lenient mode repairs what people paste from code, logs and Python.
const loose = parseJson("{\n  // note\n  name: 'An', 'tags': ['x', 'y',],\n  active: True, extra: None, n: +.5\n  \"next\": 1\n}", { lenient: true })
assert.equal(loose.repaired, true)
assert.deepEqual(loose.value, { name: 'An', tags: ['x', 'y'], active: true, extra: null, n: 0.5, next: 1 })
assert.equal(parseJson('{"a":1}', { lenient: true }).repaired, false)
assert.equal(Object.getPrototypeOf(strict('{"__proto__": {"x": 1}}')), Object.prototype)

// Escaped JSON, including double escaping from logs.
assert.equal(unescapeJson('"{\\"a\\":1}"').text, '{"a":1}')
assert.equal(unescapeJson('{\\"a\\":\\"x\\"}').text, '{"a":"x"}')
assert.deepEqual(unescapeJson(JSON.stringify(JSON.stringify('{"a":1}'))), { text: '{"a":1}', levels: 2 })
assert.equal(code(() => unescapeJson('"abc')), 'bad_escaped_string')

// JSONPath subset.
const data = strict('{"items":[{"id":1,"price":10,"tag":"a"},{"id":2,"price":30,"tag":"b"},{"id":3,"price":20}],"meta":{"id":9}}')
const values = (expr) => jsonPath(data, expr).map((m) => m.value)
assert.deepEqual(values('$.items[*].id'), [1, 2, 3])
assert.deepEqual(values('items[-1].price'), [20])
assert.deepEqual(values('$.items[0:2].tag'), ['a', 'b'])
assert.deepEqual(values('$..id'), [1, 2, 3, 9])
assert.deepEqual(values("$.items[?(@.price > 15)].id"), [2, 3])
assert.deepEqual(values("$.items[?(@.tag == 'b')].id"), [2])
assert.deepEqual(values('$.items[?(@.tag)].id'), [1, 2])
assert.deepEqual(jsonPath(data, "$['meta']").map((m) => m.path), ['$.meta'])
assert.equal(code(() => jsonPath(data, '$.items[?(@.x ~ 1)]')), 'path_syntax')
const big = strict('[{"id": 99999999999999999999}]')
assert.equal(jsonPath(big, '$[?(@.id == 99999999999999999999)]').length, 1)

// Diff ignores key order and reports paths.
assert.deepEqual(diffJson(strict('{"a":1,"b":[1,2],"c":{"x":1}}'), strict('{"c":{"x":2},"b":[1],"a":1,"d":null}')), [
  { kind: 'removed', path: '$.b[1]', a: 2 },
  { kind: 'changed', path: '$.c.x', a: 1, b: 2 },
  { kind: 'added', path: '$.d', b: null },
])
assert.deepEqual(diffJson(strict('{"id": 12345678901234567890}'), strict('{"id": 12345678901234567890}')), [])

// Batch mode: blank lines skipped, CRLF stripped, original line numbers kept, overflow counted.
assert.deepEqual(batchLines('a\r\n\n  \nb\nc', 2), { lines: [{ n: 1, text: 'a' }, { n: 4, text: 'b' }], more: 1 })

console.log('dataTools checks passed')
