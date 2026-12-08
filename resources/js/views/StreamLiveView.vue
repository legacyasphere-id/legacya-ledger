<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import StreamFeedPanel from '@/components/StreamFeedPanel.vue'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import type { StreamInboxItem, StreamOutboxItem } from '@/types/ledger'

const inbox = ref<StreamInboxItem[]>([])
const outbox = ref<StreamOutboxItem[]>([])
const loading = ref(true)
const simulating = ref(false)
const error = ref('')

async function loadFeed(): Promise<void> {
  if (!sessionState.activeTenantId) return
  loading.value = true
  error.value = ''
  try {
    const res = await apiRequest<{ data: { inbox: StreamInboxItem[]; outbox: StreamOutboxItem[] } }>(
      '/api/v1/streams/feed',
    )
    inbox.value = res.data.inbox
    outbox.value = res.data.outbox
  } catch (e: any) {
    error.value = e?.message || 'Gagal memuat stream feed.'
  } finally {
    loading.value = false
  }
}

async function handleSimulate(): Promise<void> {
  simulating.value = true
  error.value = ''
  try {
    await apiRequest('/api/v1/streams/simulate', { method: 'POST' })
    await loadFeed()
  } catch (e: any) {
    error.value = e?.message || 'Simulasi event POS gagal.'
  } finally {
    simulating.value = false
  }
}

onMounted(loadFeed)
watch(() => sessionState.versionCounter, loadFeed)
</script>

<template>
  <div class="space-y-6">
    <header>
      <h1 class="text-xl font-bold text-slate-900">Stream Live Bus (Cross-Project Ingestion)</h1>
      <p class="text-xs text-slate-500 mt-0.5">
        Konsumsi event idempoten dari Legacya-Pos-Ui, mini-erp, dan n8n ke dalam jurnal double-entry secara otomatis.
      </p>
    </header>

    <StreamFeedPanel
      :inbox="inbox"
      :outbox="outbox"
      :loading="loading"
      :error="error"
      :simulating="simulating"
      @refresh="loadFeed"
      @simulate="handleSimulate"
    />
  </div>
</template>
