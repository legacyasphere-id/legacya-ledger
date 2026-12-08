<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { AlertCircle, CheckCircle, CreditCard, FileText, Plus } from 'lucide-vue-next'
import { apiRequest } from '@/api/client'
import { sessionState } from '@/stores/session'
import type { AccountItem, ContactItem, DocumentItem } from '@/types/ledger'
import { formatIdr } from '@/utils/format'

const documents = ref<DocumentItem[]>([])
const contacts = ref<ContactItem[]>([])
const accounts = ref<AccountItem[]>([])
const activeKind = ref<'sales_invoice' | 'purchase_bill'>('sales_invoice')
const loading = ref(true)
const error = ref('')

const showCreate = ref(false)
const contactName = ref('')
const selectedContactId = ref('')
const issueDate = ref(new Date().toISOString().slice(0, 10))
const dueDate = ref(new Date(Date.now() + 14 * 86400000).toISOString().slice(0, 10))
const itemDesc = ref('')
const itemQty = ref(1)
const itemPrice = ref(1000000)
const includePpn = ref(true)
const saving = ref(false)

async function loadDocuments(): Promise<void> {
  if (!sessionState.activeTenantId) return
  loading.value = true
  error.value = ''
  try {
    const [docRes, contactRes, accRes] = await Promise.all([
      apiRequest<{ data: DocumentItem[] }>(`/api/v1/documents?kind=${activeKind.value}`),
      apiRequest<{ data: ContactItem[] }>('/api/v1/contacts'),
      apiRequest<{ data: AccountItem[] }>('/api/v1/accounts'),
    ])
    documents.value = docRes.data
    contacts.value = contactRes.data
    accounts.value = accRes.data
    if (!selectedContactId.value && contacts.value[0]) {
      selectedContactId.value = contacts.value[0].id
    }
  } catch (e: any) {
    error.value = e?.message || 'Gagal memuat daftar faktur & tagihan.'
  } finally {
    loading.value = false
  }
}

async function handleCreateDocument(): Promise<void> {
  saving.value = true
  error.value = ''
  try {
    let contactId = selectedContactId.value
    if (!contactId && contactName.value.trim()) {
      const c = await apiRequest<{ data: ContactItem }>('/api/v1/contacts', {
        method: 'POST',
        body: JSON.stringify({
          kind: activeKind.value === 'sales_invoice' ? 'customer' : 'vendor',
          name: contactName.value.trim(),
        }),
      })
      contactId = c.data.id
    }
    const subtotal = Math.max(1, itemQty.value) * Math.max(0, Math.trunc(itemPrice.value))
    const taxAmount = includePpn.value ? Math.round(subtotal * 0.11) : 0

    await apiRequest('/api/v1/documents', {
      method: 'POST',
      body: JSON.stringify({
        kind: activeKind.value,
        contact_id: contactId,
        issue_date: issueDate.value,
        due_date: dueDate.value,
        tax_amount: taxAmount,
        lines: [
          {
            description: itemDesc.value.trim() || 'Jasa / Produk',
            qty: itemQty.value,
            unit_price: Math.trunc(itemPrice.value),
          },
        ],
      }),
    })
    showCreate.value = false
    itemDesc.value = ''
    await loadDocuments()
  } catch (e: any) {
    error.value = e?.message || 'Gagal menyimpan dokumen.'
  } finally {
    saving.value = false
  }
}

async function postDoc(id: string): Promise<void> {
  try {
    await apiRequest(`/api/v1/documents/${id}/post`, { method: 'POST' })
    await loadDocuments()
  } catch (e: any) {
    error.value = e?.message || 'Gagal memposting dokumen ke jurnal.'
  }
}

async function payFull(doc: DocumentItem): Promise<void> {
  const remaining = doc.total - doc.paid_amount
  if (remaining <= 0) return
  try {
    await apiRequest(`/api/v1/documents/${doc.id}/payments`, {
      method: 'POST',
      body: JSON.stringify({
        payment_date: new Date().toISOString().slice(0, 10),
        amount: remaining,
        reference: 'PELUNASAN-BANK',
      }),
    })
    await loadDocuments()
  } catch (e: any) {
    error.value = e?.message || 'Gagal mencatat pembayaran.'
  }
}

onMounted(loadDocuments)
watch([() => sessionState.versionCounter, activeKind], loadDocuments)
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-bold text-slate-900">Faktur Penjualan (AR) & Tagihan Pembelian (AP)</h1>
        <p class="text-xs text-slate-500 mt-0.5">
          Posting otomatis ke jurnal Piutang/Utang, PPN 11%, dan pelunasan kas/bank.
        </p>
      </div>

      <div class="flex items-center gap-2">
        <div class="inline-flex rounded-xl border border-slate-200 bg-white p-1 text-xs font-semibold">
          <button
            type="button"
            class="px-3 py-1.5 rounded-lg"
            :class="activeKind === 'sales_invoice' ? 'bg-brand text-white' : 'text-slate-600'"
            @click="activeKind = 'sales_invoice'"
          >
            Sales Invoices (AR)
          </button>
          <button
            type="button"
            class="px-3 py-1.5 rounded-lg"
            :class="activeKind === 'purchase_bill' ? 'bg-brand text-white' : 'text-slate-600'"
            @click="activeKind = 'purchase_bill'"
          >
            Purchase Bills (AP)
          </button>
        </div>

        <button
          type="button"
          class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark"
          @click="showCreate = !showCreate"
        >
          <Plus class="w-3.5 h-3.5" />
          Buat Dokumen
        </button>
      </div>
    </header>

    <!-- Inline Draft Document Creator -->
    <form
      v-if="showCreate"
      class="bg-white border border-slate-200 rounded-2xl p-5 grid grid-cols-1 sm:grid-cols-6 gap-3"
      @submit.prevent="handleCreateDocument"
    >
      <div class="sm:col-span-2">
        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Kontak Pelanggan / Pemasok</label>
        <select
          v-if="contacts.length > 0"
          v-model="selectedContactId"
          class="w-full text-xs border border-slate-200 rounded-xl px-3 py-2 bg-white"
        >
          <option v-for="c in contacts" :key="c.id" :value="c.id">{{ c.name }} ({{ c.kind }})</option>
        </select>
        <input
          v-else
          v-model="contactName"
          type="text"
          required
          placeholder="Nama Pelanggan / Vendor Baru"
          class="w-full text-xs border border-slate-200 rounded-xl px-3 py-2"
        />
      </div>
      <div class="sm:col-span-2">
        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Deskripsi Item</label>
        <input
          v-model="itemDesc"
          type="text"
          required
          placeholder="Contoh: Paket Biji Kopi House Blend"
          class="w-full text-xs border border-slate-200 rounded-xl px-3 py-2"
        />
      </div>
      <div>
        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Qty</label>
        <input v-model.number="itemQty" type="number" min="1" class="w-full text-xs font-mono border border-slate-200 rounded-xl px-3 py-2" />
      </div>
      <div>
        <label class="block text-[11px] font-semibold text-slate-600 mb-1">Harga Satuan (IDR)</label>
        <input v-model.number="itemPrice" type="number" min="1" class="w-full text-xs font-mono border border-slate-200 rounded-xl px-3 py-2" />
      </div>
      <div class="sm:col-span-6 flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-slate-100">
        <label class="inline-flex items-center gap-2 text-xs text-slate-700 font-medium">
          <input v-model="includePpn" type="checkbox" class="rounded border-slate-300" />
          Tambahkan PPN 11% Otomatis
        </label>
        <button
          type="submit"
          :disabled="saving"
          class="px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark"
        >
          {{ saving ? 'Menyimpan...' : 'Simpan Draft Dokumen' }}
        </button>
      </div>
    </form>

    <div v-if="loading" class="space-y-3">
      <div v-for="n in 3" :key="n" class="h-16 rounded-2xl bg-white border border-slate-200 animate-pulse" />
    </div>

    <div v-else-if="error" class="p-4 rounded-2xl bg-red-50 border border-red-200 flex items-center justify-between">
      <span class="text-xs text-red-700 font-medium flex items-center gap-2">
        <AlertCircle class="w-4 h-4" /> {{ error }}
      </span>
      <button type="button" class="px-3 py-1.5 rounded-xl text-xs font-semibold bg-white border border-red-200 text-red-700" @click="loadDocuments">
        Coba Lagi
      </button>
    </div>

    <div v-else-if="documents.length === 0" class="bg-white border border-slate-200 rounded-2xl py-12 text-center">
      <FileText class="w-8 h-8 text-slate-400 mx-auto mb-2" />
      <p class="text-sm font-semibold text-slate-800">Belum ada dokumen pada kategori ini</p>
      <p class="text-xs text-slate-500 mt-1">Klik Buat Dokumen untuk menerbitkan faktur penjualan atau tagihan pemasok.</p>
    </div>

    <div v-else class="bg-white border border-slate-200 rounded-2xl overflow-x-auto">
      <table class="w-full text-left text-xs">
        <thead>
          <tr class="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
            <th class="py-3 px-4">No. Dokumen</th>
            <th class="py-3 px-4">Kontak</th>
            <th class="py-3 px-4">Jatuh Tempo</th>
            <th class="py-3 px-4 text-right">Total</th>
            <th class="py-3 px-4 text-right">Terbayar</th>
            <th class="py-3 px-4">Status</th>
            <th class="py-3 px-4 text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="doc in documents" :key="doc.id">
            <td class="py-3 px-4 font-mono font-bold text-slate-900">{{ doc.doc_no }}</td>
            <td class="py-3 px-4 font-medium text-slate-800">{{ doc.contact?.name || '-' }}</td>
            <td class="py-3 px-4 font-mono text-slate-500">{{ doc.due_date }}</td>
            <td class="py-3 px-4 text-right font-mono font-semibold tabular-nums">{{ formatIdr(doc.total) }}</td>
            <td class="py-3 px-4 text-right font-mono tabular-nums text-slate-600">{{ formatIdr(doc.paid_amount) }}</td>
            <td class="py-3 px-4">
              <span
                class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold border uppercase"
                :class="
                  doc.status === 'paid'
                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    : doc.status === 'draft'
                      ? 'bg-slate-100 text-slate-600 border-slate-200'
                      : 'bg-amber-50 text-amber-700 border-amber-200'
                "
              >
                {{ doc.status }}
              </span>
            </td>
            <td class="py-3 px-4 text-right space-x-2">
              <button
                v-if="doc.status === 'draft'"
                type="button"
                class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-semibold bg-brand text-white hover:bg-brand-dark"
                @click="postDoc(doc.id)"
              >
                <CheckCircle class="w-3.5 h-3.5" /> Post Jurnal
              </button>
              <button
                v-if="doc.status === 'posted' || doc.status === 'partial'"
                type="button"
                class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-semibold bg-emerald-600 text-white hover:bg-emerald-700"
                @click="payFull(doc)"
              >
                <CreditCard class="w-3.5 h-3.5" /> Lunasi
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
