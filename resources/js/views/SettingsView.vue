<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import TenantStreamSettings from '@/components/TenantStreamSettings.vue'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import type { AccountItem } from '@/types/ledger'

const sources = ref<any[]>([])
const rules = ref<any[]>([])
const periods = ref<any[]>([])
const accounts = ref<AccountItem[]>([])
const revealedSecret = ref<{ source_app: string; secret: string } | null>(null)
const loading = ref(true)
const error = ref('')

async function loadSettings(): Promise<void> {
  if (!sessionState.activeTenantId) return
  loading.value = true
  error.value = ''
  try {
    const [srcRes, ruleRes, perRes, accRes] = await Promise.all([
      apiRequest<{ data: any[] }>('/api/v1/streams/sources'),
      apiRequest<{ data: any[] }>('/api/v1/streams/rules'),
      apiRequest<{ data: any[] }>('/api/v1/fiscal-periods'),
      apiRequest<{ data: AccountItem[] }>('/api/v1/accounts'),
    ])
    sources.value = srcRes.data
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

async function handleSaveRule(payload: any): Promise<void> {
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
      <h1 class="text-xl font-bold text-slate-900">Pengaturan Stream HMAC, Mapping COA & Kunci Periode</h1>
      <p class="text-xs text-slate-500 mt-0.5">
        Kelola kredensial webhook per proyek, aturan translasi event ke jurnal, dan penguncian periode buku besar.
      </p>
    </header>

    <TenantStreamSettings
      :sources="sources"
      :rules="rules"
      :periods="periods"
      :accounts="accounts"
      :revealed-secret="revealedSecret"
      :loading="loading"
      :error="error"
      @create-source="handleCreateSource"
      @save-rule="handleSaveRule"
      @toggle-period="handleTogglePeriod"
    />
  </div>
</template>
