<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { AlertCircle, Layers, Plus } from 'lucide-vue-next'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import type { AccountItem } from '@/types/ledger'
import { formatIdr } from '@/utils/format'

const router = useRouter()
const accounts = ref<AccountItem[]>([])
const loading = ref(true)
const error = ref('')

const code = ref('')
const name = ref('')
const type = ref<AccountItem['type']>('expense')
const creating = ref(false)

async function loadAccounts(): Promise<void> {
  if (!sessionState.activeTenantId) return
  loading.value = true
  error.value = ''
  try {
    const res = await apiRequest<{ data: AccountItem[] }>('/api/v1/accounts')
    accounts.value = res.data
  } catch (e: any) {
    error.value = e?.message || 'Gagal memuat bagan akun (COA).'
  } finally {
    loading.value = false
  }
}

async function handleAddAccount(): Promise<void> {
  if (!code.value.trim() || !name.value.trim()) return
  creating.value = true
  error.value = ''
  try {
    await apiRequest('/api/v1/accounts', {
      method: 'POST',
      body: JSON.stringify({
        code: code.value.trim(),
        name: name.value.trim(),
        type: type.value,
      }),
    })
    code.value = ''
    name.value = ''
    await loadAccounts()
  } catch (e: any) {
    error.value = e?.message || 'Gagal menambahkan akun COA.'
  } finally {
    creating.value = false
  }
}

onMounted(loadAccounts)
watch(() => sessionState.versionCounter, loadAccounts)
</script>

<template>
  <div class="space-y-6">
    <header>
      <h1 class="text-xl font-bold text-slate-900">Bagan Akun (Chart of Accounts PSAK / UMKM)</h1>
      <p class="text-xs text-slate-500 mt-0.5">
        Struktur akun standar 1xxx Aset hingga 6xxx Beban Operasional. Klik baris akun untuk membuka Buku Besar.
      </p>
    </header>

    <form
      class="bg-white border border-slate-200 rounded-2xl p-5 grid grid-cols-1 sm:grid-cols-5 gap-3"
      @submit.prevent="handleAddAccount"
    >
      <input
        v-model="code"
        type="text"
        required
        placeholder="Kode (mis. 6107)"
        class="text-xs font-mono border border-slate-200 rounded-xl px-3 py-2"
      />
      <input
        v-model="name"
        type="text"
        required
        placeholder="Nama Akun Baru"
        class="sm:col-span-2 text-xs border border-slate-200 rounded-xl px-3 py-2"
      />
      <select v-model="type" class="text-xs border border-slate-200 rounded-xl px-3 py-2 bg-white">
        <option value="asset">1xxx - Asset</option>
        <option value="liability">2xxx - Liability</option>
        <option value="equity">3xxx - Equity</option>
        <option value="revenue">4xxx - Revenue</option>
        <option value="cogs">5xxx - COGS (HPP)</option>
        <option value="expense">6xxx - Expense</option>
      </select>
      <button
        type="submit"
        :disabled="creating"
        class="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark"
      >
        <Plus class="w-3.5 h-3.5" />
        Tambah Akun
      </button>
    </form>

    <div v-if="loading" class="space-y-2.5">
      <div v-for="n in 5" :key="n" class="h-12 rounded-xl bg-white border border-slate-200 animate-pulse" />
    </div>

    <div v-else-if="error" class="p-4 rounded-2xl bg-red-50 border border-red-200 flex items-center justify-between">
      <span class="text-xs text-red-700 font-medium flex items-center gap-2">
        <AlertCircle class="w-4 h-4" /> {{ error }}
      </span>
      <button type="button" class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-white border border-red-200 text-red-700" @click="loadAccounts">
        Coba Lagi
      </button>
    </div>

    <div v-else-if="accounts.length === 0" class="bg-white border border-slate-200 rounded-2xl py-12 text-center">
      <Layers class="w-8 h-8 text-slate-400 mx-auto mb-2" />
      <p class="text-sm font-semibold text-slate-800">Belum ada akun COA</p>
    </div>

    <div v-else class="bg-white border border-slate-200 rounded-2xl overflow-x-auto">
      <table class="w-full text-left text-xs">
        <thead>
          <tr class="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
            <th class="py-3 px-4">Kode</th>
            <th class="py-3 px-4">Nama Akun</th>
            <th class="py-3 px-4">Tipe</th>
            <th class="py-3 px-4">Saldo Normal</th>
            <th class="py-3 px-4 text-right">Mutasi Debit</th>
            <th class="py-3 px-4 text-right">Mutasi Kredit</th>
            <th class="py-3 px-4 text-right">Saldo Akhir</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr
            v-for="acc in accounts"
            :key="acc.id"
            class="hover:bg-slate-50 cursor-pointer"
            @click="router.push({ path: '/reports', query: { tab: 'gl', account_id: acc.id } })"
          >
            <td class="py-2.5 px-4 font-mono font-bold text-slate-900">{{ acc.code }}</td>
            <td class="py-2.5 px-4 font-medium text-slate-800">{{ acc.name }}</td>
            <td class="py-2.5 px-4 uppercase text-[11px] font-semibold text-slate-500">{{ acc.type }}</td>
            <td class="py-2.5 px-4 uppercase text-[11px] text-slate-500">{{ acc.normal_balance }}</td>
            <td class="py-2.5 px-4 text-right font-mono tabular-nums text-slate-600">{{ formatIdr(acc.total_debit) }}</td>
            <td class="py-2.5 px-4 text-right font-mono tabular-nums text-slate-600">{{ formatIdr(acc.total_credit) }}</td>
            <td class="py-2.5 px-4 text-right font-mono font-bold tabular-nums text-slate-900">{{ formatIdr(acc.balance) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
