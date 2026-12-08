<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { AlertCircle, BookOpen, Plus, RotateCcw } from 'lucide-vue-next'
import JournalBuilderDrawer from '@/components/JournalBuilderDrawer.vue'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import type { AccountItem, JournalEntryItem } from '@/types/ledger'
import { formatIdr } from '@/utils/format'

const journals = ref<JournalEntryItem[]>([])
const accounts = ref<AccountItem[]>([])
const loading = ref(true)
const error = ref('')

const drawerOpen = ref(false)
const submitting = ref(false)
const submitError = ref('')

async function loadJournals(): Promise<void> {
  if (!sessionState.activeTenantId) return
  loading.value = true
  error.value = ''
  try {
    const [jRes, aRes] = await Promise.all([
      apiRequest<{ data: JournalEntryItem[] }>('/api/v1/journals'),
      apiRequest<{ data: AccountItem[] }>('/api/v1/accounts'),
    ])
    journals.value = jRes.data
    accounts.value = aRes.data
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

onMounted(loadJournals)
watch(() => sessionState.versionCounter, loadJournals)
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-bold text-slate-900">Jurnal Umum (Immutable Double-Entry)</h1>
        <p class="text-xs text-slate-500 mt-0.5">
          Jurnal yang telah diposting tidak dapat diubah atau dihapus. Koreksi wajib melalui jurnal pembalik (reversal).
        </p>
      </div>

      <button
        type="button"
        class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark"
        @click="drawerOpen = true"
      >
        <Plus class="w-3.5 h-3.5" />
        Buat Jurnal Manual
      </button>
    </header>

    <div v-if="loading" class="space-y-3">
      <div v-for="n in 3" :key="n" class="h-28 rounded-2xl bg-white border border-slate-200 animate-pulse" />
    </div>

    <div v-else-if="error" class="p-4 rounded-2xl bg-red-50 border border-red-200 flex items-center justify-between">
      <span class="text-xs text-red-700 font-medium flex items-center gap-2">
        <AlertCircle class="w-4 h-4" /> {{ error }}
      </span>
      <button type="button" class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-white border border-red-200 text-red-700" @click="loadJournals">
        Muat Ulang
      </button>
    </div>

    <div v-else-if="journals.length === 0" class="bg-white border border-slate-200 rounded-2xl py-12 text-center">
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
