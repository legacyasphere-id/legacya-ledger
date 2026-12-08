<script setup lang="ts">
import { AlertCircle, ArrowUpRight, CheckCircle2, FileSpreadsheet } from 'lucide-vue-next'
import type { StatementSection } from '@/types/ledger'
import { formatIdr } from '@/utils/format'

defineProps<{
  title: string
  subtitle?: string
  sections: StatementSection[]
  grandTotalLabel?: string
  grandTotalAmount?: number
  balancedCheck?: { isBalanced: boolean; label: string } | null
  loading: boolean
  error: string
}>()

const emit = defineEmits<{
  (e: 'retry'): void
  (e: 'select-account', accountId: string): void
}>()
</script>

<template>
  <section class="bg-white border border-slate-200 rounded-2xl p-5">
    <div class="flex flex-wrap items-center justify-between gap-3 pb-4 border-b border-slate-100">
      <div>
        <h2 class="text-base font-bold text-slate-900">{{ title }}</h2>
        <p v-if="subtitle" class="text-xs text-slate-500 mt-0.5">{{ subtitle }}</p>
      </div>

      <div
        v-if="balancedCheck"
        data-testid="statement-balanced-badge"
        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold border tabular-nums"
        :class="
          balancedCheck.isBalanced
            ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
            : 'bg-red-50 text-red-700 border-red-200'
        "
      >
        <CheckCircle2 v-if="balancedCheck.isBalanced" class="w-3.5 h-3.5" />
        <AlertCircle v-else class="w-3.5 h-3.5" />
        <span>{{ balancedCheck.label }}</span>
      </div>
    </div>

    <!-- Loading Skeleton -->
    <div v-if="loading" data-testid="statement-loading" class="py-6 space-y-3">
      <div v-for="n in 4" :key="n" class="h-10 rounded-xl bg-slate-100 animate-pulse" />
    </div>

    <!-- Error State -->
    <div
      v-else-if="error"
      data-testid="statement-error"
      class="mt-4 p-4 rounded-xl bg-red-50 border border-red-200 flex items-center justify-between"
    >
      <span class="text-xs text-red-700 font-medium">{{ error }}</span>
      <button
        type="button"
        class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-white border border-red-200 text-red-700"
        @click="emit('retry')"
      >
        Muat Ulang
      </button>
    </div>

    <!-- Empty State -->
    <div
      v-else-if="sections.every((s) => s.rows.length === 0)"
      data-testid="statement-empty"
      class="py-10 text-center"
    >
      <FileSpreadsheet class="w-8 h-8 text-slate-400 mx-auto mb-2" />
      <p class="text-sm font-semibold text-slate-800">Belum ada mutasi akun pada periode ini</p>
      <p class="text-xs text-slate-500 mt-1">
        Posting jurnal umum, faktur penjualan, atau stream event untuk melihat laporan real-time.
      </p>
    </div>

    <!-- Hierarchical Accounting Sections -->
    <div v-else class="mt-4 space-y-6">
      <div v-for="(sec, sIdx) in sections" :key="sIdx">
        <h3 class="text-xs font-bold uppercase tracking-wider text-slate-500 pb-2 border-b border-slate-200">
          {{ sec.title }}
        </h3>
        <div class="divide-y divide-slate-100">
          <div
            v-for="(row, rIdx) in sec.rows"
            :key="rIdx"
            class="py-2.5 px-2 flex items-center justify-between text-xs hover:bg-slate-50 rounded-lg transition-colors"
            :class="{ 'cursor-pointer group': Boolean(row.account_id) }"
            :data-testid="row.code ? `account-row-${row.code}` : undefined"
            @click="row.account_id && emit('select-account', row.account_id)"
          >
            <div class="flex items-center gap-2.5 min-w-0">
              <span v-if="row.code" class="font-mono text-slate-500 font-semibold w-12 shrink-0">
                {{ row.code }}
              </span>
              <span class="font-medium text-slate-800 group-hover:text-brand truncate">
                {{ row.name }}
              </span>
              <ArrowUpRight
                v-if="row.account_id"
                class="w-3.5 h-3.5 text-slate-400 opacity-0 group-hover:opacity-100 transition-opacity"
              />
            </div>
            <span class="font-mono font-semibold text-slate-900 tabular-nums">
              {{ formatIdr(row.amount) }}
            </span>
          </div>
          <div v-if="sec.rows.length === 0" class="py-2.5 px-2 text-xs text-slate-400 italic">
            Tidak ada saldo pada kelompok akun ini
          </div>
        </div>
        <div class="mt-1 pt-2.5 px-2 border-t border-slate-200 flex items-center justify-between text-xs font-bold text-slate-900">
          <span>{{ sec.totalLabel }}</span>
          <span class="font-mono tabular-nums">{{ formatIdr(sec.totalAmount) }}</span>
        </div>
      </div>

      <div
        v-if="grandTotalLabel !== undefined && grandTotalAmount !== undefined"
        class="p-4 rounded-xl bg-brand-light/70 border border-brand/20 flex items-center justify-between"
      >
        <span class="text-sm font-bold text-slate-900">{{ grandTotalLabel }}</span>
        <span data-testid="grand-total-amount" class="text-base font-bold font-mono tabular-nums text-brand-dark">
          {{ formatIdr(grandTotalAmount) }}
        </span>
      </div>
    </div>
  </section>
</template>
