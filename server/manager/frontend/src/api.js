import axios from 'axios'

let csrfToken = ''

const API_PREFIX = '/server-manage'
const API_TIMEOUT_MS = 30000

export function getCsrfToken() {
  return csrfToken
}

export function setCsrfToken(token) {
  csrfToken = token || ''
}

function withApiPrefix(path) {
  const p = path.startsWith('/') ? path : `/${path}`
  if (p.startsWith('/server-manage/') || p === '/server-manage') return p
  return `${API_PREFIX}${p}`
}

/** Relative URL for EventSource / fetch streaming (same origin + session cookie). */
export function apiRelativeUrl(path) {
  return withApiPrefix(path)
}

const http = axios.create({
  timeout: API_TIMEOUT_MS,
  withCredentials: true,
  headers: {
    Accept: 'application/json',
  },
})

function unwrapPayload(data) {
  return data && typeof data === 'object' ? data : {}
}

function normalizeError(error) {
  if (error.response) {
    const data = unwrapPayload(error.response.data)
    const err = new Error(data?.error?.key || `HTTP ${error.response.status}`)
    err.status = error.response.status
    err.payload = data
    throw err
  }
  throw error
}

export async function apiGet(path, options = {}) {
  try {
    const response = await http.get(withApiPrefix(path), {
      signal: options.signal,
    })
    return response.data
  } catch (error) {
    normalizeError(error)
  }
}

let csrfRefreshPromise = null

async function refreshCsrfToken() {
  if (!csrfRefreshPromise) {
    csrfRefreshPromise = http
      .get(withApiPrefix('/api/session'))
      .then((response) => {
        const token = response?.data?.csrf_token || ''
        if (token) setCsrfToken(token)
        return token
      })
      .finally(() => {
        csrfRefreshPromise = null
      })
  }
  return csrfRefreshPromise
}

export async function apiSend(method, path, body, options = {}) {
  try {
    const response = await http.request({
      method,
      url: withApiPrefix(path),
      data: body,
      timeout: options.timeout ?? API_TIMEOUT_MS,
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrfToken,
      },
    })
    return response.data
  } catch (error) {
    // When manager_container restarts/rebuilds, PHP's /tmp session resets and the open tab holds a stale CSRF token.
    // Refresh once from same-origin /api/session and replay the request transparently.
    if (
      !options._csrfRetried &&
      error?.response?.status === 403 &&
      error?.response?.data?.error?.key === 'error.invalid_csrf'
    ) {
      const fresh = await refreshCsrfToken().catch(() => '')
      if (fresh) {
        return apiSend(method, path, body, { ...options, _csrfRetried: true })
      }
    }
    normalizeError(error)
  }
}
