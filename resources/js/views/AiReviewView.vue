<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { AlertCircle, Sparkles } from 'lucide-vue-next'
import AiReviewCard from '@/components/AiReviewCard.vue'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import type { AccountItem, AiExtractionJobItem } from '@/types/ledger'

const jobs = ref<AiExtractionJobItem[]>([])
const accounts = ref<AccountItem[]>([])
const statusFilter = ref('completed')
const loading = ref(true)
const error = ref('')
const busyJobId = ref('')

const inputRef = ref('struk-indihome-kantor.pdf')
const receiptText = ref('Tagihan Internet Telkom Indihome Rp 550.000 + PPN Rp 60.500 Total Rp 610.500')
const extracting = ref(false)
const extractMessage = ref('')

async function loadQueue(): Promise<void> {
  if (!sessionState.activeTenantId) return
  loading.value = true
  error.value = ''
  try {
    const [jobsRes, accRes] = await Promise.all([
      apiRequest<{ data: AiExtractionJobItem[] }>(`/api/v1/ai/jobs?status=${statusFilter.value}`),
      apiRequest<{ data: AccountItem[] }>('/api/v1/accounts'),
    ])
    jobs.value = jobsRes.data.filter((j) => j.job_type !== 'qa_query')
    accounts.value = accRes.data
  } catch (e: any) {
    error.value = e?.message || 'Gagal memuat antrean review AI.'
  } finally {
    loading.value = false
  }
}

async function handleExtractReceipt(): Promise<void> {
  extracting.value = true
  extractMessage.value = ''
  try {
    await apiRequest('/api/v1/ai/extract-receipt', {
      method: 'POST',
      body: JSON.stringify({
        input_ref: inputRef.value.trim(),
        receipt_text: receiptText.value.trim(),
        auto_post: false,
      }),
    })
    statusFilter.value = 'completed'
    await loadQueue()
  } catch (e: any) {
    extractMessage.value = e?.message || 'Ekstraksi Gemini AI gagal.'
  } finally {
    extracting.value = false
  }
}

async function handleApprove(payload: { id: string; suggested_coa_code: string; payment_account_code: string }): Promise<void> {
  busyJobId.value = payload.id
  try {
    await apiRequest(`/api/v1/ai/jobs/${payload.id}/approve`, {
      method: 'POST',
      body: JSON.stringify({
        suggested_coa_code: payload.suggested_coa_code,
        payment_account_code: payload.payment_account_code,
      }),
    })
    await loadQueue()
  } catch (e: any) {
    error.value = e?.message || 'Gagal menyetujui draft AI.'
  } finally {
    busyJobId.value = ''
  }
}

async function handleReject(id: string): Promise<void> {
  busyJobId.value = id
  try {
    await apiRequest(`/api/v1/ai/jobs/${id}/reject`, { method: 'POST' })
    await loadQueue()
  } catch (e: any) {
    error.value = e?.message || 'Gagal menolak draft AI.'
  } finally {
    busyJobId.value = ''
  }
}

onMounted(loadQueue)
watch([() => sessionState.versionCounter, statusFilter], loadQueue)
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-bold text-slate-900">Gemini AI Ingestion & Review Queue</h1>
        <p class="text-xs text-slate-500 mt-0.5">
          Ekstraksi struk & mutasi bank via gemini-3.5-flash-lite dengan validasi matematika deterministik (confidence &lt; 85% wajib review).
        </p>
      </div>

      <div class="inline-flex rounded-xl border border-slate-200 bg-white p-1 text-xs font-semibold">
        <button
          v-for="tab in [
            { key: 'completed', label: 'Menunggu Review' },
            { key: 'approved', label: 'Sudah Diposting' },
            { key: 'failed', label: 'Gagal Validasi' },
          ]"
          :key="tab.key"
          type="button"
          class="px-3 py-1.5 rounded-lg transition-colors"
          :class="statusFilter === tab.key ? 'bg-brand text-white' : 'text-slate-600 hover:bg-slate-50'"
          @click="statusFilter = tab.key"
        >
          {{ tab.label }}
        </button>
      </div>
    </header>

    <!-- Gemini OCR Submission Box -->
    <section class="bg-white border border-slate-200 rounded-2xl p-5">
      <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2 mb-3">
        <Sparkles class="w-4 h-4 text-brand" />
        Ekstrak Struk / Tagihan Pemasok Baru dengan Gemini AI
      </h2>
      <form class="grid grid-cols-1 lg:grid-cols-12 gap-3" @submit.prevent="handleExtractReceipt">
        <input
          v-model="inputRef"
          type="text"
          required
          placeholder="Nama berkas / referensi struk"
          class="lg:col-span-3 text-xs border border-slate-200 rounded-xl px-3 py-2"
        />
        <input
          v-model="receiptText"
          type="text"
          required
          placeholder="Tempel teks OCR struk atau rincian faktur pemasok..."
          class="lg:col-span-7 text-xs border border-slate-200 rounded-xl px-3 py-2"
        />
        <button
          type="submit"
          :disabled="extracting"
          class="lg:col-span-2 px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark disabled:opacity-50"
        >
          {{ extracting ? 'Memproses...' : 'Ekstrak via Gemini' }}
        </button>
      </form>
      <p v-if="extractMessage" class="mt-2.5 text-xs text-amber-700 font-medium">
        {{ extractMessage }}
      </p>
    </section>

    <!-- Loading / Error / Empty / List -->
    <div v-if="loading" class="space-y-4">
      <div v-for="n in 2" :key="n" class="h-44 rounded-2xl bg-white border border-slate-200 animate-pulse" />
    </div>

    <div
      v-else-if="error"
      class="p-4 rounded-2xl bg-red-50 border border-red-200 flex items-center justify-between"
    >
      <div class="flex items-center gap-2 text-xs text-red-700 font-medium">
        <AlertCircle class="w-4 h-4" />
        <span>{{ error }}</span>
      </div>
      <button
        type="button"
        class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-white border border-red-200 text-red-700"
        @click="loadQueue"
      >
        Muat Ulang
      </button>
    </div>

    <div
      v-else-if="jobs.length === 0"
      class="bg-white border border-slate-200 rounded-2xl py-12 text-center"
    >
      <Sparkles class="w-8 h-8 text-slate-400 mx-auto mb-2" />
      <p class="text-sm font-semibold text-slate-800">Tidak ada item pada tab {{ statusFilter }}</p>
      <p class="text-xs text-slate-500 mt-1">
        Kirim teks struk di atas untuk menguji ekstraksi Gemini AI ke antrean review.
      </p>
    </div>

    <div v-else class="space-y-4">
      <AiReviewCard
        v-for="job in jobs"
        :key="job.id"
        :job="job"
        :accounts="accounts"
        :busy="busyJobId === job.id"
        @approve="handleApprove"
        @reject="handleReject"
      />
    </div>
  </div>
</template>
