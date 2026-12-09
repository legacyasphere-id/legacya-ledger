<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import StreamFeedPanel from '@/components/StreamFeedPanel.vue'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import type { StreamInboxItem, StreamOutboxItem } from '@/types/ledger'
import { t } from '@/utils/i18n'

const inbox = ref<StreamInboxItem[]>([])
const outbox = ref<StreamOutboxItem[]>([])
const loading = ref(true)
const simulating = ref(false)
const dispatching = ref(false)
const retryingId = ref<string | null>(null)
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

async function handleDispatchOutbox(): Promise<void> {
  dispatching.value = true
  error.value = ''
  try {
    await apiRequest('/api/v1/streams/outbox/dispatch', { method: 'POST' })
    await loadFeed()
  } catch (e: any) {
    error.value = e?.message || 'Dispatch outbound webhook gagal.'
  } finally {
    dispatching.value = false
  }
}

async function handleRetryOutbox(outboxId: string): Promise<void> {
  retryingId.value = outboxId
  error.value = ''
  try {
    await apiRequest(`/api/v1/streams/outbox/${outboxId}/retry`, { method: 'POST' })
    await loadFeed()
  } catch (e: any) {
    error.value = e?.message || 'Retry item outbox gagal.'
  } finally {
    retryingId.value = null
  }
}

onMounted(loadFeed)
watch(() => sessionState.versionCounter, loadFeed)
</script>

<template>
  <div class="space-y-6">
    <header>
      <h1 class="text-xl font-bold text-slate-900">{{ t('streamLiveTitle') }}</h1>
      <p class="text-xs text-slate-500 mt-0.5">
        {{ t('streamLiveSubtitle') }}
      </p>
    </header>

    <StreamFeedPanel
      :inbox="inbox"
      :outbox="outbox"
      :loading="loading"
      :error="error"
      :simulating="simulating"
      :dispatching="dispatching"
      :retrying-id="retryingId"
      @refresh="loadFeed"
      @simulate="handleSimulate"
      @dispatch-outbox="handleDispatchOutbox"
      @retry-outbox="handleRetryOutbox"
    />
  </div>
</template>
