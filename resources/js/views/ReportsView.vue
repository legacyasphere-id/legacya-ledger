<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { Download, FileText } from 'lucide-vue-next'
import FinancialStatementTable from '@/components/FinancialStatementTable.vue'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import type { AccountItem, StatementSection } from '@/types/ledger'
import { formatIdr } from '@/utils/format'
import { t } from '@/utils/i18n'

const route = useRoute()

const activeTab = ref<'pl' | 'bs' | 'tb' | 'cf' | 'gl'>((route.query.tab as any) || 'bs')
const fromDate = ref(new Date(new Date().getFullYear(), new Date().getMonth(), 1).toISOString().slice(0, 10))
const toDate = ref(new Date().toISOString().slice(0, 10))
const selectedAccountId = ref<string>((route.query.account_id as string) || '')

const accounts = ref<AccountItem[]>([])
const plData = ref<any>(null)
const bsData = ref<any>(null)
const tbData = ref<any>(null)
const cfData = ref<any>(null)
const glData = ref<any>(null)

const loading = ref(true)
const exporting = ref<'csv' | 'pdf' | null>(null)
const error = ref('')

const activeTenant = computed(() =>
  sessionState.tenants.find((tn) => tn.id === sessionState.activeTenantId) || null,
)

const isIfrs = computed(() => activeTenant.value?.accounting_standard === 'ifrs')

const reportSlugMap: Record<'pl' | 'bs' | 'tb' | 'cf' | 'gl', string> = {
  pl: 'profit-loss',
  bs: 'balance-sheet',
  tb: 'trial-balance',
  cf: 'cash-flow',
  gl: 'general-ledger',
}

async function loadReport(): Promise<void> {
  if (!sessionState.activeTenantId) return
  loading.value = true
  error.value = ''
  try {
    if (accounts.value.length === 0) {
      const accRes = await apiRequest<{ data: AccountItem[] }>('/api/v1/accounts')
      accounts.value = accRes.data
      if (!selectedAccountId.value && accounts.value[0]) {
        selectedAccountId.value = accounts.value[0].id
      }
    }

    if (activeTab.value === 'pl') {
      const res = await apiRequest<{ data: any }>(`/api/v1/reports/profit-loss?from=${fromDate.value}&to=${toDate.value}`)
      plData.value = res.data
    } else if (activeTab.value === 'bs') {
      const res = await apiRequest<{ data: any }>(`/api/v1/reports/balance-sheet?as_of=${toDate.value}`)
      bsData.value = res.data
    } else if (activeTab.value === 'tb') {
      const res = await apiRequest<{ data: any }>(`/api/v1/reports/trial-balance?as_of=${toDate.value}`)
      tbData.value = res.data
    } else if (activeTab.value === 'cf') {
      const res = await apiRequest<{ data: any }>(`/api/v1/reports/cash-flow?from=${fromDate.value}&to=${toDate.value}`)
      cfData.value = res.data
    } else if (activeTab.value === 'gl' && selectedAccountId.value) {
      const res = await apiRequest<{ data: any }>(
        `/api/v1/reports/general-ledger?account_id=${selectedAccountId.value}&from=${fromDate.value}&to=${toDate.value}`,
      )
      glData.value = res.data
    }
  } catch (e: any) {
    error.value = e?.message || 'Gagal memuat laporan keuangan.'
  } finally {
    loading.value = false
  }
}

async function handleExport(format: 'csv' | 'pdf'): Promise<void> {
  if (!sessionState.activeTenantId || exporting.value) return
  exporting.value = format
  error.value = ''
  try {
    const slug = reportSlugMap[activeTab.value]
    const params = new URLSearchParams({
      format,
      from: fromDate.value,
      to: toDate.value,
      as_of: toDate.value,
    })
    if (activeTab.value === 'gl' && selectedAccountId.value) {
      params.set('account_id', selectedAccountId.value)
    }

    const headers: Record<string, string> = {}
    if (sessionState.token) {
      headers.Authorization = `Bearer ${sessionState.token}`
    }
    if (sessionState.activeTenantId) {
      headers['X-Tenant-Id'] = sessionState.activeTenantId
    }

    const resp = await fetch(`/api/v1/reports/${slug}/export?${params.toString()}`, { headers })
    if (!resp.ok) {
      const errJson = await resp.json().catch(() => ({}))
      throw new Error(errJson?.message || `Ekspor gagal (HTTP ${resp.status})`)
    }

    const blob = await resp.blob()
    const disposition = resp.headers.get('Content-Disposition') || ''
    const match = disposition.match(/filename="?([^"]+)"?/)
    const filename = match?.[1] || `legacya-${slug}-${toDate.value}.${format}`

    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  } catch (e: any) {
    error.value = e?.message || 'Gagal mengekspor laporan.'
  } finally {
    exporting.value = null
  }
}

function drillDownToGl(accountId: string): void {
  selectedAccountId.value = accountId
  activeTab.value = 'gl'
}

const plSections = computed<StatementSection[]>(() => {
  if (!plData.value) return []
  return [
    {
      title: isIfrs.value ? '4xxx - Operating Revenue' : '4xxx - Pendapatan Usaha',
      rows: plData.value.revenue.accounts,
      totalLabel: isIfrs.value ? 'Total Revenue' : 'Total Pendapatan',
      totalAmount: plData.value.total_revenue,
    },
    {
      title: isIfrs.value ? '5xxx - Cost of Goods Sold (COGS)' : '5xxx - Harga Pokok Penjualan (HPP)',
      rows: plData.value.cogs.accounts,
      totalLabel: isIfrs.value ? 'Total COGS' : 'Total HPP',
      totalAmount: plData.value.total_cogs,
    },
    {
      title: isIfrs.value ? '6xxx - Operating Expenses' : '6xxx - Beban Operasional',
      rows: plData.value.expenses.accounts,
      totalLabel: isIfrs.value ? 'Total Operating Expenses' : 'Total Beban Operasional',
      totalAmount: plData.value.total_expenses,
    },
  ]
})

const bsSections = computed<StatementSection[]>(() => {
  if (!bsData.value) return []
  const equityRows = [
    ...bsData.value.equity.accounts,
    {
      name: isIfrs.value ? 'Current Period Earnings' : 'Laba / (Rugi) Periode Berjalan',
      amount: bsData.value.equity.current_earnings,
    },
  ]
  return [
    {
      title: isIfrs.value ? '1xxx - Assets' : '1xxx - Aset (Aktiva)',
      rows: bsData.value.assets.accounts,
      totalLabel: isIfrs.value ? 'Total Assets' : 'Total Aset',
      totalAmount: bsData.value.total_assets,
    },
    {
      title: isIfrs.value ? '2xxx - Liabilities' : '2xxx - Kewajiban (Liabilitas)',
      rows: bsData.value.liabilities.accounts,
      totalLabel: isIfrs.value ? 'Total Liabilities' : 'Total Kewajiban',
      totalAmount: bsData.value.total_liabilities,
    },
    {
      title: isIfrs.value ? '3xxx - Equity' : '3xxx - Ekuitas',
      rows: equityRows,
      totalLabel: isIfrs.value ? 'Total Equity' : 'Total Ekuitas',
      totalAmount: bsData.value.total_equity,
    },
  ]
})

onMounted(loadReport)
watch([() => sessionState.versionCounter, activeTab, fromDate, toDate, selectedAccountId], loadReport)
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-bold text-slate-900">
          {{ isIfrs ? t('reportsTitleIfrs') : t('reportsTitlePsak') }}
        </h1>
        <p class="text-xs text-slate-500 mt-0.5">
          {{ t('reportsSubtitle') }}
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <input v-model="fromDate" type="date" class="text-xs font-mono border border-slate-200 rounded-xl px-3 py-1.5 bg-white" />
        <span class="text-xs text-slate-400">s/d</span>
        <input v-model="toDate" type="date" class="text-xs font-mono border border-slate-200 rounded-xl px-3 py-1.5 bg-white" />

        <button
          type="button"
          data-testid="export-csv-btn"
          :disabled="loading || exporting !== null"
          class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 disabled:opacity-50"
          @click="handleExport('csv')"
        >
          <Download class="w-3.5 h-3.5 text-brand" />
          {{ exporting === 'csv' ? 'CSV...' : t('exportCsvBtn') }}
        </button>

        <button
          type="button"
          data-testid="export-pdf-btn"
          :disabled="loading || exporting !== null"
          class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-slate-900 text-white hover:bg-slate-800 disabled:opacity-50"
          @click="handleExport('pdf')"
        >
          <FileText class="w-3.5 h-3.5" />
          {{ exporting === 'pdf' ? 'PDF...' : t('exportPdfBtn') }}
        </button>
      </div>
    </header>

    <!-- Report Switcher Tabs -->
    <div class="inline-flex flex-wrap rounded-xl border border-slate-200 bg-white p-1 text-xs font-semibold gap-1">
      <button
        v-for="tabItem in [
          { key: 'bs', label: 'Neraca (Balance Sheet)' },
          { key: 'pl', label: 'Laba Rugi (P&L)' },
          { key: 'tb', label: 'Neraca Saldo (Trial Balance)' },
          { key: 'cf', label: 'Arus Kas (Cash Flow)' },
          { key: 'gl', label: 'Buku Besar (GL)' },
        ]"
        :key="tabItem.key"
        type="button"
        class="px-3.5 py-1.5 rounded-lg transition-colors"
        :class="activeTab === tabItem.key ? 'bg-brand text-white' : 'text-slate-600 hover:bg-slate-50'"
        @click="activeTab = tabItem.key as any"
      >
        {{ tabItem.label }}
      </button>
    </div>

    <!-- Balance Sheet -->
    <FinancialStatementTable
      v-if="activeTab === 'bs'"
      :title="isIfrs ? 'Statement of Financial Position (Balance Sheet)' : 'Laporan Posisi Keuangan (Neraca)'"
      :subtitle="`As of ${toDate}`"
      :sections="bsSections"
      :grand-total-label="isIfrs ? 'Total Liabilities + Equity' : 'Total Kewajiban + Ekuitas'"
      :grand-total-amount="bsData?.liabilities_and_equity"
      :balanced-check="
        bsData
          ? {
              isBalanced: bsData.is_balanced,
              label: bsData.is_balanced
                ? isIfrs
                  ? 'Balanced: Assets = Liabilities + Equity'
                  : 'Balanced: Aset = Kewajiban + Ekuitas'
                : `Discrepancy: ${formatIdr(bsData.discrepancy)}`,
            }
          : null
      "
      :loading="loading"
      :error="error"
      @retry="loadReport"
      @select-account="drillDownToGl"
    />

    <!-- Profit & Loss -->
    <FinancialStatementTable
      v-else-if="activeTab === 'pl'"
      :title="isIfrs ? 'Statement of Profit or Loss' : 'Laporan Laba Rugi (Profit & Loss)'"
      :subtitle="`Period ${fromDate} to ${toDate}`"
      :sections="plSections"
      :grand-total-label="isIfrs ? 'Net Profit / (Loss)' : 'Laba / (Rugi) Bersih'"
      :grand-total-amount="plData?.net_income"
      :loading="loading"
      :error="error"
      @retry="loadReport"
      @select-account="drillDownToGl"
    />

    <!-- Trial Balance -->
    <section v-else-if="activeTab === 'tb'" class="bg-white border border-slate-200 rounded-2xl p-5 overflow-x-auto">
      <h2 class="text-base font-bold text-slate-900 mb-4">Trial Balance ({{ toDate }})</h2>
      <div v-if="loading" class="h-32 bg-slate-100 rounded-xl animate-pulse" />
      <table v-else-if="tbData" class="w-full text-left text-xs">
        <thead>
          <tr class="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
            <th class="py-2.5 px-3">Kode</th>
            <th class="py-2.5 px-3">Nama Akun</th>
            <th class="py-2.5 px-3 text-right">Total Debit</th>
            <th class="py-2.5 px-3 text-right">Total Kredit</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr
            v-for="acc in tbData.accounts"
            :key="acc.account_id"
            class="hover:bg-slate-50 cursor-pointer"
            @click="drillDownToGl(acc.account_id)"
          >
            <td class="py-2 px-3 font-mono font-bold">{{ acc.code }}</td>
            <td class="py-2 px-3">{{ acc.name }}</td>
            <td class="py-2 px-3 text-right font-mono tabular-nums">{{ formatIdr(acc.debit) }}</td>
            <td class="py-2 px-3 text-right font-mono tabular-nums">{{ formatIdr(acc.credit) }}</td>
          </tr>
        </tbody>
        <tfoot>
          <tr class="border-t-2 border-slate-300 font-bold text-slate-900">
            <td colspan="2" class="py-3 px-3">Total Trial Balance</td>
            <td class="py-3 px-3 text-right font-mono tabular-nums">{{ formatIdr(tbData.total_debit) }}</td>
            <td class="py-3 px-3 text-right font-mono tabular-nums">{{ formatIdr(tbData.total_credit) }}</td>
          </tr>
        </tfoot>
      </table>
    </section>

    <!-- Cash Flow -->
    <section v-else-if="activeTab === 'cf'" class="bg-white border border-slate-200 rounded-2xl p-5">
      <h2 class="text-base font-bold text-slate-900 mb-4">Cash Flow Summary ({{ fromDate }} to {{ toDate }})</h2>
      <div v-if="loading" class="h-32 bg-slate-100 rounded-xl animate-pulse" />
      <div v-else-if="cfData" class="grid grid-cols-1 sm:grid-cols-4 gap-4">
        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200">
          <p class="text-xs text-slate-500">Kas Awal / Opening</p>
          <p class="mt-1 text-base font-bold font-mono tabular-nums">{{ formatIdr(cfData.opening_cash) }}</p>
        </div>
        <div class="p-4 rounded-xl bg-emerald-50/70 border border-emerald-200">
          <p class="text-xs text-emerald-700">Arus Kas Masuk / Inflows</p>
          <p class="mt-1 text-base font-bold font-mono tabular-nums text-emerald-800">{{ formatIdr(cfData.inflows) }}</p>
        </div>
        <div class="p-4 rounded-xl bg-amber-50/70 border border-amber-200">
          <p class="text-xs text-amber-700">Arus Kas Keluar / Outflows</p>
          <p class="mt-1 text-base font-bold font-mono tabular-nums text-amber-800">{{ formatIdr(cfData.outflows) }}</p>
        </div>
        <div class="p-4 rounded-xl bg-brand-light border border-brand/20">
          <p class="text-xs text-brand-dark font-semibold">Saldo Kas Akhir / Closing</p>
          <p class="mt-1 text-base font-bold font-mono tabular-nums text-slate-900">{{ formatIdr(cfData.closing_cash) }}</p>
        </div>
      </div>
    </section>

    <!-- General Ledger (Buku Besar) Drill-Down -->
    <section v-else-if="activeTab === 'gl'" class="bg-white border border-slate-200 rounded-2xl p-5 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-3 pb-3 border-b border-slate-100">
        <h2 class="text-base font-bold text-slate-900">Buku Besar (General Ledger Drill-Down)</h2>
        <select
          v-model="selectedAccountId"
          class="text-xs border border-slate-200 rounded-xl px-3 py-2 bg-white font-semibold"
        >
          <option v-for="acc in accounts" :key="acc.id" :value="acc.id">
            {{ acc.code }} - {{ acc.name }}
          </option>
        </select>
      </div>

      <div v-if="loading" class="h-32 bg-slate-100 rounded-xl animate-pulse" />
      <template v-else-if="glData">
        <div class="flex flex-wrap items-center justify-between text-xs bg-slate-50 p-3 rounded-xl border border-slate-200">
          <span>Opening Balance: <strong class="font-mono tabular-nums">{{ formatIdr(glData.opening_balance) }}</strong></span>
          <span>Closing Balance: <strong class="font-mono tabular-nums text-brand-dark">{{ formatIdr(glData.closing_balance) }}</strong></span>
        </div>

        <div v-if="glData.lines.length === 0" class="py-8 text-center text-xs text-slate-500">
          Tidak ada mutasi pada akun ini untuk rentang tanggal terpilih.
        </div>
        <div v-else class="overflow-x-auto">
          <table class="w-full text-left text-xs">
            <thead>
              <tr class="border-b border-slate-200 text-[11px] uppercase text-slate-500">
                <th class="py-2 px-3">Tanggal</th>
                <th class="py-2 px-3">No. Jurnal</th>
                <th class="py-2 px-3">Sumber</th>
                <th class="py-2 px-3">Keterangan</th>
                <th class="py-2 px-3 text-right">Debit</th>
                <th class="py-2 px-3 text-right">Kredit</th>
                <th class="py-2 px-3 text-right">Saldo Berjalan</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="line in glData.lines" :key="line.line_id">
                <td class="py-2 px-3 font-mono">{{ line.entry_date }}</td>
                <td class="py-2 px-3 font-mono font-bold text-slate-900">{{ line.entry_no }}</td>
                <td class="py-2 px-3 uppercase text-[10px] font-semibold text-slate-500">{{ line.source_type }}</td>
                <td class="py-2 px-3 text-slate-700">{{ line.description || line.memo || '-' }}</td>
                <td class="py-2 px-3 text-right font-mono tabular-nums">{{ line.debit > 0 ? formatIdr(line.debit) : '-' }}</td>
                <td class="py-2 px-3 text-right font-mono tabular-nums">{{ line.credit > 0 ? formatIdr(line.credit) : '-' }}</td>
                <td class="py-2 px-3 text-right font-mono font-bold tabular-nums">{{ formatIdr(line.running_balance) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
    </section>
  </div>
</template>
