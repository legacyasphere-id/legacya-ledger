<script setup lang="ts">
import { ref } from 'vue'
import { CreditCard, KeyRound, Lock, Plus, RefreshCw, ShieldCheck, Trash2, Unlock, Webhook } from 'lucide-vue-next'
import type { AccountItem, BillingStatusSummary, StreamSubscriptionItem } from '@/types/ledger'

defineProps<{
  sources: Array<{ id: string; source_app: string; label: string; secret_hint: string; is_active: boolean; last_received_at: string | null }>
  subscriptions?: StreamSubscriptionItem[]
  billing?: BillingStatusSummary | null
  rules: Array<{
    id: string
    event_type: string
    description: string | null
    debit_account_code: string
    credit_account_code: string
    tax_account_code: string | null
    tax_side: string | null
    cogs_debit_account_code: string | null
    cogs_credit_account_code: string | null
  }>
  periods: Array<{ id: string; period_ym: string; status: string; closed_at: string | null }>
  accounts: AccountItem[]
  revealedSecret: { source_app: string; secret: string } | null
  revealedWebhookSecret?: { label: string; secret: string } | null
  loading: boolean
  error: string
}>()

const emit = defineEmits<{
  (e: 'create-source', payload: { source_app: string; label: string }): void
  (e: 'create-subscription', payload: { label: string; target_url: string; subscribed_events: string[] }): void
  (e: 'toggle-subscription', payload: { id: string; is_active: boolean }): void
  (e: 'delete-subscription', id: string): void
  (e: 'sync-starter-rules'): void
  (e: 'save-rule', payload: {
    event_type: string
    description: string
    debit_account_code: string
    credit_account_code: string
    tax_account_code: string
    tax_side: string
  }): void
  (e: 'toggle-period', payload: { period_ym: string; action: 'close' | 'reopen' }): void
}>()

const sourceApp = ref('legacya-pos')
const sourceLabel = ref('Legacya POS Outlet')

const subLabel = ref('n8n Ledger Relay')
const subTargetUrl = ref('https://hooks.n8n.example/webhook/ledger-posted')
const subEventsText = ref('ledger.posted')

const ruleEventType = ref('custom.sale.settled')
const ruleDesc = ref('Penjualan channel eksternal')
const ruleDebit = ref('1102')
const ruleCredit = ref('4101')
const ruleTax = ref('2102')
const ruleTaxSide = ref('credit')
const newPeriodYm = ref(new Date().toISOString().slice(0, 7))

function submitSubscription(): void {
  const events = subEventsText.value
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean)
  emit('create-subscription', {
    label: subLabel.value.trim(),
    target_url: subTargetUrl.value.trim(),
    subscribed_events: events.length > 0 ? events : ['ledger.posted'],
  })
}
</script>

<template>
  <div class="space-y-6">
    <!-- SaaS Plan & Billing Readiness -->
    <section v-if="billing" class="bg-white border border-slate-200 rounded-2xl p-5">
      <div class="flex flex-wrap items-center justify-between gap-3 pb-3 border-b border-slate-100">
        <div>
          <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
            <CreditCard class="w-4 h-4 text-brand" />
            Paket SaaS & Billing Readiness ({{ billing.plan_label }})
          </h2>
          <p class="text-xs text-slate-500 mt-0.5">
            Sinkronisasi webhook Lemon Squeezy / Stripe terverifikasi HMAC-SHA256.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <span
            class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold border uppercase"
            :class="
              billing.subscription_status === 'active' || billing.subscription_status === 'trialing'
                ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                : 'bg-amber-50 text-amber-700 border-amber-200'
            "
          >
            {{ billing.subscription_status }}
          </span>
          <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-700">
            {{ billing.enforced ? 'Quota Enforced' : 'Sandbox Unmetered' }}
          </span>
        </div>
      </div>

      <div class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
        <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200">
          <p class="text-slate-500">Jurnal Bulan Ini</p>
          <p class="mt-1 text-sm font-bold font-mono tabular-nums text-slate-900">
            {{ billing.usage.monthly_journals }} / {{ billing.limits.max_monthly_journals ?? 'Unlimited' }}
          </p>
        </div>
        <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200">
          <p class="text-slate-500">Outbound Webhook Aktif</p>
          <p class="mt-1 text-sm font-bold font-mono tabular-nums text-slate-900">
            {{ billing.usage.active_webhook_subscriptions }} / {{ billing.limits.max_webhook_subscriptions ?? 'Unlimited' }}
          </p>
        </div>
        <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200">
          <p class="text-slate-500">Template Jurnal Berulang</p>
          <p class="mt-1 text-sm font-bold font-mono tabular-nums text-slate-900">
            {{ billing.usage.active_recurring_templates }} / {{ billing.limits.max_recurring_templates ?? 'Unlimited' }}
          </p>
        </div>
      </div>
    </section>

    <!-- Inbound HMAC Stream Signing Keys -->
    <section class="bg-white border border-slate-200 rounded-2xl p-5">
      <div class="flex items-center justify-between pb-4 border-b border-slate-100">
        <div>
          <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
            <KeyRound class="w-4 h-4 text-brand" />
            Inbound Stream Source HMAC Signing Secrets
          </h2>
          <p class="text-xs text-slate-500 mt-0.5">
            Gunakan secret per aplikasi untuk menandatangani header X-Legacya-Signature masuk (HMAC-SHA256).
          </p>
        </div>
      </div>

      <div
        v-if="revealedSecret"
        class="mt-4 p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-xs text-emerald-900"
      >
        <p class="font-bold">Secret Baru untuk {{ revealedSecret.source_app }} (Simpan sekarang, hanya tampil sekali):</p>
        <code class="block mt-1.5 p-2.5 rounded-lg bg-white border border-emerald-200 font-mono text-xs break-all select-all">
          {{ revealedSecret.secret }}
        </code>
      </div>

      <form
        class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-3"
        @submit.prevent="emit('create-source', { source_app: sourceApp, label: sourceLabel })"
      >
        <input
          v-model="sourceApp"
          type="text"
          required
          placeholder="source_app (mis. legacya-pos)"
          class="text-xs font-mono border border-slate-200 rounded-xl px-3 py-2"
        />
        <input
          v-model="sourceLabel"
          type="text"
          required
          placeholder="Label Koneksi"
          class="text-xs border border-slate-200 rounded-xl px-3 py-2"
        />
        <button
          type="submit"
          class="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark"
        >
          <Plus class="w-3.5 h-3.5" />
          Generate / Rotate Secret
        </button>
      </form>

      <div class="mt-4 divide-y divide-slate-100">
        <div
          v-for="src in sources"
          :key="src.id"
          class="py-3 flex flex-wrap items-center justify-between gap-2 text-xs"
        >
          <div>
            <span class="font-bold font-mono text-slate-900">{{ src.source_app }}</span>
            <span class="text-slate-500 ml-2">{{ src.label }}</span>
          </div>
          <div class="flex items-center gap-3">
            <span class="font-mono text-slate-500 bg-slate-100 px-2 py-0.5 rounded">{{ src.secret_hint }}</span>
            <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
              Active
            </span>
          </div>
        </div>
      </div>
    </section>

    <!-- Outbound StreamOutbox Webhook Subscriptions -->
    <section class="bg-white border border-slate-200 rounded-2xl p-5">
      <div class="pb-4 border-b border-slate-100">
        <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
          <Webhook class="w-4 h-4 text-brand" />
          Outbound Webhook Subscriptions (StreamOutbox Dispatcher)
        </h2>
        <p class="text-xs text-slate-500 mt-0.5">
          Kirim event keluar seperti ledger.posted ke n8n atau sistem eksternal dengan tanda tangan HMAC-SHA256 dan proteksi SSRF.
        </p>
      </div>

      <div
        v-if="revealedWebhookSecret"
        class="mt-4 p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-xs text-emerald-900"
      >
        <p class="font-bold">Outbound Signing Secret untuk {{ revealedWebhookSecret.label }} (Simpan sekarang):</p>
        <code class="block mt-1.5 p-2.5 rounded-lg bg-white border border-emerald-200 font-mono text-xs break-all select-all">
          {{ revealedWebhookSecret.secret }}
        </code>
      </div>

      <form
        class="mt-4 grid grid-cols-1 sm:grid-cols-4 gap-2.5"
        @submit.prevent="submitSubscription"
      >
        <input
          v-model="subLabel"
          type="text"
          required
          placeholder="Label target (mis. n8n Relay)"
          class="text-xs border border-slate-200 rounded-xl px-3 py-2"
        />
        <input
          v-model="subTargetUrl"
          type="url"
          required
          placeholder="https://hooks.example.com/ledger"
          class="sm:col-span-2 text-xs font-mono border border-slate-200 rounded-xl px-3 py-2"
        />
        <div class="flex gap-2">
          <input
            v-model="subEventsText"
            type="text"
            required
            placeholder="ledger.posted"
            class="w-full text-xs font-mono border border-slate-200 rounded-xl px-3 py-2"
          />
          <button
            type="submit"
            data-testid="add-webhook-sub-btn"
            class="shrink-0 px-3.5 py-2 rounded-xl text-xs font-semibold bg-slate-900 text-white hover:bg-slate-800"
          >
            Tambah
          </button>
        </div>
      </form>

      <div v-if="(subscriptions || []).length === 0" class="mt-4 py-4 text-center text-xs text-slate-500">
        Belum ada endpoint outbound webhook terdaftar.
      </div>

      <div v-else class="mt-4 divide-y divide-slate-100">
        <div
          v-for="sub in subscriptions"
          :key="sub.id"
          class="py-3 flex flex-wrap items-center justify-between gap-2 text-xs"
        >
          <div class="min-w-0">
            <div class="flex items-center gap-2">
              <span class="font-bold text-slate-900">{{ sub.label }}</span>
              <span class="font-mono text-[11px] text-slate-500 bg-slate-100 px-2 py-0.5 rounded">{{ sub.secret_hint }}</span>
              <span class="font-mono text-[11px] text-brand-dark bg-brand-light px-2 py-0.5 rounded">
                {{ (sub.subscribed_events || []).join(', ') }}
              </span>
            </div>
            <p class="font-mono text-[11px] text-slate-500 mt-0.5 truncate">{{ sub.target_url }}</p>
            <p v-if="sub.last_error" class="font-mono text-[10px] text-red-600 mt-0.5 truncate">
              Last error: {{ sub.last_error }}
            </p>
          </div>
          <div class="flex items-center gap-2">
            <button
              type="button"
              class="px-2.5 py-1 rounded-lg text-[11px] font-semibold border"
              :class="
                sub.is_active
                  ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                  : 'bg-slate-100 text-slate-600 border-slate-200'
              "
              @click="emit('toggle-subscription', { id: sub.id, is_active: !sub.is_active })"
            >
              {{ sub.is_active ? 'Active' : 'Paused' }}
            </button>
            <button
              type="button"
              class="p-1.5 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50"
              @click="emit('delete-subscription', sub.id)"
            >
              <Trash2 class="w-3.5 h-3.5" />
            </button>
          </div>
        </div>
      </div>
    </section>

    <!-- Event Type -> COA Mapping Rules -->
    <section class="bg-white border border-slate-200 rounded-2xl p-5">
      <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-slate-100">
        <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
          <ShieldCheck class="w-4 h-4 text-brand" />
          Aturan Pemetaan Event Stream ke COA (event_type -> Jurnal)
        </h2>
        <button
          type="button"
          data-testid="sync-starter-rules-btn"
          class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border border-slate-200 text-slate-700 hover:bg-slate-50"
          @click="emit('sync-starter-rules')"
        >
          <RefreshCw class="w-3.5 h-3.5 text-brand" />
          Sync Starter Rules
        </button>
      </div>

      <form
        class="mt-4 grid grid-cols-1 sm:grid-cols-6 gap-2.5"
        @submit.prevent="
          emit('save-rule', {
            event_type: ruleEventType,
            description: ruleDesc,
            debit_account_code: ruleDebit,
            credit_account_code: ruleCredit,
            tax_account_code: ruleTax,
            tax_side: ruleTaxSide,
          })
        "
      >
        <input
          v-model="ruleEventType"
          type="text"
          required
          placeholder="event_type"
          class="sm:col-span-2 text-xs font-mono border border-slate-200 rounded-xl px-3 py-2"
        />
        <select v-model="ruleDebit" class="text-xs border border-slate-200 rounded-xl px-2.5 py-2 bg-white">
          <option v-for="a in accounts" :key="a.id" :value="a.code">Dr {{ a.code }} {{ a.name }}</option>
        </select>
        <select v-model="ruleCredit" class="text-xs border border-slate-200 rounded-xl px-2.5 py-2 bg-white">
          <option v-for="a in accounts" :key="a.id" :value="a.code">Cr {{ a.code }} {{ a.name }}</option>
        </select>
        <input
          v-model="ruleDesc"
          type="text"
          placeholder="Deskripsi singkat"
          class="text-xs border border-slate-200 rounded-xl px-3 py-2"
        />
        <button
          type="submit"
          class="px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark"
        >
          Simpan Rule
        </button>
      </form>

      <div class="mt-4 overflow-x-auto">
        <table class="w-full text-left text-xs">
          <thead>
            <tr class="border-b border-slate-200 text-[11px] uppercase text-slate-500">
              <th class="py-2">Event Type</th>
              <th class="py-2">Debit</th>
              <th class="py-2">Kredit</th>
              <th class="py-2">Tax / VAT</th>
              <th class="py-2">COGS / HPP Otomatis</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="r in rules" :key="r.id">
              <td class="py-2.5 font-mono font-bold text-slate-900">{{ r.event_type }}</td>
              <td class="py-2.5 font-mono">{{ r.debit_account_code }}</td>
              <td class="py-2.5 font-mono">{{ r.credit_account_code }}</td>
              <td class="py-2.5 font-mono text-slate-500">
                {{ r.tax_account_code ? `${r.tax_account_code} (${r.tax_side})` : '-' }}
              </td>
              <td class="py-2.5 font-mono text-slate-500">
                {{ r.cogs_debit_account_code ? `Dr ${r.cogs_debit_account_code} / Cr ${r.cogs_credit_account_code}` : '-' }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- Fiscal Period Locking -->
    <section class="bg-white border border-slate-200 rounded-2xl p-5">
      <div class="flex flex-wrap items-center justify-between gap-3 pb-3 border-b border-slate-100">
        <div>
          <h2 class="text-sm font-bold text-slate-900 flex items-center gap-2">
            <Lock class="w-4 h-4 text-brand" />
            Kunci Periode Akuntansi (Fiscal Period Lock)
          </h2>
          <p class="text-xs text-slate-500 mt-0.5">
            Periode berstatus closed menolak seluruh posting jurnal maupun dokumen baru secara deterministik.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <input
            v-model="newPeriodYm"
            type="month"
            class="text-xs font-mono border border-slate-200 rounded-xl px-3 py-1.5"
          />
          <button
            type="button"
            class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-slate-900 text-white hover:bg-slate-800"
            @click="emit('toggle-period', { period_ym: newPeriodYm, action: 'close' })"
          >
            Tutup Periode
          </button>
        </div>
      </div>

      <div class="mt-3 divide-y divide-slate-100">
        <div
          v-for="p in periods"
          :key="p.id"
          class="py-2.5 flex items-center justify-between text-xs"
        >
          <span class="font-mono font-bold text-slate-900">{{ p.period_ym }}</span>
          <div class="flex items-center gap-3">
            <span
              class="px-2.5 py-0.5 rounded-full font-semibold border"
              :class="
                p.status === 'closed'
                  ? 'bg-red-50 text-red-700 border-red-200'
                  : 'bg-emerald-50 text-emerald-700 border-emerald-200'
              "
            >
              {{ p.status }}
            </span>
            <button
              v-if="p.status === 'open'"
              type="button"
              class="inline-flex items-center gap-1 text-xs font-semibold text-red-600 hover:underline"
              @click="emit('toggle-period', { period_ym: p.period_ym, action: 'close' })"
            >
              <Lock class="w-3 h-3" /> Kunci
            </button>
            <button
              v-else
              type="button"
              class="inline-flex items-center gap-1 text-xs font-semibold text-brand hover:underline"
              @click="emit('toggle-period', { period_ym: p.period_ym, action: 'reopen' })"
            >
              <Unlock class="w-3 h-3" /> Buka Kembali
            </button>
          </div>
        </div>
      </div>
    </section>
  </div>
</template>
