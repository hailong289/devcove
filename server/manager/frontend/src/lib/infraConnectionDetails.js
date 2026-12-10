/** Connection presets for managed infra services (matches README defaults). */
import { reactive } from 'vue'

const HTTP_URL = /^https?:\/\//i

/**
 * @typedef {{ labelKey: string, value: string, web?: boolean }} ConnectionField
 * @typedef {{ fields: ConnectionField[], env: string, notes?: string[], webUrl?: string }} ConnectionDetails
 */

/** @param {ConnectionField[] | undefined} fields */
function webUrlFromFields(fields) {
  if (!fields?.length) return null
  const marked = fields.find((entry) => entry.web && HTTP_URL.test(entry.value || ''))
  if (marked?.value) return marked.value
  const withUrl = fields.find((entry) => HTTP_URL.test(entry.value || ''))
  return withUrl?.value || null
}

/** service => { key: host port }, fed from infra targets.host_ports */
const hostPorts = reactive({})

export function setInfraHostPorts(targets) {
  for (const [service, target] of Object.entries(targets || {})) {
    if (target?.host_ports) hostPorts[service] = { ...target.host_ports }
  }
}

function port(service, key, fallback) {
  return String(hostPorts[service]?.[key] ?? fallback)
}

/** @returns {Record<string, ConnectionDetails>} */
const buildDetails = () => ({
  mysql: {
    fields: [
      { labelKey: 'services.conn.host_docker', value: 'mysql_container' },
      { labelKey: 'services.conn.host_local', value: '127.0.0.1' },
      { labelKey: 'services.conn.port', value: port('mysql', 'main', 3306) },
      { labelKey: 'services.conn.user', value: 'root' },
      { labelKey: 'services.conn.password', value: '1' },
    ],
    env: [
      'DB_HOST=mysql_container',
      'DB_PORT=3306',
      'DB_USERNAME=root',
      'DB_PASSWORD=1',
    ].join('\n'),
  },
  postgres: {
    fields: [
      { labelKey: 'services.conn.host_docker', value: 'postgres_container' },
      { labelKey: 'services.conn.host_local', value: '127.0.0.1' },
      { labelKey: 'services.conn.port', value: port('postgres', 'main', 5432) },
      { labelKey: 'services.conn.database', value: 'postgres' },
      { labelKey: 'services.conn.user', value: 'postgres' },
      { labelKey: 'services.conn.password', value: '1' },
    ],
    env: [
      'DB_CONNECTION=pgsql',
      'DB_HOST=postgres_container',
      'DB_PORT=5432',
      'DB_DATABASE=postgres',
      'DB_USERNAME=postgres',
      'DB_PASSWORD=1',
    ].join('\n'),
  },
  redis: {
    fields: [
      { labelKey: 'services.conn.host_docker', value: 'redis_container' },
      { labelKey: 'services.conn.host_local', value: '127.0.0.1' },
      { labelKey: 'services.conn.port', value: port('redis', 'main', 6379) },
      { labelKey: 'services.conn.password', value: '(none)' },
    ],
    env: ['REDIS_HOST=redis_container', 'REDIS_PORT=6379'].join('\n'),
  },
  rabbitmq: {
    fields: [
      { labelKey: 'services.conn.host_docker', value: 'rabbitmq_container' },
      { labelKey: 'services.conn.host_local', value: '127.0.0.1' },
      { labelKey: 'services.conn.port_amqp', value: port('rabbitmq', 'amqp', 5672) },
      { labelKey: 'services.conn.port_mgmt', value: port('rabbitmq', 'mgmt', 15672) },
      { labelKey: 'services.conn.user', value: 'admin' },
      { labelKey: 'services.conn.password', value: 'admin' },
      {
        labelKey: 'services.conn.web_url',
        value: `http://localhost:${port('rabbitmq', 'mgmt', 15672)}`,
        web: true,
      },
    ],
    env: [
      'RABBITMQ_HOST=rabbitmq_container',
      'RABBITMQ_PORT=5672',
      'RABBITMQ_USER=admin',
      'RABBITMQ_PASSWORD=admin',
    ].join('\n'),
  },
  kafka: {
    fields: [
      { labelKey: 'services.conn.broker_docker', value: 'kafka_container:29092' },
      { labelKey: 'services.conn.broker_local', value: `localhost:${port('kafka', 'main', 9092)}` },
    ],
    env: ['KAFKA_BROKERS=kafka_container:29092'].join('\n'),
    notes: ['services.conn.kafka_note'],
  },
  mailpit: {
    fields: [
      { labelKey: 'services.conn.host_docker', value: 'mailpit_container' },
      { labelKey: 'services.conn.host_local', value: '127.0.0.1' },
      { labelKey: 'services.conn.port_smtp', value: port('mailpit', 'smtp', 1025) },
      { labelKey: 'services.conn.port_web', value: port('mailpit', 'web', 8025) },
      {
        labelKey: 'services.conn.web_url',
        value: `http://localhost:${port('mailpit', 'web', 8025)}`,
        web: true,
      },
    ],
    env: [
      'MAIL_MAILER=smtp',
      'MAIL_HOST=mailpit_container',
      'MAIL_PORT=1025',
      'MAIL_USERNAME=null',
      'MAIL_PASSWORD=null',
      'MAIL_ENCRYPTION=null',
    ].join('\n'),
    notes: ['services.conn.mailpit_note'],
  },
  minio: {
    fields: [
      { labelKey: 'services.conn.host_docker', value: 'minio_container' },
      { labelKey: 'services.conn.host_local', value: '127.0.0.1' },
      { labelKey: 'services.conn.port_api', value: port('minio', 'api', 9000) },
      { labelKey: 'services.conn.port_console', value: port('minio', 'console', 9001) },
      { labelKey: 'services.conn.user', value: 'minioadmin' },
      { labelKey: 'services.conn.password', value: 'minioadmin' },
      {
        labelKey: 'services.conn.web_url',
        value: `http://localhost:${port('minio', 'console', 9001)}`,
        web: true,
      },
    ],
    env: [
      'AWS_ACCESS_KEY_ID=minioadmin',
      'AWS_SECRET_ACCESS_KEY=minioadmin',
      'AWS_DEFAULT_REGION=us-east-1',
      'AWS_BUCKET=local',
      'AWS_ENDPOINT=http://minio_container:9000',
      'AWS_USE_PATH_STYLE_ENDPOINT=true',
    ].join('\n'),
    notes: ['services.conn.minio_note'],
  },
})

/** @returns {ConnectionDetails | null} */
export function getInfraConnectionDetails(service) {
  return buildDetails()[service] || null
}

export function hasInfraConnectionDetails(service) {
  return Boolean(buildDetails()[service])
}

/** Address PHP containers use: "host:port" from the preset's Docker field or its env (e.g. DB_PORT). */
export function getInfraDockerAddress(service) {
  const details = buildDetails()[service]
  if (!details) return ''
  const host = details.fields.find((field) => field.labelKey.endsWith('_docker'))?.value || ''
  if (!host || host.includes(':')) return host
  const port = details.env.match(new RegExp(`${host}:(\\d+)`))?.[1] || details.env.match(/_PORT=(\d+)/)?.[1]
  return port ? `${host}:${port}` : host
}

/** @returns {string | null} */
export function getInfraWebUrl(service) {
  if (!service) return null
  const details = buildDetails()[service]
  if (!details) return null
  if (typeof details.webUrl === 'string' && details.webUrl) return details.webUrl
  return webUrlFromFields(details.fields)
}

/**
 * Web UI for a Services card row (core infra or custom compose with matching service id).
 * @param {{ kind: 'infra' | 'compose', service?: string, item?: { service?: string | null } }} row
 * @returns {string | null}
 */
export function getServiceRowWebUrl(row) {
  if (row.kind === 'infra') return getInfraWebUrl(row.service)
  if (row.kind === 'compose') {
    const id = row.item?.service
    if (typeof id === 'string' && id) return getInfraWebUrl(id)
  }
  return null
}

export function hasServiceRowWebAccess(row) {
  return Boolean(getServiceRowWebUrl(row))
}

export function hasInfraWebAccess(service) {
  return Boolean(getInfraWebUrl(service))
}

export function openInfraWeb(service) {
  const url = getInfraWebUrl(service)
  if (!url) return
  window.open(url, '_blank', 'noopener,noreferrer')
}
