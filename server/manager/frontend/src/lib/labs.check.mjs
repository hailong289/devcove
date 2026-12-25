import assert from 'node:assert/strict'
import { appConnection, cardState, labFamily, nodeActionEnabled, nodeLabel, parseStepAction, replicaKeys, resultMessage } from './labs.js'

assert.deepEqual(parseStepAction('stop_node:primary'), { action: 'stop_node', params: { node: 'primary' } })
assert.deepEqual(parseStepAction('write_row'), { action: 'write_row', params: {} })

assert.equal(labFamily('mysql-replication'), 'mysql')
assert.equal(labFamily('postgres-replication'), 'postgres')
assert.equal(labFamily('mongo-sharding'), 'mongo')

assert.deepEqual(
  resultMessage({ ok: true, key: 'labs.mysql.result.replicated', params: { id: 42, lag_ms: { replica1: 210, replica2: null, replica3: 80 } } }),
  { key: 'labs.mysql.result.replicated', params: { id: 42, lags: 'Replica 1: 210 ms, Replica 2: > 5 s, Replica 3: 80 ms' } },
)
assert.deepEqual(replicaKeys(3), ['replica1', 'replica2', 'replica3'])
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

const pgDef = {
  nodes: [
    { key: 'primary', role: 'primary', container: 'lab-postgres-replication-primary', host_port: 33301, internal_port: 5432 },
    { key: 'replica1', role: 'replica', container: 'lab-postgres-replication-replica1', host_port: 33302, internal_port: 5432 },
  ],
  connections: [
    { node: 'primary', uri: 'postgresql://postgres:root@127.0.0.1:33301/postgres' },
    { node: 'replica1', uri: 'postgresql://postgres:root@127.0.0.1:33302/postgres' },
  ],
}
const inside = appConnection(pgDef, 'postgres', 'devcove')
assert.deepEqual(inside.rows.map((r) => [r.node, r.role, r.address]), [
  ['primary', 'primary', 'lab-postgres-replication-primary:5432'],
  ['replica1', 'replica', 'lab-postgres-replication-replica1:5432'],
])
assert.equal(inside.rows[1].uri, 'postgresql://postgres:root@lab-postgres-replication-replica1:5432/postgres')
assert.deepEqual([inside.user, inside.password, inside.database], ['postgres', 'root', 'postgres'])
assert.match(inside.laravel, /'driver' => 'pgsql'/)
assert.match(inside.laravel, /'write' => \['host' => 'lab-postgres-replication-primary', 'port' => 5432\]/)
assert.match(inside.laravel, /\['host' => 'lab-postgres-replication-replica1', 'port' => 5432\],/)
const outside = appConnection(pgDef, 'postgres', 'host')
assert.equal(outside.rows[0].address, '127.0.0.1:33301')
assert.match(outside.laravel, /'write' => \['host' => '127.0.0.1', 'port' => 33301\]/)
const mongo = appConnection(
  { nodes: [{ key: 'router', role: 'router', container: 'lab-mongo-sharding-router', host_port: 33201, internal_port: 27017 }], connections: [{ node: 'router', uri: 'mongodb://127.0.0.1:33201/lab' }] },
  'mongo',
  'devcove',
)
assert.equal(mongo.rows[0].uri, 'mongodb://lab-mongo-sharding-router:27017/lab')
assert.deepEqual([mongo.user, mongo.laravel], ['', ''])

console.log('labs checks passed')
