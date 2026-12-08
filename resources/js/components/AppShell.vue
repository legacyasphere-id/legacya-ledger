<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  Activity,
  BookOpen,
  Building2,
  FileSpreadsheet,
  FileText,
  LayoutDashboard,
  Layers,
  Plus,
  Settings,
  Sparkles,
} from 'lucide-vue-next'
import { sessionState, switchActiveTenant } from '@/stores/session'
import { apiRequest } from '@/api/client'

const route = useRoute()
const router = useRouter()

const showNewTenantModal = ref(false)
const newTenantName = ref('')
const newTenantNpwp = ref('')
const creatingTenant = ref(false)
const createError = ref('')

const navItems = [
  { to: '/', label: 'Dashboard', icon: LayoutDashboard },
  { to: '/streams', label: 'Stream Live', icon: Activity },
  { to: '/ai-review', label: 'AI Review', icon: Sparkles },
  { to: '/documents', label: 'Invoices & Bills', icon: FileText },
  { to: '/journals', label: 'Journals', icon: BookOpen },
  { to: '/coa', label: 'COA (PSAK)', icon: Layers },
  { to: '/reports', label: 'Reports', icon: FileSpreadsheet },
  { to: '/settings', label: 'Settings', icon: Settings },
]

const activeTenant = computed(() =>
  sessionState.tenants.find((t) => t.id === sessionState.activeTenantId) || null,
)

function onTenantChange(event: Event): void {
  const target = event.target as HTMLSelectElement
  if (target.value) {
    switchActiveTenant(target.value)
  }
}

async function handleCreateTenant(): Promise<void> {
  if (!newTenantName.value.trim()) return
  creatingTenant.value = true
  createError.value = ''
  try {
    const res = await apiRequest<{ data: any }>('/api/v1/tenants', {
      method: 'POST',
      body: JSON.stringify({
        name: newTenantName.value.trim(),
        npwp: newTenantNpwp.value.trim() || null,
      }),
    })
    sessionState.tenants.push({
      id: res.data.id,
      name: res.data.name,
      slug: res.data.slug,
      npwp: res.data.npwp,
      base_currency: res.data.base_currency,
      role: 'owner',
    })
    switchActiveTenant(res.data.id)
    newTenantName.value = ''
    newTenantNpwp.value = ''
    showNewTenantModal.value = false
    router.push('/')
  } catch (e: any) {
    createError.value = e?.message || 'Gagal membuat workspace baru.'
  } finally {
    creatingTenant.value = false
  }
}
</script>

<template>
  <div class="min-h-screen bg-canvas text-ink flex flex-col lg:flex-row">
    <!-- Left Enterprise Navigation Rail -->
    <aside class="w-full lg:w-64 bg-white border-b lg:border-b-0 lg:border-r border-slate-200 flex flex-col shrink-0">
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
        <div class="flex items-center gap-2.5">
          <div class="w-8 h-8 rounded-lg bg-brand text-white flex items-center justify-center font-bold text-sm tracking-tight">
            LL
          </div>
          <div>
            <p class="text-sm font-bold text-slate-900 leading-tight">Legacya Ledger</p>
            <p class="text-[11px] text-slate-500 font-medium">Accounting & Stream Core</p>
          </div>
        </div>
        <span class="text-[10px] font-semibold uppercase tracking-wider px-2 py-0.5 rounded-md bg-brand-light text-brand-dark">
          PSAK
        </span>
      </div>

      <!-- Active Tenant Switcher -->
      <div class="p-4 border-b border-slate-200 bg-slate-50/60">
        <div class="flex items-center justify-between mb-1.5">
          <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 flex items-center gap-1">
            <Building2 class="w-3.5 h-3.5 text-brand" />
            Workspace Aktif
          </span>
          <button
            type="button"
            class="text-[11px] font-semibold text-brand hover:text-brand-dark inline-flex items-center gap-0.5"
            @click="showNewTenantModal = true"
          >
            <Plus class="w-3 h-3" />
            Baru
          </button>
        </div>
        <select
          :value="sessionState.activeTenantId"
          aria-label="Pilih Workspace Tenant"
          class="w-full text-xs font-semibold bg-white border border-slate-200 rounded-xl px-3 py-2 text-slate-800 focus:outline-none focus:ring-2 focus:ring-brand/30 focus:border-brand"
          @change="onTenantChange"
        >
          <option v-for="t in sessionState.tenants" :key="t.id" :value="t.id">
            {{ t.name }} ({{ t.base_currency }})
          </option>
        </select>
        <p v-if="activeTenant?.npwp" class="mt-1.5 text-[11px] text-slate-500 font-mono tabular-nums">
          NPWP: {{ activeTenant.npwp }}
        </p>
      </div>

      <!-- Primary Navigation -->
      <nav class="p-3 flex-1 flex lg:flex-col gap-1 overflow-x-auto">
        <RouterLink
          v-for="item in navItems"
          :key="item.to"
          :to="item.to"
          class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl text-xs font-semibold whitespace-nowrap transition-colors"
          :class="
            route.path === item.to
              ? 'bg-brand text-white shadow-sm'
              : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
          "
        >
          <component :is="item.icon" class="w-4 h-4 shrink-0" />
          <span>{{ item.label }}</span>
        </RouterLink>
      </nav>

      <!-- Authenticated User Footer -->
      <div class="hidden lg:block p-4 border-t border-slate-200 text-xs">
        <p class="font-semibold text-slate-800 truncate">{{ sessionState.user?.name || 'Workspace User' }}</p>
        <p class="text-slate-500 truncate text-[11px]">{{ sessionState.user?.email || 'IDR Integer Ledger' }}</p>
      </div>
    </aside>

    <!-- Main Workspace Canvas -->
    <main class="flex-1 min-w-0 p-4 sm:p-6 lg:p-8">
      <slot />
    </main>

    <!-- Create New Tenant Workspace Modal -->
    <div
      v-if="showNewTenantModal"
      class="fixed inset-0 z-50 bg-slate-900/40 flex items-center justify-center p-4"
    >
      <div class="bg-white border border-slate-200 rounded-2xl max-w-md w-full p-6 shadow-xl">
        <h3 class="text-base font-bold text-slate-900">Buat Workspace Perusahaan Baru</h3>
        <p class="text-xs text-slate-500 mt-1">
          Otomatis menyiapkan Chart of Accounts PSAK/UMKM (1xxx s/d 6xxx) dan aturan mapping event stream.
        </p>

        <div v-if="createError" class="mt-3 p-3 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700">
          {{ createError }}
        </div>

        <form class="mt-4 space-y-3" @submit.prevent="handleCreateTenant">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Nama Perusahaan / Entitas</label>
            <input
              v-model="newTenantName"
              type="text"
              required
              placeholder="Contoh: PT Sinar Medika Utama"
              class="w-full text-sm border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-brand"
            />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">NPWP (Opsional)</label>
            <input
              v-model="newTenantNpwp"
              type="text"
              placeholder="01.234.567.8-901.000"
              class="w-full text-sm font-mono border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-brand"
            />
          </div>
          <div class="pt-2 flex justify-end gap-2">
            <button
              type="button"
              class="px-4 py-2 rounded-xl text-xs font-semibold text-slate-600 hover:bg-slate-100"
              @click="showNewTenantModal = false"
            >
              Batal
            </button>
            <button
              type="submit"
              :disabled="creatingTenant"
              class="px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark disabled:opacity-50"
            >
              {{ creatingTenant ? 'Menyiapkan COA...' : 'Buat Workspace' }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>
