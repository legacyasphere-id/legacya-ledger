<script setup lang="ts">
import { computed, ref } from 'vue'
import { AlertTriangle, Check, FileCheck2, Sparkles, X } from 'lucide-vue-next'
import type { AccountItem, AiExtractionJobItem } from '@/types/ledger'
import { formatConfidence, formatIdr } from '@/utils/format'

const props = defineProps<{
  job: AiExtractionJobItem
  accounts: AccountItem[]
  busy?: boolean
}>()

const emit = defineEmits<{
  (e: 'approve', payload: { id: string; suggested_coa_code: string; payment_account_code: string }): void
  (e: 'reject', id: string): void
}>()

const extracted = computed(() => props.job.extracted_json || {})
const selectedCoa = ref<string>(String(extracted.value.suggested_coa_code || '6102'))
const selectedPaymentCoa = ref<string>(props.job.job_type === 'bank_categorize' ? '1102' : '2101')

const isLowConfidence = computed(() => (props.job.confidence ?? 0) < 0.85)
const totalAmount = computed(() =>
  Number(extracted.value.total ?? extracted.value.amount ?? 0),
)
</script>

<template>
  <article class="bg-white border border-slate-200 rounded-2xl p-5">
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
      <!-- Left: Raw Source & AI Confidence Gate -->
      <div class="lg:col-span-5 p-4 rounded-xl bg-slate-50 border border-slate-200/80 flex flex-col justify-between">
        <div>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-md bg-brand-light text-brand-dark">
              <Sparkles class="w-3 h-3" />
              {{ job.job_type === 'receipt_ocr' ? 'Gemini Receipt OCR' : 'Gemini Bank Categorizer' }}
            </span>
            <span
              data-testid="confidence-badge"
              class="text-[11px] font-bold px-2.5 py-0.5 rounded-full border tabular-nums"
              :class="
                isLowConfidence
                  ? 'bg-amber-50 text-amber-700 border-amber-200'
                  : 'bg-emerald-50 text-emerald-700 border-emerald-200'
              "
            >
              Confidence: {{ formatConfidence(job.confidence) }}
            </span>
          </div>

          <p class="mt-3 text-xs font-bold text-slate-900 break-all flex items-center gap-1.5">
            <FileCheck2 class="w-4 h-4 text-slate-500 shrink-0" />
            <span>{{ job.input_ref }}</span>
          </p>
          <p class="text-[11px] text-slate-500 font-mono mt-1">Model: {{ job.model }}</p>

          <div
            v-if="job.raw_input_json"
            class="mt-3 p-2.5 rounded-lg bg-white border border-slate-200 text-[11px] font-mono text-slate-600 break-words"
          >
            {{ (job.raw_input_json as any).receipt_text || (job.raw_input_json as any).description || JSON.stringify(job.raw_input_json) }}
          </div>
        </div>

        <div
          v-if="isLowConfidence && job.status === 'completed'"
          data-testid="low-confidence-gate"
          class="mt-3 p-2.5 rounded-lg bg-amber-50 border border-amber-200 text-[11px] text-amber-800 flex items-start gap-2"
        >
          <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5 text-amber-600" />
          <span>Confidence di bawah 85%: ditahan otomatis di Review Queue hingga disetujui akuntan.</span>
        </div>
      </div>

      <!-- Right: Extracted Structured Accounting Fields & Approval Controls -->
      <div class="lg:col-span-7 flex flex-col justify-between">
        <div>
          <div class="flex flex-wrap items-baseline justify-between gap-2 pb-3 border-b border-slate-100">
            <div>
              <p class="text-xs text-slate-500 font-medium">Vendor / Deskripsi</p>
              <h3 class="text-sm font-bold text-slate-900">
                {{ extracted.vendor_name || extracted.memo || extracted.description || job.input_ref }}
              </h3>
            </div>
            <div class="text-right">
              <p class="text-xs text-slate-500 font-medium">Total Tervalidasi</p>
              <p class="text-base font-bold text-slate-900 font-mono tabular-nums">
                {{ formatIdr(totalAmount) }}
              </p>
            </div>
          </div>

          <div v-if="Array.isArray(extracted.lines)" class="mt-3 space-y-1">
            <div
              v-for="(line, idx) in extracted.lines"
              :key="idx"
              class="flex items-center justify-between text-xs text-slate-700"
            >
              <span>{{ line.description }} (x{{ line.qty }})</span>
              <span class="font-mono tabular-nums">{{ formatIdr(line.amount) }}</span>
            </div>
            <div v-if="extracted.ppn_amount > 0" class="flex items-center justify-between text-xs text-slate-500 pt-1 border-t border-slate-100">
              <span>PPN Masukan</span>
              <span class="font-mono tabular-nums">{{ formatIdr(extracted.ppn_amount) }}</span>
            </div>
          </div>

          <div v-if="job.error_message" class="mt-3 p-3 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700">
            {{ job.error_message }}
          </div>

          <div v-if="job.status === 'completed'" class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="block text-[11px] font-semibold text-slate-600 mb-1">Akun Beban / Tujuan (COA)</label>
              <select
                v-model="selectedCoa"
                data-testid="ai-coa-select"
                class="w-full text-xs border border-slate-200 rounded-xl px-3 py-2 bg-white font-medium"
              >
                <option v-for="acc in accounts" :key="acc.id" :value="acc.code">
                  {{ acc.code }} - {{ acc.name }}
                </option>
              </select>
            </div>
            <div>
              <label class="block text-[11px] font-semibold text-slate-600 mb-1">Akun Lawan (Kas / Utang)</label>
              <select
                v-model="selectedPaymentCoa"
                data-testid="ai-payment-select"
                class="w-full text-xs border border-slate-200 rounded-xl px-3 py-2 bg-white font-medium"
              >
                <option v-for="acc in accounts" :key="acc.id" :value="acc.code">
                  {{ acc.code }} - {{ acc.name }}
                </option>
              </select>
            </div>
          </div>
        </div>

        <div class="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between">
          <span class="text-xs font-semibold text-slate-500">
            Status: <strong class="text-slate-800 uppercase">{{ job.status }}</strong>
          </span>

          <div v-if="job.status === 'completed'" class="flex items-center gap-2">
            <button
              type="button"
              data-testid="ai-reject-btn"
              :disabled="busy"
              class="inline-flex items-center gap-1 px-3 py-2 rounded-xl text-xs font-semibold border border-slate-200 text-slate-600 hover:bg-slate-50"
              @click="emit('reject', job.id)"
            >
              <X class="w-3.5 h-3.5" />
              Tolak
            </button>
            <button
              type="button"
              data-testid="ai-approve-btn"
              :disabled="busy"
              class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark disabled:opacity-50"
              @click="
                emit('approve', {
                  id: job.id,
                  suggested_coa_code: selectedCoa,
                  payment_account_code: selectedPaymentCoa,
                })
              "
            >
              <Check class="w-3.5 h-3.5" />
              Approve & Post Jurnal
            </button>
          </div>
        </div>
      </div>
    </div>
  </article>
</template>
