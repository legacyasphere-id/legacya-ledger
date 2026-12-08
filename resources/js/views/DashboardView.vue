<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import {
  AlertCircle,
  ArrowRight,
  CheckCircle2,
  Send,
  Sparkles,
  TrendingUp,
  Wallet,
} from 'lucide-vue-next'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import { formatIdr } from '@/utils/format'

const router = useRouter()

const loading = ref(true)
const error = ref('')
const data = ref<any>(null)

const copilotQuestion = ref('Berapa laba bersih dan posisi kas akhir periode ini?')
const copilotAnswer = ref('')
const copilotAsking = ref(false)

async function loadDashboard(): Promise<void> {
  if (!sessionState.activeTenantId) return
  loading.value = true
  error.value = ''
  try {
    const res = await apiRequest<{ data: any }>('/api/v1/dashboard')
    data.value = res.data
  } catch (e: any) {
    error.value = e?.message || 'Gagal memuat ringkasan dashboard.'
  } finally {
    loading.value = false
  }
}

async function askCopilot(): Promise<void> {
  if (!copilotQuestion.value.trim()) return
  copilotAsking.value = true
  try {
    const res = await apiRequest<{ data: { answer: string } }>('/api/v1/ai/ask-ledger', {
      method: 'POST',
      body: JSON.stringify({ question: copilotQuestion.value }),
    })
    copilotAnswer.value = res.data.answer
  } catch (e: any) {
    copilotAnswer.value = e?.message || 'Copilot belum dapat memproses pertanyaan.'
  } finally {
    copilotAsking.value = false
  }
}

onMounted(loadDashboard)
watch(() => sessionState.versionCounter, loadDashboard)
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-bold text-slate-900">Ringkasan Keuangan & Stream</h1>
        <p class="text-xs text-slate-500 mt-0.5">
          Buku besar real-time berbasis double-entry integer IDR dengan isolasi multi-tenant.
        </p>
      </div>
      <div v-if="data?.kpis" class="flex items-center gap-2">
        <span
          class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-semibold border"
          :class="
            data.kpis.is_balanced
              ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
              : 'bg-red-50 text-red-700 border-red-200'
          "
        >
          <CheckCircle2 class="w-3.5 h-3.5" />
          {{ data.kpis.is_balanced ? 'Neraca Seimbang (Aset = Kewajiban + Ekuitas)' : 'Perhatian: Selisih Neraca' }}
        </span>
      </div>
    </header>

    <!-- Loading Skeleton -->
    <div v-if="loading" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
      <div v-for="n in 4" :key="n" class="h-28 rounded-2xl bg-white border border-slate-200 p-5 animate-pulse" />
    </div>

    <!-- Error Banner -->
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
        @click="loadDashboard"
      >
        Coba Lagi
      </button>
    </div>

    <template v-else-if="data">
      <!-- KPI Grid -->
      <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div class="bg-white border border-slate-200 rounded-2xl p-5">
          <p class="text-xs font-semibold text-slate-500 flex items-center justify-between">
            <span>Pendapatan Periode Ini</span>
            <TrendingUp class="w-4 h-4 text-brand" />
          </p>
          <p class="mt-2 text-xl font-bold text-slate-900 font-mono tabular-nums">
            {{ formatIdr(data.kpis.total_revenue) }}
          </p>
          <p class="mt-1 text-[11px] text-slate-500">
            Laba Bersih: <strong class="font-mono tabular-nums text-emerald-700">{{ formatIdr(data.kpis.net_income) }}</strong>
          </p>
        </div>

        <div class="bg-white border border-slate-200 rounded-2xl p-5">
          <p class="text-xs font-semibold text-slate-500 flex items-center justify-between">
            <span>Saldo Kas & Bank</span>
            <Wallet class="w-4 h-4 text-brand" />
          </p>
          <p class="mt-2 text-xl font-bold text-slate-900 font-mono tabular-nums">
            {{ formatIdr(data.kpis.closing_cash) }}
          </p>
          <p class="mt-1 text-[11px] text-slate-500">
            Total Aset: <strong class="font-mono tabular-nums text-slate-800">{{ formatIdr(data.kpis.total_assets) }}</strong>
          </p>
        </div>

        <div class="bg-white border border-slate-200 rounded-2xl p-5">
          <p class="text-xs font-semibold text-slate-500">Piutang vs Utang Terbuka</p>
          <p class="mt-2 text-base font-bold text-slate-900 font-mono tabular-nums">
            AR: {{ formatIdr(data.kpis.open_receivables) }}
          </p>
          <p class="mt-1 text-xs font-semibold text-slate-600 font-mono tabular-nums">
            AP: {{ formatIdr(data.kpis.open_payables) }}
          </p>
        </div>

        <div class="bg-white border border-slate-200 rounded-2xl p-5 flex flex-col justify-between">
          <div>
            <p class="text-xs font-semibold text-slate-500">Antrean Review AI & Stream</p>
            <p class="mt-2 text-xl font-bold text-slate-900 font-mono tabular-nums">
              {{ data.kpis.pending_ai_jobs }} Draft AI
            </p>
          </div>
          <button
            type="button"
            class="mt-2 inline-flex items-center gap-1 text-xs font-semibold text-brand hover:text-brand-dark"
            @click="router.push('/ai-review')"
          >
            Buka AI Review Queue <ArrowRight class="w-3.5 h-3.5" />
          </button>
        </div>
      </div>

      <!-- Read-Only Gemini Financial Copilot Bar -->
      <section class="bg-white border border-slate-200 rounded-2xl p-5">
        <div class="flex items-center gap-2 text-xs font-bold text-slate-900 mb-2">
          <Sparkles class="w-4 h-4 text-brand" />
          <span>Financial Copilot (Read-Only SQL Summary Context)</span>
        </div>
        <form class="flex flex-col sm:flex-row gap-2.5" @submit.prevent="askCopilot">
          <input
            v-model="copilotQuestion"
            type="text"
            placeholder="Tanyakan ringkasan laba bersih, beban terbesar, atau posisi kas..."
            class="flex-1 text-xs border border-slate-200 rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-brand"
          />
          <button
            type="submit"
            :disabled="copilotAsking"
            class="inline-flex items-center justify-center gap-1.5 px-4 py-2.5 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark disabled:opacity-50"
          >
            <Send class="w-3.5 h-3.5" />
            {{ copilotAsking ? 'Menganalisis...' : 'Tanya Ledger' }}
          </button>
        </form>
        <div
          v-if="copilotAnswer"
          class="mt-3 p-3.5 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-800 leading-relaxed"
        >
          {{ copilotAnswer }}
        </div>
      </section>

      <!-- Recent Journals & Recent Stream Events -->
      <div class="grid grid-cols-1 xl:grid-cols-2 gap-6">
        <section class="bg-white border border-slate-200 rounded-2xl p-5">
          <div class="flex items-center justify-between pb-3 border-b border-slate-100">
            <h2 class="text-sm font-bold text-slate-900">Jurnal Terakhir Diposting</h2>
            <button
              type="button"
              class="text-xs font-semibold text-brand hover:underline"
              @click="router.push('/journals')"
            >
              Lihat Semua
            </button>
          </div>

          <div v-if="data.recent_journals.length === 0" class="py-8 text-center text-xs text-slate-500">
            Belum ada jurnal tercatat di workspace ini.
          </div>
          <div v-else class="divide-y divide-slate-100">
            <div
              v-for="j in data.recent_journals"
              :key="j.id"
              class="py-3 flex items-center justify-between gap-3 text-xs"
            >
              <div class="min-w-0">
                <p class="font-bold text-slate-900 font-mono">
                  {{ j.entry_no }}
                  <span class="ml-1.5 text-[10px] px-2 py-0.5 rounded bg-slate-100 text-slate-600 uppercase">
                    {{ j.source_type }}
                  </span>
                </p>
                <p class="text-slate-500 truncate mt-0.5">{{ j.memo || '-' }}</p>
              </div>
              <div class="text-right shrink-0">
                <p class="font-bold font-mono tabular-nums text-slate-900">{{ formatIdr(j.total_debit) }}</p>
                <p class="text-[11px] text-slate-500 font-mono">{{ j.entry_date }}</p>
              </div>
            </div>
          </div>
        </section>

        <section class="bg-white border border-slate-200 rounded-2xl p-5">
          <div class="flex items-center justify-between pb-3 border-b border-slate-100">
            <h2 class="text-sm font-bold text-slate-900">Event Stream Terbaru</h2>
            <button
              type="button"
              class="text-xs font-semibold text-brand hover:underline"
              @click="router.push('/streams')"
            >
              Buka Monitor Stream
            </button>
          </div>

          <div v-if="data.recent_streams.length === 0" class="py-8 text-center text-xs text-slate-500">
            Belum ada event lintas proyek yang diterima.
          </div>
          <div v-else class="divide-y divide-slate-100">
            <div
              v-for="s in data.recent_streams"
              :key="s.id"
              class="py-3 flex items-center justify-between gap-3 text-xs"
            >
              <div class="min-w-0">
                <p class="font-bold font-mono text-slate-900">{{ s.event_type }}</p>
                <p class="text-[11px] text-slate-500 font-mono truncate">{{ s.idempotency_key }}</p>
              </div>
              <span
                class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold border"
                :class="
                  s.status === 'processed'
                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    : 'bg-amber-50 text-amber-700 border-amber-200'
                "
              >
                {{ s.status === 'processed' ? 'posted' : s.status }}
              </span>
            </div>
          </div>
        </section>
      </div>
    </template>
  </div>
</template>
