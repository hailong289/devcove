import assert from 'node:assert/strict'
import { appendLog } from './logHighlight.js'

assert.equal(appendLog('a\n', 'b\n'), 'a\nb\n')
assert.equal(appendLog(null, 'x'), 'x')
assert.equal(appendLog('line1\nline2\n', 'line3\n', 12), 'line3\n')
assert.equal(appendLog('', 'abcdefghij', 4), 'ghij')
