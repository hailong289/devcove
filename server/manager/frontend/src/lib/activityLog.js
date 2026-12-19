export const ACTIVITY_CATEGORIES = ['all', 'config', 'container', 'extension', 'background']

export const ACTIVITY_STATUSES = ['all', 'running', 'success', 'failed']

export function statusSeverity(status) {
  if (status === 'success') return 'success'
  if (status === 'failed') return 'danger'
  if (status === 'running') return 'warn'
  return 'secondary'
}

export function categorySeverity(category) {
  if (category === 'container') return 'info'
  if (category === 'extension') return 'warn'
  if (category === 'background') return 'contrast'
  return 'secondary'
}

export function categoryIcon(category) {
  if (category === 'container') return 'pi-box'
  if (category === 'extension') return 'pi-wrench'
  if (category === 'background') return 'pi-sync'
  return 'pi-sliders-h'
}

export function shortRequestId(id) {
  if (typeof id !== 'string') return ''
  const trimmed = id.trim()
  return trimmed.length > 10 ? trimmed.slice(0, 10) : trimmed
}

export function activityActionLabel(t, te, action) {
  if (!action || typeof action !== 'string') return ''
  const key = `activity.action.${action}`
  if (te(key)) return t(key)
  return action.replace(/[._]+/g, ' ')
}

export function formatActivityMessage(t, te, entry) {
  const key = typeof entry?.message_key === 'string' ? entry.message_key : ''
  if (!key) return ''
  if (!te(key)) return key
  const rawParams = entry?.message_parameters && typeof entry.message_parameters === 'object'
    ? entry.message_parameters
    : {}
  const params = {}
  for (const [paramKey, value] of Object.entries(rawParams)) {
    params[paramKey] = typeof value === 'string' && te(value) ? t(value) : value
  }
  return t(key, params)
}
