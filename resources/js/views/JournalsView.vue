<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { AlertCircle, BookOpen, CalendarClock, Play, Plus, RotateCcw, Trash2 } from 'lucide-vue-next'
import JournalBuilderDrawer from '@/components/JournalBuilderDrawer.vue'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import type { AccountItem, JournalEntryItem, RecurringJournalTemplateItem } from '@/types/ledger'
import { formatIdr } from '@/utils/format'
import { t } from '@/utils/i18n'

const journals = ref<JournalEntryItem[]>([])
const recurringTemplates = ref<RecurringJournalTemplateItem[]>([])
const accounts = ref<AccountItem[]>([])
const loading = ref(true)
const error = ref('')

const activeSection = ref<'entries' | 'recurring'>('entries')
const drawerOpen = ref(false)
const submitting = ref(false)
const submitError = ref('')

// Recurring template quick builder
const recName = ref('Sewa & Utilitas Bulanan')
const recFrequency = ref<'daily' | 'weekly' | 'monthly' | 'quarterly' | 'yearly'>('monthly')
const recNextDate = ref(new Date().toISOString().slice(0, 10))
const recMemo = ref('Beban rutin bulanan otomatis')
const recDebitAccountId = ref('')
const recCreditAccountId = ref('')
const recAmount = ref(1500000)
const recSaving = ref(false)
const runningTemplateId = ref<string | null>(null)

async function loadJournals(): Promise<void> {
  if (!sessionState.activeTenantId) return
  loading.value = true
  error.value = ''
  try {
    const [jRes, aRes, rRes] = await Promise.all([
      apiRequest<{ data: JournalEntryItem[] }>('/api/v1/journals'),
      apiRequest<{ data: AccountItem[] }>('/api/v1/accounts'),
      apiRequest<{ data: RecurringJournalTemplateItem[] }>('/api/v1/recurring-journals'),
    ])
    journals.value = jRes.data
    accounts.value = aRes.data
    recurringTemplates.value = rRes.data

    if (!recDebitAccountId.value && accounts.value.length > 0) {
      const exp = accounts.value.find((a) => a.type === 'expense') || accounts.value[0]
      const bank = accounts.value.find((a) => a.code === '1102') || accounts.value[1] || accounts.value[0]
      recDebitAccountId.value = exp?.id || ''
      recCreditAccountId.value = bank?.id || ''
    }
  } catch (e: any) {
    error.value = e?.message || 'Gagal memuat daftar jurnal.'
  } finally {
    loading.value = false
  }
}

async function handleCreateJournal(payload: any): Promise<void> {
  submitting.value = true
  submitError.value = ''
  try {
    await apiRequest('/api/v1/journals', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
    drawerOpen.value = false
    await loadJournals()
  } catch (e: any) {
    submitError.value = e?.message || 'Gagal memposting jurnal.'
  } finally {
    submitting.value = false
  }
}

async function handleReverse(entry: JournalEntryItem): Promise<void> {
  try {
    await apiRequest(`/api/v1/journals/${entry.id}/reverse`, {
      method: 'POST',
      body: JSON.stringify({
        reversal_date: new Date().toISOString().slice(0, 10),
        reason: `Koreksi jurnal ${entry.entry_no}`,
      }),
    })
    await loadJournals()
  } catch (e: any) {
    error.value = e?.message || 'Gagal melakukan reversal jurnal.'
  }
}

async function handleCreateRecurring(): Promise<void> {
  if (!recDebitAccountId.value || !recCreditAccountId.value || recAmount.value <= 0) return
  recSaving.value = true
  error.value = ''
  try {
    const amountInt = Math.trunc(Number(recAmount.value))
    await apiRequest('/api/v1/recurring-journals', {
      method: 'POST',
      body: JSON.stringify({
        name: recName.value.trim(),
        frequency: recFrequency.value,
        next_run_date: recNextDate.value,
        memo: recMemo.value.trim() || null,
        lines: [
          { account_id: recDebitAccountId.value, debit: amountInt, credit: 0, description: recName.value.trim() },
          { account_id: recCreditAccountId.value, debit: 0, credit: amountInt, description: recName.value.trim() },
        ],
      }),
    })
    await loadJournals()
  } catch (e: any) {
    error.value = e?.message || 'Gagal membuat template jurnal berulang.'
  } finally {
    recSaving.value = false
  }
}

async function handleRunRecurring(template: RecurringJournalTemplateItem): Promise<void> {
  runningTemplateId.value = template.id
  error.value = ''
  try {
    await apiRequest(`/api/v1/recurring-journals/${template.id}/run`, {
      method: 'POST',
    })
    await loadJournals()
    activeSection.value = 'entries'
  } catch (e: any) {
    error.value = e?.message || 'Gagal menjalankan template jurnal berulang.'
  } finally {
    runningTemplateId.value = null
  }
}

async function handleDeleteRecurring(id: string): Promise<void> {
  error.value = ''
  try {
    await apiRequest(`/api/v1/recurring-journals/${id}`, {
      method: 'DELETE',
    })
    await loadJournals()
  } catch (e: any) {
    error.value = e?.message || 'Gagal menghapus template.'
  }
}

function templateTotal(tpl: RecurringJournalTemplateItem): number {
  return (tpl.lines_json || []).reduce((sum, line) => sum + Number(line.debit || 0), 0)
}

onMounted(loadJournals)
watch(() => sessionState.versionCounter, loadJournals)
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-bold text-slate-900">{{ t('journalsTitle') }}</h1>
        <p class="text-xs text-slate-500 mt-0.5">
          {{ t('journalsSubtitle') }}
        </p>
      </div>

      <div class="flex items-center gap-2">
        <div class="inline-flex rounded-xl border border-slate-200 bg-white p-1 text-xs font-semibold">
          <button
            type="button"
            class="px-3 py-1.5 rounded-lg transition-colors"
            :class="activeSection === 'entries' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-50'"
            @click="activeSection = 'entries'"
          >
            Posted ({{ journals.length }})
          </button>
          <button
            type="button"
            data-testid="recurring-tab-btn"
            class="px-3 py-1.5 rounded-lg transition-colors inline-flex items-center gap-1"
            :class="activeSection === 'recurring' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-50'"
            @click="activeSection = 'recurring'"
          >
            <CalendarClock class="w-3.5 h-3.5" />
            {{ t('recurringTabBtn') }} ({{ recurringTemplates.length }})
          </button>
        </div>

        <button
          type="button"
          class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark"
          @click="drawerOpen = true"
        >
          <Plus class="w-3.5 h-3.5" />
          {{ t('manualJournalBtn') }}
        </button>
      </div>
    </header>

    <div v-if="error" class="p-4 rounded-2xl bg-red-50 border border-red-200 flex items-center justify-between">
      <span class="text-xs text-red-700 font-medium flex items-center gap-2">
        <AlertCircle class="w-4 h-4" /> {{ error }}
      </span>
      <button type="button" class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-white border border-red-200 text-red-700" @click="loadJournals">
        Muat Ulang
      </button>
    </div>

    <div v-if="loading" class="space-y-3">
      <div v-for="n in 3" :key="n" class="h-28 rounded-2xl bg-white border border-slate-200 animate-pulse" />
    </div>

    <!-- Recurring Journal Templates Section -->
    <template v-else-if="activeSection === 'recurring'">
      <section class="bg-white border border-slate-200 rounded-2xl p-5 space-y-4">
        <div>
          <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
            <CalendarClock class="w-4 h-4 text-brand" />
            Jadwal Jurnal Berulang (Recurring Double-Entry Templates)
          </h2>
          <p class="text-xs text-slate-500 mt-0.5">
            Otomatis memeriksa periode fiskal terbuka sebelum memposting jurnal seimbang via scheduler atau tombol Run Now.
          </p>
        </div>

        <form
          class="grid grid-cols-1 sm:grid-cols-6 gap-2.5 pt-2 border-t border-slate-100"
          @submit.prevent="handleCreateRecurring"
        >
          <input
            v-model="recName"
            type="text"
            required
            placeholder="Nama jadwal (mis. Sewa Ruko)"
            class="sm:col-span-2 text-xs border border-slate-200 rounded-xl px-3 py-2"
          />
          <select v-model="recFrequency" class="text-xs border border-slate-200 rounded-xl px-2.5 py-2 bg-white">
            <option value="daily">Daily</option>
            <option value="weekly">Weekly</option>
            <option value="monthly">Monthly</option>
            <option value="quarterly">Quarterly</option>
            <option value="yearly">Yearly</option>
          </select>
          <input
            v-model="recNextDate"
            type="date"
            required
            class="text-xs font-mono border border-slate-200 rounded-xl px-3 py-2"
          />
          <input
            v-model.number="recAmount"
            type="number"
            min="1"
            step="1"
            required
            placeholder="Nominal Integer"
            class="text-xs font-mono border border-slate-200 rounded-xl px-3 py-2"
          />
          <button
            type="submit"
            :disabled="recSaving"
            class="px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark disabled:opacity-50"
          >
            {{ recSaving ? 'Menyimpan...' : 'Simpan Jadwal' }}
          </button>

          <select v-model="recDebitAccountId" class="sm:col-span-2 text-xs border border-slate-200 rounded-xl px-2.5 py-2 bg-white">
            <option v-for="a in accounts" :key="a.id" :value="a.id">Debit: {{ a.code }} - {{ a.name }}</option>
          </select>
          <select v-model="recCreditAccountId" class="sm:col-span-2 text-xs border border-slate-200 rounded-xl px-2.5 py-2 bg-white">
            <option v-for="a in accounts" :key="a.id" :value="a.id">Kredit: {{ a.code }} - {{ a.name }}</option>
          </select>
          <input
            v-model="recMemo"
            type="text"
            placeholder="Memo jurnal otomatis"
            class="sm:col-span-2 text-xs border border-slate-200 rounded-xl px-3 py-2"
          />
        </form>

        <div v-if="recurringTemplates.length === 0" class="py-8 text-center text-xs text-slate-500">
          Belum ada template jurnal berulang. Tambahkan jadwal akrual atau biaya rutin di atas.
        </div>

        <div v-else class="divide-y divide-slate-100">
          <div
            v-for="tpl in recurringTemplates"
            :key="tpl.id"
            class="py-3.5 flex flex-wrap items-center justify-between gap-3 text-xs"
          >
            <div>
              <div class="flex items-center gap-2">
                <span class="font-bold text-slate-900">{{ tpl.name }}</span>
                <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 font-semibold uppercase text-[10px]">
                  {{ tpl.frequency }}
                </span>
                <span class="font-mono text-slate-500">Next: {{ String(tpl.next_run_date).slice(0, 10) }}</span>
              </div>
              <p class="text-[11px] text-slate-500 mt-0.5">
                {{ tpl.memo || 'Balanced double-entry template' }}
              </p>
            </div>

            <div class="flex items-center gap-2.5">
              <span class="font-mono font-bold tabular-nums text-slate-900">
                {{ formatIdr(templateTotal(tpl)) }}
              </span>
              <button
                type="button"
                :disabled="runningTemplateId === tpl.id"
                class="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl text-xs font-semibold bg-emerald-600 text-white hover:bg-emerald-700 disabled:opacity-50"
                @click="handleRunRecurring(tpl)"
              >
                <Play class="w-3 h-3" />
                {{ runningTemplateId === tpl.id ? 'Posting...' : 'Run Now' }}
              </button>
              <button
                type="button"
                class="p-1.5 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50"
                @click="handleDeleteRecurring(tpl.id)"
              >
                <Trash2 class="w-3.5 h-3.5" />
              </button>
            </div>
          </div>
        </div>
      </section>
    </template>

    <!-- Posted Immutable Journals Section -->
    <template v-else>
      <div v-if="journals.length === 0" class="bg-white border border-slate-200 rounded-2xl py-12 text-center">
        <BookOpen class="w-8 h-8 text-slate-400 mx-auto mb-2" />
        <p class="text-sm font-semibold text-slate-800">Belum ada jurnal umum tercatat</p>
        <button
          type="button"
          class="mt-3 px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white"
          @click="drawerOpen = true"
        >
          Posting Jurnal Pertama
        </button>
      </div>

      <div v-else class="space-y-4">
        <article
          v-for="entry in journals"
          :key="entry.id"
          class="bg-white border border-slate-200 rounded-2xl p-5"
        >
          <div class="flex flex-wrap items-center justify-between gap-3 pb-3 border-b border-slate-100">
            <div class="flex flex-wrap items-center gap-2.5">
              <span class="text-sm font-bold font-mono text-slate-900">{{ entry.entry_no }}</span>
              <span class="text-xs font-mono text-slate-500">{{ entry.entry_date }}</span>
              <span class="text-[11px] px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 font-semibold uppercase">
                {{ entry.source_type }}
              </span>
              <span
                class="text-[11px] px-2.5 py-0.5 rounded-full font-semibold border uppercase"
                :class="
                  entry.status === 'posted'
                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    : 'bg-slate-100 text-slate-600 border-slate-200'
                "
              >
                {{ entry.status }}
              </span>
            </div>

            <button
              v-if="entry.status === 'posted' && entry.source_type !== 'reversal'"
              type="button"
              class="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl text-xs font-semibold border border-slate-200 text-slate-700 hover:bg-slate-50"
              @click="handleReverse(entry)"
            >
              <RotateCcw class="w-3.5 h-3.5" />
              Reverse Jurnal
            </button>
          </div>

          <p v-if="entry.memo" class="mt-2.5 text-xs text-slate-600 font-medium">{{ entry.memo }}</p>

          <div class="mt-3 overflow-x-auto">
            <table class="w-full text-left text-xs">
              <thead>
                <tr class="text-[11px] uppercase text-slate-400 border-b border-slate-100">
                  <th class="py-1.5">Kode & Akun</th>
                  <th class="py-1.5">Deskripsi</th>
                  <th class="py-1.5 text-right w-36">Debit</th>
                  <th class="py-1.5 text-right w-36">Kredit</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-50">
                <tr v-for="line in entry.lines" :key="line.id">
                  <td class="py-2 font-medium text-slate-800">
                    <span class="font-mono text-slate-500 mr-2">{{ line.account_code }}</span>
                    {{ line.account_name }}
                  </td>
                  <td class="py-2 text-slate-500">{{ line.description || '-' }}</td>
                  <td class="py-2 text-right font-mono tabular-nums text-slate-900">
                    {{ line.debit > 0 ? formatIdr(line.debit) : '-' }}
                  </td>
                  <td class="py-2 text-right font-mono tabular-nums text-slate-900">
                    {{ line.credit > 0 ? formatIdr(line.credit) : '-' }}
                  </td>
                </tr>
              </tbody>
              <tfoot>
                <tr class="border-t border-slate-200 font-bold text-slate-900">
                  <td colspan="2" class="pt-2">Total Seimbang</td>
                  <td class="pt-2 text-right font-mono tabular-nums">{{ formatIdr(entry.total_debit) }}</td>
                  <td class="pt-2 text-right font-mono tabular-nums">{{ formatIdr(entry.total_credit) }}</td>
                </tr>
              </tfoot>
            </table>
          </div>
        </article>
      </div>
    </template>

    <JournalBuilderDrawer
      :open="drawerOpen"
      :accounts="accounts"
      :submitting="submitting"
      :error="submitError"
      @close="drawerOpen = false"
      @submit="handleCreateJournal"
    />
  </div>
</template>
