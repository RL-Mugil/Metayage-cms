import { getCsrfToken } from './api-client'

export type ClientErrorKind = 'error' | 'rejection' | 'render'

const MAX_REPORTS_PER_PAGE_LOAD = 20
const DEDUPE_WINDOW_MS = 60_000

let sent = 0
const recent = new Map<string, number>()

/** Files a browser error with the backend (ops_incidents). Never throws and never reports its own failures. */
export function reportClientError(kind: ClientErrorKind, error: unknown, componentStack?: string): void {
  try {
    const err = error instanceof Error ? error : new Error(typeof error === 'string' ? error : 'Non-error value thrown')
    const message = (err.message || err.name || 'Unknown error').slice(0, 500)
    const key = `${kind}|${message}`
    const now = Date.now()
    if (sent >= MAX_REPORTS_PER_PAGE_LOAD || now - (recent.get(key) ?? 0) < DEDUPE_WINDOW_MS) return
    recent.set(key, now)
    sent += 1

    const payload = {
      kind,
      message,
      stack: err.stack?.slice(0, 4000),
      component_stack: componentStack?.slice(0, 2000),
      url: window.location.pathname,
    }
    const post = (endpoint: string, body: unknown) => fetch(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': getCsrfToken() },
      credentials: 'same-origin',
      keepalive: true,
      body: JSON.stringify(body),
    })
    // Logged-in staff use the authenticated route; anyone else (e.g. the login page) gets the strict public one.
    void post('/api/client-errors', payload).then((res) => {
      if (res.status !== 401 && res.status !== 419) return undefined
      const { component_stack: _omit, ...anon } = payload
      return post('/api/client-errors/public', { ...anon, kind: kind === 'render' ? 'error' : kind, message: message.slice(0, 300), stack: anon.stack?.slice(0, 1500), url: anon.url.slice(0, 300) })
    }).catch(() => undefined)
  } catch {
    // reporting must never cause another error
  }
}

/** Installs window-level handlers for uncaught errors and unhandled promise rejections. Call once at startup. */
export function installGlobalErrorHandlers(): void {
  window.addEventListener('error', (event) => {
    // Resource load failures (images, scripts) bubble here as plain Events with no error object: ignore them.
    if (!event.error && !event.message) return
    reportClientError('error', event.error ?? event.message)
  })
  window.addEventListener('unhandledrejection', (event) => {
    reportClientError('rejection', event.reason)
  })
}
