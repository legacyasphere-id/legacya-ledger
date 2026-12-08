<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { CheckCircle2, Plus, Trash2, X } from 'lucide-vue-next'
import type { AccountItem } from '@/types/ledger'
import { formatIdr } from '@/utils/format'

const props = defineProps<{
  open: boolean
  accounts: AccountItem[]
  submitting?: boolean
  error?: string
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'submit', payload: {
    entry_date: string
    memo: string
    lines: Array<{ account_id: string; description: string; debit: number; credit: number }>
  }): void
}>()

interface DraftLine {
  account_id: string
  description: string
  debit: number
  credit: number
}

const entryDate = ref(new Date().toISOString().slice(0, 10))
const memo = ref('')
const lines = ref<DraftLine[]>([
  { account_id: '', description: '', debit: 0, credit: 0 },
  { account_id: '', description: '', debit: 0, credit: 0 },
])

watch(
  () => props.open,
  (isOpen) => {
    if (isOpen && props.accounts.length >= 2 && !lines.value[0].account_id) {
      lines.value[0].account_id = props.accounts[0].id
      lines.value[1].account_id = props.accounts[1].id
    }
  },
  { immediate: true },
)

const totalDebit = computed(() =>
  lines.value.reduce((acc, l) => acc + Math.max(0, Math.trunc(Number(l.debit) || 0)), 0),
)
const totalCredit = computed(() =>
  lines.value.reduce((acc, l) => acc + Math.max(0, Math.trunc(Number(l.credit) || 0)), 0),
)
const difference = computed(() => totalDebit.value - totalCredit.value)

const everyLineValid = computed(() =>
  lines.value.length >= 2 &&
  lines.value.every((l) => {
    const d = Math.trunc(Number(l.debit) || 0)
    const c = Math.trunc(Number(l.credit) || 0)
    return Boolean(l.account_id) && d >= 0 && c >= 0 && ((d > 0 && c === 0) || (c > 0 && d === 0))
  }),
)

const canPost = computed(() =>
  everyLineValid.value && totalDebit.value > 0 && totalDebit.value === totalCredit.value && !props.submitting,
)

function addLine(): void {
  lines.value.push({
    account_id: props.accounts[0]?.id || '',
    description: '',
    debit: 0,
    credit: 0,
  })
}

function removeLine(index: number): void {
  if (lines.value.length > 2) {
    lines.value.splice(index, 1)
  }
}

function onDebitInput(index: number, value: string): void {
  const num = Math.max(0, Math.trunc(Number(value) || 0))
  lines.value[index].debit = num
  if (num > 0) lines.value[index].credit = 0
}

function onCreditInput(index: number, value: string): void {
  const num = Math.max(0, Math.trunc(Number(value) || 0))
  lines.value[index].credit = num
  if (num > 0) lines.value[index].debit = 0
}

function submitJournal(): void {
  if (!canPost.value) return
  emit('submit', {
    entry_date: entryDate.value,
    memo: memo.value.trim(),
    lines: lines.value.map((l) => ({
      account_id: l.account_id,
      description: l.description.trim(),
      debit: Math.trunc(Number(l.debit) || 0),
      credit: Math.trunc(Number(l.credit) || 0),
    })),
  })
}
</script>

<template>
  <div v-if="open" class="fixed inset-0 z-50 bg-slate-900/40 flex justify-end">
    <div class="bg-white w-full max-w-3xl h-full flex flex-col shadow-2xl border-l border-slate-200">
      <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
        <div>
          <h2 class="text-base font-bold text-slate-900">Buat Jurnal Umum Baru (Double-Entry)</h2>
          <p class="text-xs text-slate-500">
            Wajib seimbang dalam Rupiah penuh (SUM Debit === SUM Kredit) sebelum dapat diposting.
          </p>
        </div>
        <button
          type="button"
          class="p-2 rounded-xl text-slate-500 hover:bg-slate-100"
          @click="emit('close')"
        >
          <X class="w-4 h-4" />
        </button>
      </div>

      <div class="p-6 flex-1 overflow-y-auto space-y-5">
        <div v-if="error" class="p-3.5 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700 font-medium">
          {{ error }}
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Tanggal Jurnal</label>
            <input
              v-model="entryDate"
              type="date"
              required
              class="w-full text-xs border border-slate-200 rounded-xl px-3 py-2"
            />
          </div>
          <div class="sm:col-span-2">
            <label class="block text-xs font-semibold text-slate-700 mb-1">Memo / Keterangan Transaksi</label>
            <input
              v-model="memo"
              data-testid="journal-memo-input"
              type="text"
              placeholder="Contoh: Penyesuaian beban sewa bulanan"
              class="w-full text-xs border border-slate-200 rounded-xl px-3 py-2"
            />
          </div>
        </div>

        <div class="border border-slate-200 rounded-2xl overflow-hidden">
          <table class="w-full text-left border-collapse">
            <thead>
              <tr class="bg-slate-50 border-b border-slate-200 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                <th class="py-2.5 px-3">Akun COA</th>
                <th class="py-2.5 px-3">Deskripsi Baris</th>
                <th class="py-2.5 px-3 text-right w-36">Debit (IDR)</th>
                <th class="py-2.5 px-3 text-right w-36">Kredit (IDR)</th>
                <th class="py-2.5 px-2 w-10" />
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 text-xs">
              <tr v-for="(line, idx) in lines" :key="idx">
                <td class="p-2.5">
                  <select
                    v-model="line.account_id"
                    :data-testid="`line-account-${idx}`"
                    class="w-full text-xs border border-slate-200 rounded-lg px-2.5 py-1.5 bg-white"
                  >
                    <option value="" disabled>Pilih Akun...</option>
                    <option v-for="acc in accounts" :key="acc.id" :value="acc.id">
                      {{ acc.code }} - {{ acc.name }}
                    </option>
                  </select>
                </td>
                <td class="p-2.5">
                  <input
                    v-model="line.description"
                    type="text"
                    placeholder="Catatan baris"
                    class="w-full text-xs border border-slate-200 rounded-lg px-2.5 py-1.5"
                  />
                </td>
                <td class="p-2.5">
                  <input
                    :value="line.debit"
                    :data-testid="`line-debit-${idx}`"
                    type="number"
                    min="0"
                    step="1"
                    class="w-full text-xs text-right font-mono tabular-nums border border-slate-200 rounded-lg px-2.5 py-1.5"
                    @input="onDebitInput(idx, ($event.target as HTMLInputElement).value)"
                  />
                </td>
                <td class="p-2.5">
                  <input
                    :value="line.credit"
                    :data-testid="`line-credit-${idx}`"
                    type="number"
                    min="0"
                    step="1"
                    class="w-full text-xs text-right font-mono tabular-nums border border-slate-200 rounded-lg px-2.5 py-1.5"
                    @input="onCreditInput(idx, ($event.target as HTMLInputElement).value)"
                  />
                </td>
                <td class="p-2 text-center">
                  <button
                    type="button"
                    :disabled="lines.length <= 2"
                    class="p-1.5 text-slate-400 hover:text-red-600 disabled:opacity-30"
                    @click="removeLine(idx)"
                  >
                    <Trash2 class="w-3.5 h-3.5" />
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <button
          type="button"
          class="inline-flex items-center gap-1.5 text-xs font-semibold text-brand hover:text-brand-dark"
          @click="addLine"
        >
          <Plus class="w-3.5 h-3.5" />
          Tambah Baris Jurnal
        </button>
      </div>

      <!-- Live Double-Entry Balance Verification Footer -->
      <div class="px-6 py-4 border-t border-slate-200 bg-slate-50 flex flex-wrap items-center justify-between gap-4">
        <div class="flex flex-wrap items-center gap-5 text-xs">
          <div>
            <span class="text-slate-500">Total Debit:</span>
            <strong data-testid="total-debit" class="ml-1.5 font-mono tabular-nums text-slate-900">
              {{ formatIdr(totalDebit) }}
            </strong>
          </div>
          <div>
            <span class="text-slate-500">Total Kredit:</span>
            <strong data-testid="total-credit" class="ml-1.5 font-mono tabular-nums text-slate-900">
              {{ formatIdr(totalCredit) }}
            </strong>
          </div>
          <span
            data-testid="balance-pill"
            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full font-semibold border tabular-nums"
            :class="
              totalDebit > 0 && difference === 0
                ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                : 'bg-amber-50 text-amber-700 border-amber-200'
            "
          >
            <CheckCircle2 v-if="totalDebit > 0 && difference === 0" class="w-3.5 h-3.5" />
            {{
              totalDebit > 0 && difference === 0
                ? 'Balanced (Rp 0)'
                : `Selisih: ${formatIdr(Math.abs(difference))}`
            }}
          </span>
        </div>

        <div class="flex items-center gap-2">
          <button
            type="button"
            class="px-4 py-2 rounded-xl text-xs font-semibold text-slate-600 hover:bg-slate-200/60"
            @click="emit('close')"
          >
            Batal
          </button>
          <button
            type="button"
            data-testid="post-journal-btn"
            :disabled="!canPost"
            class="px-5 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark disabled:opacity-40 disabled:cursor-not-allowed"
            @click="submitJournal"
          >
            {{ submitting ? 'Memposting...' : 'Posting Jurnal' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
