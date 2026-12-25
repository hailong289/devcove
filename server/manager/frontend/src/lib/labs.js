/** Pure helpers for the Labs pages (no Vue/i18n imports so they run under node checks). */

/** 'stop_node:primary' → { action: 'stop_node', params: { node: 'primary' } } */
export function parseStepAction(spec) {
  const [action, node] = String(spec).split(':')
  return { action, params: node ? { node } : {} }
}

/** i18n namespace for a lab id: mysql | postgres | mongo */
export function labFamily(id) {
  return String(id).split('-')[0]
}

function lag(ms) {
  return ms === null || ms === undefined ? '> 5 s' : `${ms} ms`
}

/** Flatten an action result into an i18n key + scalar params. */
export function resultMessage(result) {
  const p = result?.params || {}
  const params = {}
  for (const [k, v] of Object.entries(p)) {
    if (k === 'lag_ms') {
      params.lags = Object.entries(v)
        .map(([node, ms]) => `${nodeLabel(node)}: ${lag(ms)}`)
        .join(', ')
    } else if (k === 'per_shard') {
      params.a = v['shard-a']
      params.b = v['shard-b']
    } else if (k === 'results') {
      params.all = v.all_shards
      params.a = v.shard_a_only
    } else if (Array.isArray(v)) {
      params[k] = v.join(', ')
      params[k === 'shards' ? 'shard_count' : 'scatter_count'] = v.length
    } else {
      params[k] = v
    }
  }
  return { key: result?.key || '', params }
}

/** What a gallery card offers: build | blocked | building | error | continue */
export function cardState(lab, activeId) {
  if (lab.status === 'not_built') return activeId && activeId !== lab.id ? 'blocked' : 'build'
  if (lab.status === 'building') return 'building'
  if (lab.status === 'error') return 'error'
  return 'continue'
}

/** Stop only a running node, start only a stopped one; other actions are always allowed. */
export function nodeActionEnabled(action, nodeState) {
  if (action === 'stop_node') return nodeState === 'running'
  if (action === 'start_node') return nodeState !== 'running'
  return true
}

/** 'replica1' → 'Replica 1', 'shard-b' → 'Shard B' */
export function nodeLabel(key) {
  return String(key)
    .replace(/(\D)(\d+)$/, '$1 $2')
    .split(/[-\s]/)
    .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
    .join(' ')
}

/** Replica node keys a replication lab will create: 3 → ['replica1', 'replica2', 'replica3'] */
export function replicaKeys(count) {
  return Array.from({ length: count }, (_, i) => `replica${i + 1}`)
}

const LARAVEL_DRIVERS = { mysql: 'mysql', postgres: 'pgsql' }

/**
 * How an app reaches the lab: from a Devcove container (container name, internal port)
 * or from the host machine (127.0.0.1, published port), plus a Laravel read/write config.
 */
export function appConnection(def, family, where) {
  const rows = def.connections.map((c) => {
    const node = def.nodes.find((n) => n.key === c.node)
    const address = where === 'devcove' ? `${node.container}:${node.internal_port}` : `127.0.0.1:${node.host_port}`
    return { node: c.node, role: node.role, address, uri: c.uri.replace(`127.0.0.1:${node.host_port}`, address) }
  })
  // Browsers do not parse user/password/path of non-special schemes (postgresql://, mysql://) with URL.
  const [, user = '', password = '', database = ''] = def.connections[0].uri.match(/^\w+:\/\/(?:([^:@/]*)(?::([^@/]*))?@)?[^/]*\/?(.*)$/) || []
  const driver = LARAVEL_DRIVERS[family]
  const hostPort = (row) => {
    const [host, port] = row.address.split(':')
    return `['host' => '${host}', 'port' => ${port}]`
  }
  // Laravel picks one entry of a list-shaped "read" at random per request.
  const laravel = driver
    ? [
        `'${driver}' => [`,
        `    'driver' => '${driver}',`,
        `    'write' => ${hostPort(rows.find((r) => r.role === 'primary'))},`,
        `    'read' => [`,
        ...rows.filter((r) => r.role === 'replica').map((r) => `        ${hostPort(r)},`),
        `    ],`,
        `    'sticky' => true,`,
        `    'database' => '${database}',`,
        `    'username' => '${user}',`,
        `    'password' => '${password}',`,
        `],`,
      ].join('\n')
    : ''
  return { rows, user, password, database, laravel }
}
