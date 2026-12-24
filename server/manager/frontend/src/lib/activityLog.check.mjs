import assert from 'node:assert/strict'
import {
  activityActionLabel,
  categoryIcon,
  categorySeverity,
  formatActivityMessage,
  shortRequestId,
  statusSeverity,
} from './activityLog.js'

assert.equal(statusSeverity('running'), 'warn')
assert.equal(statusSeverity('success'), 'success')
assert.equal(statusSeverity('failed'), 'danger')
assert.equal(statusSeverity('other'), 'secondary')

assert.equal(categorySeverity('container'), 'info')
assert.equal(categorySeverity('extension'), 'warn')
assert.equal(categorySeverity('background'), 'contrast')
assert.equal(categorySeverity('config'), 'secondary')

assert.equal(categoryIcon('container'), 'pi-box')
assert.equal(categoryIcon('extension'), 'pi-wrench')
assert.equal(categoryIcon('background'), 'pi-sync')
assert.equal(categoryIcon('config'), 'pi-sliders-h')

assert.equal(shortRequestId('abcdef1234567890'), 'abcdef1234')
assert.equal(shortRequestId('short'), 'short')
assert.equal(shortRequestId(''), '')

const dict = {
  'activity.action.site.update': 'Update site',
  'services.requested': '{action} requested for {service}',
  'services.recreate': 'Recreate',
}
const te = (key) => Object.prototype.hasOwnProperty.call(dict, key)
const t = (key, params = {}) =>
  (dict[key] || key).replace(/\{(\w+)\}/g, (_, k) => String(params[k] ?? `{${k}}`))

assert.equal(activityActionLabel(t, te, 'site.update'), 'Update site')
assert.equal(activityActionLabel(t, te, 'custom.op_run'), 'custom op run')
assert.equal(
  formatActivityMessage(t, te, {
    message_key: 'services.requested',
    message_parameters: { action: 'services.recreate', service: 'MySQL' },
  }),
  'Recreate requested for MySQL',
)
assert.equal(formatActivityMessage(t, te, { message_key: 'unknown.key' }), 'unknown.key')
assert.equal(formatActivityMessage(t, te, {}), '')

console.log('activityLog.check: ok')
