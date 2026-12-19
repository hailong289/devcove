import assert from 'node:assert/strict'
import { DATA_TOOL_SAMPLES, sampleFor } from './dataToolSamples.js'
import { DATA_TOOLS } from './dataTools.js'

// Every sample belongs to a real tool.
const ids = new Set(DATA_TOOLS.map((tool) => tool.id))
for (const id of Object.keys(DATA_TOOL_SAMPLES)) assert.ok(ids.has(id), id)

assert.equal(typeof sampleFor('json-tree'), 'string')
assert.equal(sampleFor('json-diff').length, 2)
assert.match(sampleFor('json-php', { direction: 'php-json' }), /=>/)
assert.match(sampleFor('json-base64', { codec: 'url', direction: 'decode' }), /%3A/)
assert.equal(sampleFor('json-base64', { codec: 'url', direction: 'encode' }), DATA_TOOL_SAMPLES['json-base64'].encode)
assert.equal(sampleFor('text-id'), null)

console.log('dataToolSamples checks passed')
