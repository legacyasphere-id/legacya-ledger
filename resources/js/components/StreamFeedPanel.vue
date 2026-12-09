<script setup lang="ts">
import { Activity, AlertCircle, CheckCircle2, Clock, Play, RefreshCw, RotateCcw, Send } from 'lucide-vue-next'
import type { StreamInboxItem, StreamOutboxItem } from '@/types/ledger'
import { formatIdr } from '@/utils/format'

defineProps<{
  inbox: StreamInboxItem[]
  outbox: StreamOutboxItem[]
  loading: boolean
  error: string
  simulating?: boolean
  dispatching?: boolean
  retryingId?: string | null
}>()

const emit = defineEmits<{
  (e: 'refresh'): void
  (e: 'simulate'): void
  (e: 'dispatch-outbox'): void
  (e: 'retry-outbox', outboxId: string): void
}>()

function statusBadgeClass(status: string): string {
  if (status === 'processed' || status === 'delivered') {
    return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  }
  if (status === 'needs_review' || status === 'pending') {
    return 'bg-amber-50 text-amber-700 border-amber-200'
  }
  return 'bg-red-50 text-red-700 border-red-200'
}

function statusLabel(status: string): string {
  if (status === 'processed') return 'posted'
  return status
}

function extractTotal(item: StreamInboxItem): number | null {
  const payload = (item.payload_json as any)?.payload
  if (payload && typeof payload.total === 'number') return payload.total
  return null
}
</script>

<template>
  <section class="bg-white border border-slate-200 rounded-2xl p-5">
    <div class="flex flex-wrap items-center justify-between gap-3 pb-4 border-b border-slate-100">
      <div>
        <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
          <Activity class="w-4 h-4 text-brand" />
          Live Cross-Project Event Stream
        </h2>
        <p class="text-xs text-slate-500 mt-0.5">
          Event masuk terverifikasi HMAC-SHA256 dan antrean pengiriman webhook keluar (StreamOutbox).
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <button
          type="button"
          data-testid="dispatch-outbox-btn"
          :disabled="loading || dispatching"
          class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-slate-900 text-white hover:bg-slate-800 disabled:opacity-50"
          @click="emit('dispatch-outbox')"
        >
          <Send class="w-3.5 h-3.5" />
          {{ dispatching ? 'Dispatching...' : 'Dispatch Outbox' }}
        </button>
        <button
          type="button"
          data-testid="simulate-stream-btn"
          :disabled="loading || simulating"
          class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark disabled:opacity-50"
          @click="emit('simulate')"
        >
          <Play class="w-3.5 h-3.5" />
          {{ simulating ? 'Mengirim...' : 'Simulasi POS Event' }}
        </button>
        <button
          type="button"
          data-testid="refresh-stream-btn"
          :disabled="loading"
          class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border border-slate-200 text-slate-700 hover:bg-slate-50"
          @click="emit('refresh')"
        >
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loading }" />
          Muat Ulang
        </button>
      </div>
    </div>

    <!-- Loading Skeleton -->
    <div v-if="loading" data-testid="stream-loading" class="py-6 space-y-3">
      <div v-for="n in 3" :key="n" class="h-14 rounded-xl bg-slate-100 animate-pulse" />
    </div>

    <!-- Error State -->
    <div
      v-else-if="error"
      data-testid="stream-error"
      class="mt-4 p-4 rounded-xl bg-red-50 border border-red-200 flex items-center justify-between gap-3"
    >
      <div class="flex items-center gap-2 text-xs text-red-700 font-medium">
        <AlertCircle class="w-4 h-4 shrink-0" />
        <span>{{ error }}</span>
      </div>
      <button
        type="button"
        data-testid="retry-stream-btn"
        class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-white border border-red-200 text-red-700 hover:bg-red-100"
        @click="emit('refresh')"
      >
        Coba Lagi
      </button>
    </div>

    <!-- Empty State -->
    <div
      v-else-if="inbox.length === 0 && outbox.length === 0"
      data-testid="stream-empty"
      class="py-10 text-center"
    >
      <Clock class="w-8 h-8 text-slate-400 mx-auto mb-2" />
      <p class="text-sm font-semibold text-slate-800">Belum ada event stream masuk</p>
      <p class="text-xs text-slate-500 mt-1 max-w-md mx-auto">
        Hubungkan webhook Legacya-Pos-Ui atau klik tombol simulasi untuk menguji konsumsi event idempoten ke jurnal.
      </p>
      <button
        type="button"
        class="mt-4 px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark"
        @click="emit('simulate')"
      >
        Kirim Sample Event POS Pertama
      </button>
    </div>

    <!-- Populated Inbox + Outbox Split -->
    <div v-else class="mt-4 grid grid-cols-1 xl:grid-cols-3 gap-4">
      <div class="xl:col-span-2 space-y-2.5">
        <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">
          Stream Inbox ({{ inbox.length }})
        </p>
        <div v-if="inbox.length === 0" class="p-4 rounded-xl border border-slate-200 bg-slate-50/40 text-xs text-slate-500">
          Belum ada event masuk pada workspace ini.
        </div>
        <div
          v-for="item in inbox"
          :key="item.id"
          class="p-3.5 rounded-xl border border-slate-200 bg-slate-50/50 flex flex-wrap items-center justify-between gap-3"
        >
          <div class="min-w-0">
            <div class="flex items-center gap-2">
              <span class="text-xs font-bold text-slate-900 font-mono">{{ item.event_type }}</span>
              <span class="text-[11px] px-2 py-0.5 rounded-md bg-slate-200/70 text-slate-700 font-medium">
                {{ item.source_app }}
              </span>
              <span
                class="text-[11px] px-2 py-0.5 rounded-full border font-semibold"
                :class="statusBadgeClass(item.status)"
              >
                {{ statusLabel(item.status) }}
              </span>
            </div>
            <p class="text-[11px] text-slate-500 font-mono mt-1 truncate">
              Idempotency: {{ item.idempotency_key }}
            </p>
          </div>
          <div class="text-right">
            <p v-if="extractTotal(item) !== null" class="text-xs font-bold text-slate-900 font-mono tabular-nums">
              {{ formatIdr(extractTotal(item)) }}
            </p>
            <p class="text-[11px] text-slate-500 mt-0.5">
              {{ item.journal_entry_id ? 'Jurnal Otomatis Terbentuk' : 'Menunggu Mapping Rule' }}
            </p>
          </div>
        </div>
      </div>

      <div class="space-y-2.5">
        <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">
          Stream Outbox ({{ outbox.length }})
        </p>
        <div
          v-for="out in outbox.slice(0, 8)"
          :key="out.id"
          class="p-3 rounded-xl border border-slate-200 bg-white space-y-1.5"
        >
          <div class="flex items-center justify-between gap-2">
            <div class="min-w-0">
              <p class="text-xs font-semibold text-slate-800 font-mono flex items-center gap-1.5">
                <CheckCircle2
                  class="w-3.5 h-3.5 shrink-0"
                  :class="out.status === 'delivered' ? 'text-emerald-600' : out.status === 'dead_letter' ? 'text-red-600' : 'text-amber-500'"
                />
                <span class="truncate">{{ out.event_type }}</span>
              </p>
              <p class="text-[11px] text-slate-500 font-mono truncate mt-0.5">
                Ref: {{ (out.payload_json as any)?.entry_no || out.aggregate_id }} | Attempts: {{ out.attempts }}
              </p>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
              <span
                class="text-[10px] font-semibold px-2 py-0.5 rounded-full border"
                :class="statusBadgeClass(out.status)"
              >
                {{ out.status }}
              </span>
              <button
                v-if="out.status !== 'delivered'"
                type="button"
                :data-testid="`retry-outbox-${out.id}`"
                :disabled="retryingId === out.id"
                class="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-lg text-[10px] font-semibold border border-slate-200 text-slate-700 hover:bg-slate-50 disabled:opacity-50"
                @click="emit('retry-outbox', out.id)"
              >
                <RotateCcw class="w-2.5 h-2.5" />
                Retry
              </button>
            </div>
          </div>
          <p v-if="out.last_error" class="text-[10px] text-red-600 font-mono truncate">
            {{ out.last_error }}
          </p>
        </div>
      </div>
    </div>
  </section>
</template>
