<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  Activity,
  BookOpen,
  Building2,
  FileSpreadsheet,
  FileText,
  Globe,
  LayoutDashboard,
  Layers,
  Plus,
  Settings,
  Sparkles,
} from 'lucide-vue-next'
import { sessionState, setLocale, switchActiveTenant } from '@/stores/session'
import { apiRequest } from '@/api/client'
import { t } from '@/utils/i18n'

const route = useRoute()
const router = useRouter()

const showNewTenantModal = ref(false)
const newTenantName = ref('')
const newTenantNpwp = ref('')
const newTenantStandard = ref<'psak' | 'ifrs'>('psak')
const newTenantCurrency = ref('IDR')
const creatingTenant = ref(false)
const createError = ref('')

const activeTenant = computed(() =>
  sessionState.tenants.find((tn) => tn.id === sessionState.activeTenantId) || null,
)

const activeStandard = computed(() =>
  activeTenant.value?.accounting_standard === 'ifrs' ? 'ifrs' : 'psak',
)

const navItems = computed(() => [
  { to: '/', label: t('navDashboard'), icon: LayoutDashboard },
  { to: '/streams', label: t('navStreams'), icon: Activity },
  { to: '/ai-review', label: t('navAiReview'), icon: Sparkles },
  { to: '/documents', label: t('navDocuments'), icon: FileText },
  { to: '/journals', label: t('navJournals'), icon: BookOpen },
  { to: '/coa', label: activeStandard.value === 'ifrs' ? t('navCoaIfrs') : t('navCoaPsak'), icon: Layers },
  { to: '/reports', label: t('navReports'), icon: FileSpreadsheet },
  { to: '/settings', label: t('navSettings'), icon: Settings },
])

function onTenantChange(event: Event): void {
  const target = event.target as HTMLSelectElement
  if (target.value) {
    switchActiveTenant(target.value)
  }
}

function onStandardPresetChange(): void {
  if (newTenantStandard.value === 'ifrs' && newTenantCurrency.value === 'IDR') {
    newTenantCurrency.value = 'USD'
  } else if (newTenantStandard.value === 'psak') {
    newTenantCurrency.value = 'IDR'
  }
}

async function toggleLocale(nextLocale: 'id' | 'en'): Promise<void> {
  if (sessionState.locale === nextLocale) return
  setLocale(nextLocale)
  if (activeTenant.value) {
    activeTenant.value.locale = nextLocale
  }
  if (sessionState.token && sessionState.activeTenantId) {
    try {
      await apiRequest('/api/v1/tenants/preferences', {
        method: 'PATCH',
        body: JSON.stringify({ locale: nextLocale }),
      })
    } catch {
      // Keep local UI preference active even if user has read-only role or offline
    }
  }
}

async function handleCreateTenant(): Promise<void> {
  if (!newTenantName.value.trim()) return
  creatingTenant.value = true
  createError.value = ''
  try {
    const chosenLocale = newTenantStandard.value === 'ifrs' ? 'en' : sessionState.locale
    const res = await apiRequest<{ data: any }>('/api/v1/tenants', {
      method: 'POST',
      body: JSON.stringify({
        name: newTenantName.value.trim(),
        npwp: newTenantNpwp.value.trim() || null,
        accounting_standard: newTenantStandard.value,
        base_currency: newTenantCurrency.value,
        locale: chosenLocale,
      }),
    })
    sessionState.tenants.push({
      id: res.data.id,
      name: res.data.name,
      slug: res.data.slug,
      npwp: res.data.npwp,
      base_currency: res.data.base_currency,
      accounting_standard: res.data.accounting_standard || newTenantStandard.value,
      locale: res.data.locale || chosenLocale,
      plan: res.data.plan || 'starter',
      subscription_status: res.data.subscription_status || 'trialing',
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
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between gap-2">
        <div class="flex items-center gap-2.5 min-w-0">
          <div class="w-8 h-8 rounded-lg bg-brand text-white flex items-center justify-center font-bold text-sm tracking-tight shrink-0">
            LL
          </div>
          <div class="min-w-0">
            <p class="text-sm font-bold text-slate-900 leading-tight truncate">Legacya Ledger</p>
            <p class="text-[11px] text-slate-500 font-medium truncate">Accounting & Stream Core</p>
          </div>
        </div>
        <span
          data-testid="active-standard-badge"
          class="text-[10px] font-semibold uppercase tracking-wider px-2 py-0.5 rounded-md bg-brand-light text-brand-dark shrink-0"
        >
          {{ activeStandard.toUpperCase() }}
        </span>
      </div>

      <!-- Active Tenant Switcher + Locale Switch -->
      <div class="p-4 border-b border-slate-200 bg-slate-50/60">
        <div class="flex items-center justify-between mb-1.5">
          <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 flex items-center gap-1">
            <Building2 class="w-3.5 h-3.5 text-brand" />
            {{ t('activeWorkspace') }}
          </span>
          <div class="flex items-center gap-2">
            <div
              data-testid="locale-switcher"
              class="inline-flex items-center rounded-lg border border-slate-200 bg-white p-0.5 text-[10px] font-bold"
            >
              <button
                type="button"
                data-testid="locale-id-btn"
                class="px-1.5 py-0.5 rounded-md transition-colors"
                :class="sessionState.locale === 'id' ? 'bg-brand text-white' : 'text-slate-500 hover:text-slate-800'"
                @click="toggleLocale('id')"
              >
                ID
              </button>
              <button
                type="button"
                data-testid="locale-en-btn"
                class="px-1.5 py-0.5 rounded-md transition-colors"
                :class="sessionState.locale === 'en' ? 'bg-brand text-white' : 'text-slate-500 hover:text-slate-800'"
                @click="toggleLocale('en')"
              >
                EN
              </button>
            </div>
            <button
              type="button"
              data-testid="new-workspace-btn"
              class="text-[11px] font-semibold text-brand hover:text-brand-dark inline-flex items-center gap-0.5"
              @click="showNewTenantModal = true"
            >
              <Plus class="w-3 h-3" />
              {{ t('newWorkspaceBtn') }}
            </button>
          </div>
        </div>
        <select
          :value="sessionState.activeTenantId"
          aria-label="Pilih Workspace Tenant"
          class="w-full text-xs font-semibold bg-white border border-slate-200 rounded-xl px-3 py-2 text-slate-800 focus:outline-none focus:ring-2 focus:ring-brand/30 focus:border-brand"
          @change="onTenantChange"
        >
          <option v-for="tn in sessionState.tenants" :key="tn.id" :value="tn.id">
            {{ tn.name }} ({{ tn.base_currency }} / {{ (tn.accounting_standard || 'psak').toUpperCase() }})
          </option>
        </select>
        <div class="mt-1.5 flex items-center justify-between text-[11px] text-slate-500">
          <span v-if="activeTenant?.npwp" class="font-mono tabular-nums truncate">
            ID: {{ activeTenant.npwp }}
          </span>
          <span v-else class="inline-flex items-center gap-1">
            <Globe class="w-3 h-3 text-slate-400" />
            {{ activeStandard === 'ifrs' ? 'IFRS Global' : 'PSAK Indonesia' }}
          </span>
          <span v-if="activeTenant?.plan" class="uppercase text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-200/70 text-slate-700">
            {{ activeTenant.plan }}
          </span>
        </div>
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
        <p class="text-slate-500 truncate text-[11px]">{{ sessionState.user?.email || 'Integer Double-Entry Ledger' }}</p>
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
        <h3 class="text-base font-bold text-slate-900">{{ t('modalCreateTitle') }}</h3>
        <p class="text-xs text-slate-500 mt-1">
          {{ t('modalCreateSubtitle') }}
        </p>

        <div v-if="createError" class="mt-3 p-3 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700">
          {{ createError }}
        </div>

        <form class="mt-4 space-y-3" @submit.prevent="handleCreateTenant">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">{{ t('companyNameLabel') }}</label>
            <input
              v-model="newTenantName"
              type="text"
              required
              placeholder="Acme Global Commerce Ltd. / PT Sinar Medika"
              class="w-full text-sm border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-brand"
            />
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1">{{ t('accountingStandardLabel') }}</label>
              <select
                v-model="newTenantStandard"
                data-testid="onboarding-standard-select"
                class="w-full text-xs font-semibold border border-slate-200 rounded-xl px-3 py-2.5 bg-white focus:outline-none focus:border-brand"
                @change="onStandardPresetChange"
              >
                <option value="psak">PSAK (Indonesia)</option>
                <option value="ifrs">IFRS (Global English)</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1">{{ t('baseCurrencyLabel') }}</label>
              <select
                v-model="newTenantCurrency"
                data-testid="onboarding-currency-select"
                class="w-full text-xs font-mono font-semibold border border-slate-200 rounded-xl px-3 py-2.5 bg-white focus:outline-none focus:border-brand"
              >
                <option value="IDR">IDR</option>
                <option value="USD">USD</option>
                <option value="SGD">SGD</option>
                <option value="EUR">EUR</option>
              </select>
            </div>
          </div>

          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">{{ t('taxIdLabel') }}</label>
            <input
              v-model="newTenantNpwp"
              type="text"
              placeholder="01.234.567.8-901.000 / EIN-99-1204"
              class="w-full text-sm font-mono border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:border-brand"
            />
          </div>
          <div class="pt-2 flex justify-end gap-2">
            <button
              type="button"
              class="px-4 py-2 rounded-xl text-xs font-semibold text-slate-600 hover:bg-slate-100"
              @click="showNewTenantModal = false"
            >
              {{ t('cancelBtn') }}
            </button>
            <button
              type="submit"
              :disabled="creatingTenant"
              class="px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white hover:bg-brand-dark disabled:opacity-50"
            >
              {{ creatingTenant ? t('provisioningBtn') : t('createWorkspaceBtn') }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>
