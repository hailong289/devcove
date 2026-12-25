import assert from 'node:assert/strict'
import { cardState, labFamily, nodeActionEnabled, nodeLabel, parseStepAction, resultMessage } from './labs.js'

assert.deepEqual(parseStepAction('stop_node:primary'), { action: 'stop_node', params: { node: 'primary' } })
assert.deepEqual(parseStepAction('write_row'), { action: 'write_row', params: {} })

assert.equal(labFamily('mysql-replication'), 'mysql')
assert.equal(labFamily('postgres-replication'), 'postgres')
assert.equal(labFamily('mongo-sharding'), 'mongo')

assert.deepEqual(
  resultMessage({ ok: true, key: 'labs.mysql.result.replicated', params: { id: 42, lag_ms: { replica1: 210, replica2: null } } }),
  { key: 'labs.mysql.result.replicated', params: { id: 42, lag1: '210 ms', lag2: '> 5 s' } },
)
assert.deepEqual(
  resultMessage({ ok: true, key: 'labs.mongo.result.inserted', params: { count: 1000, per_shard: { 'shard-a': 498, 'shard-b': 502 } } }),
  { key: 'labs.mongo.result.inserted', params: { count: 1000, a: 498, b: 502 } },
)
assert.deepEqual(
  resultMessage({ ok: true, key: 'labs.mongo.result.targeted', params: { userId: 5, found: 1, shards: ['shA'], scatter_shards: ['shA', 'shB'] } }),
  { key: 'labs.mongo.result.targeted', params: { userId: 5, found: 1, shards: 'shA', scatter_shards: 'shA, shB', shard_count: 1, scatter_count: 2 } },
)
assert.deepEqual(
  resultMessage({ ok: true, key: 'labs.mongo.result.query_both', params: { results: { all_shards: 'failed', shard_a_only: 'ok' } } }),
  { key: 'labs.mongo.result.query_both', params: { all: 'failed', a: 'ok' } },
)

assert.equal(cardState({ id: 'mysql-replication', status: 'not_built' }, null), 'build')
assert.equal(cardState({ id: 'mysql-replication', status: 'not_built' }, 'mongo-sharding'), 'blocked')
assert.equal(cardState({ id: 'mysql-replication', status: 'building' }, 'mysql-replication'), 'building')
assert.equal(cardState({ id: 'mysql-replication', status: 'error' }, 'mysql-replication'), 'error')
assert.equal(cardState({ id: 'mysql-replication', status: 'stopped' }, 'mysql-replication'), 'continue')

assert.equal(nodeActionEnabled('stop_node', 'running'), true)
assert.equal(nodeActionEnabled('stop_node', 'stopped'), false)
assert.equal(nodeActionEnabled('start_node', 'running'), false)
assert.equal(nodeActionEnabled('start_node', 'stopped'), true)
assert.equal(nodeActionEnabled('write_row', 'stopped'), true)

assert.equal(nodeLabel('replica1'), 'Replica 1')
assert.equal(nodeLabel('shard-b'), 'Shard B')
assert.equal(nodeLabel('primary'), 'Primary')

console.log('labs checks passed')
