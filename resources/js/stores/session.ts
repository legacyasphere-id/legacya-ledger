import { reactive } from 'vue'
import type { TenantSummary } from '@/types/ledger'

const TOKEN_KEY = 'legacya_ledger_token'
const TENANT_KEY = 'legacya_ledger_tenant_id'

export const sessionState = reactive({
  token: typeof window !== 'undefined' ? localStorage.getItem(TOKEN_KEY) || '' : '',
  activeTenantId: typeof window !== 'undefined' ? localStorage.getItem(TENANT_KEY) || '' : '',
  user: null as { id: number; name: string; email: string } | null,
  tenants: [] as TenantSummary[],
  ready: false,
  error: '' as string,
  versionCounter: 0,
})

export function setAuthSession(payload: {
  token: string
  user: { id: number; name: string; email: string }
  tenants: TenantSummary[]
  active_tenant_id?: string | null
}): void {
  sessionState.token = payload.token
  sessionState.user = payload.user
  sessionState.tenants = payload.tenants
  const chosen =
    payload.active_tenant_id ||
    (payload.tenants.some((t) => t.id === sessionState.activeTenantId)
      ? sessionState.activeTenantId
      : payload.tenants[0]?.id || '')
  sessionState.activeTenantId = chosen

  if (typeof window !== 'undefined') {
    localStorage.setItem(TOKEN_KEY, sessionState.token)
    localStorage.setItem(TENANT_KEY, sessionState.activeTenantId)
  }
}

export function switchActiveTenant(tenantId: string): void {
  sessionState.activeTenantId = tenantId
  sessionState.versionCounter += 1
  if (typeof window !== 'undefined') {
    localStorage.setItem(TENANT_KEY, tenantId)
  }
}
