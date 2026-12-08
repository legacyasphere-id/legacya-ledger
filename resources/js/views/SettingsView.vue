<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { AlertCircle } from 'lucide-vue-next'
import TenantStreamSettings from '@/components/TenantStreamSettings.vue'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import type { AccountItem, BillingStatusSummary, StreamSubscriptionItem } from '@/types/ledger'
import { t } from '@/utils/i18n'

const sources = ref<any[]>([])
const subscriptions = ref<StreamSubscriptionItem[]>([])
const billing = ref<BillingStatusSummary | null>(null)
const rules = ref<any[]>([])
const periods = ref<any[]>([])
const accounts = ref<AccountItem[]>([])
const revealedSecret = ref<{ source_app: string; secret: string } | null>(null)
const revealedWebhookSecret = ref<{ label: string; secret: string } | null>(null)
const loading = ref(true)
const error = ref('')

async function loadSettings(): Promise<void> {
  if (!sessionState.activeTenantId) return
  loading.value = true
  error.value = ''
  try {
    const [srcRes, subRes, billRes, ruleRes, perRes, accRes] = await Promise.all([
      apiRequest<{ data: any[] }>('/api/v1/streams/sources').catch(() => ({ data: [] })),
      apiRequest<{ data: StreamSubscriptionItem[] }>('/api/v1/streams/subscriptions').catch(() => ({ data: [] })),
      apiRequest<{ data: BillingStatusSummary }>('/api/v1/billing/status').catch(() => ({ data: null })),
      apiRequest<{ data: any[] }>('/api/v1/streams/rules').catch(() => ({ data: [] })),
      apiRequest<{ data: any[] }>('/api/v1/fiscal-periods'),
      apiRequest<{ data: AccountItem[] }>('/api/v1/accounts'),
    ])
    sources.value = srcRes.data
    subscriptions.value = subRes.data
    billing.value = billRes.data
    rules.value = ruleRes.data
    periods.value = perRes.data
    accounts.value = accRes.data
  } catch (e: any) {
    error.value = e?.message || 'Gagal memuat pengaturan stream & periode.'
  } finally {
    loading.value = false
  }
}

async function handleCreateSource(payload: { source_app: string; label: string }): Promise<void> {
  error.value = ''
  try {
    const res = await apiRequest<{ data: { source: any; signing_secret: string } }>('/api/v1/streams/sources', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
    revealedSecret.value = {
      source_app: res.data.source.source_app,
      secret: res.data.signing_secret,
    }
    await loadSettings()
  } catch (e: any) {
    error.value = e?.message || 'Gagal membuat signing secret.'
  }
}

async function handleCreateSubscription(payload: {
  label: string
  target_url: string
  subscribed_events: string[]
}): Promise<void> {
  error.value = ''
  try {
    const res = await apiRequest<{ data: { subscription: StreamSubscriptionItem; signing_secret: string } }>(
      '/api/v1/streams/subscriptions',
      {
        method: 'POST',
        body: JSON.stringify(payload),
      },
    )
    revealedWebhookSecret.value = {
      label: res.data.subscription.label,
      secret: res.data.signing_secret,
    }
    await loadSettings()
  } catch (e: any) {
    error.value = e?.message || 'Gagal mendaftarkan outbound webhook.'
  }
}

async function handleToggleSubscription(payload: { id: string; is_active: boolean }): Promise<void> {
  error.value = ''
  try {
    await apiRequest(`/api/v1/streams/subscriptions/${payload.id}`, {
      method: 'PATCH',
      body: JSON.stringify({ is_active: payload.is_active }),
    })
    await loadSettings()
  } catch (e: any) {
    error.value = e?.message || 'Gagal memperbarui status langganan webhook.'
  }
}

async function handleDeleteSubscription(id: string): Promise<void> {
  error.value = ''
  try {
    await apiRequest(`/api/v1/streams/subscriptions/${id}`, {
      method: 'DELETE',
    })
    await loadSettings()
  } catch (e: any) {
    error.value = e?.message || 'Gagal menghapus langganan webhook.'
  }
}

async function handleSyncStarterRules(): Promise<void> {
  error.value = ''
  try {
    await apiRequest('/api/v1/streams/rules/sync-defaults', {
      method: 'POST',
    })
    await loadSettings()
  } catch (e: any) {
    error.value = e?.message || 'Gagal menyinkronkan starter mapping rules.'
  }
}

async function handleSaveRule(payload: any): Promise<void> {
  error.value = ''
  try {
    await apiRequest('/api/v1/streams/rules', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
    await loadSettings()
  } catch (e: any) {
    error.value = e?.message || 'Gagal menyimpan mapping rule.'
  }
}

async function handleTogglePeriod(payload: { period_ym: string; action: 'close' | 'reopen' }): Promise<void> {
  error.value = ''
  try {
    await apiRequest(`/api/v1/fiscal-periods/${payload.period_ym}/${payload.action}`, {
      method: 'POST',
    })
    await loadSettings()
  } catch (e: any) {
    error.value = e?.message || 'Gagal memperbarui status periode.'
  }
}

onMounted(loadSettings)
watch(() => sessionState.versionCounter, loadSettings)
</script>

<template>
  <div class="space-y-6">
    <header>
      <h1 class="text-xl font-bold text-slate-900">{{ t('settingsTitle') }}</h1>
      <p class="text-xs text-slate-500 mt-0.5">
        {{ t('settingsSubtitle') }}
      </p>
    </header>

    <div v-if="error" class="p-4 rounded-2xl bg-red-50 border border-red-200 flex items-center gap-2 text-xs text-red-700 font-medium">
      <AlertCircle class="w-4 h-4 shrink-0" />
      <span>{{ error }}</span>
    </div>

    <TenantStreamSettings
      :sources="sources"
      :subscriptions="subscriptions"
      :billing="billing"
      :rules="rules"
      :periods="periods"
      :accounts="accounts"
      :revealed-secret="revealedSecret"
      :revealed-webhook-secret="revealedWebhookSecret"
      :loading="loading"
      :error="error"
      @create-source="handleCreateSource"
      @create-subscription="handleCreateSubscription"
      @toggle-subscription="handleToggleSubscription"
      @delete-subscription="handleDeleteSubscription"
      @sync-starter-rules="handleSyncStarterRules"
      @save-rule="handleSaveRule"
      @toggle-period="handleTogglePeriod"
    />
  </div>
</template>
