import { reactive } from 'vue'
import type { TenantSummary } from '@/types/ledger'

const TOKEN_KEY = 'legacya_ledger_token'
const TENANT_KEY = 'legacya_ledger_tenant_id'
const LOCALE_KEY = 'legacya_ledger_locale'

function readInitialLocale(): 'id' | 'en' {
  if (typeof window === 'undefined') return 'id'
  const saved = localStorage.getItem(LOCALE_KEY)
  return saved === 'en' ? 'en' : 'id'
}

export const sessionState = reactive({
  token: typeof window !== 'undefined' ? localStorage.getItem(TOKEN_KEY) || '' : '',
  activeTenantId: typeof window !== 'undefined' ? localStorage.getItem(TENANT_KEY) || '' : '',
  locale: readInitialLocale() as 'id' | 'en',
  user: null as { id: number; name: string; email: string } | null,
  tenants: [] as TenantSummary[],
  ready: false,
  error: '' as string,
  versionCounter: 0,
})

export function setLocale(locale: 'id' | 'en'): void {
  sessionState.locale = locale
  if (typeof window !== 'undefined') {
    localStorage.setItem(LOCALE_KEY, locale)
  }
}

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

  const activeObj = payload.tenants.find((t) => t.id === chosen)
  if (activeObj?.locale === 'en' || activeObj?.locale === 'id') {
    setLocale(activeObj.locale)
  }

  if (typeof window !== 'undefined') {
    localStorage.setItem(TOKEN_KEY, sessionState.token)
    localStorage.setItem(TENANT_KEY, sessionState.activeTenantId)
  }
}

export function switchActiveTenant(tenantId: string): void {
  sessionState.activeTenantId = tenantId
  sessionState.versionCounter += 1
  const activeObj = sessionState.tenants.find((t) => t.id === tenantId)
  if (activeObj?.locale === 'en' || activeObj?.locale === 'id') {
    setLocale(activeObj.locale)
  }
  if (typeof window !== 'undefined') {
    localStorage.setItem(TENANT_KEY, tenantId)
  }
}
