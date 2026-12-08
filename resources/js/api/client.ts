import { sessionState, setAuthSession } from '@/stores/session'

export class ApiError extends Error {
  status: number

  constructor(message: string, status: number) {
    super(message)
    this.status = status
  }
}

export async function apiRequest<T = any>(
  path: string,
  options: RequestInit = {},
): Promise<T> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    ...(options.body ? { 'Content-Type': 'application/json' } : {}),
    ...((options.headers as Record<string, string>) || {}),
  }

  if (sessionState.token) {
    headers.Authorization = `Bearer ${sessionState.token}`
  }
  if (sessionState.activeTenantId) {
    headers['X-Tenant-Id'] = sessionState.activeTenantId
  }

  const resp = await fetch(path, {
    ...options,
    headers,
  })

  const json = await resp.json().catch(() => ({}))
  if (!resp.ok) {
    const msg = json?.message || `Permintaan gagal (HTTP ${resp.status})`
    throw new ApiError(msg, resp.status)
  }

  return json as T
}

export async function bootstrapWorkspaceSession(): Promise<void> {
  sessionState.error = ''
  try {
    if (sessionState.token) {
      const me = await apiRequest<{ data: { user: any; tenants: any[] } }>('/api/v1/auth/me')
      if (me.data.tenants.length > 0) {
        setAuthSession({
          token: sessionState.token,
          user: me.data.user,
          tenants: me.data.tenants,
          active_tenant_id: me.data.tenants.some((t) => t.id === sessionState.activeTenantId)
            ? sessionState.activeTenantId
            : me.data.tenants[0].id,
        })
        sessionState.ready = true
        return
      }
    }

    const demo = await apiRequest<{ data: any }>('/api/v1/auth/demo-session', {
      method: 'POST',
    })
    setAuthSession(demo.data)
    sessionState.ready = true
  } catch (e: any) {
    sessionState.error = e?.message || 'Gagal memuat sesi workspace.'
    sessionState.ready = true
  }
}
