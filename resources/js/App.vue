<script setup lang="ts">
import { onMounted } from 'vue'
import AppShell from '@/components/AppShell.vue'
import { bootstrapWorkspaceSession } from '@/api/client'
import { sessionState } from '@/stores/session'

onMounted(() => {
  bootstrapWorkspaceSession()
})
</script>

<template>
  <div v-if="!sessionState.ready" class="min-h-screen bg-canvas flex items-center justify-center p-6">
    <div class="bg-white border border-slate-200 rounded-2xl p-6 max-w-sm w-full text-center space-y-2">
      <div class="w-8 h-8 rounded-lg bg-brand/20 mx-auto animate-pulse" />
      <p class="text-sm font-bold text-slate-900">Menyiapkan Legacya Ledger...</p>
      <p class="text-xs text-slate-500">Memverifikasi isolasi workspace & COA PSAK.</p>
    </div>
  </div>

  <div v-else-if="sessionState.error && !sessionState.activeTenantId" class="min-h-screen bg-canvas flex items-center justify-center p-6">
    <div class="bg-white border border-red-200 rounded-2xl p-6 max-w-md w-full text-center space-y-3">
      <p class="text-sm font-bold text-red-700">{{ sessionState.error }}</p>
      <button
        type="button"
        class="px-4 py-2 rounded-xl text-xs font-semibold bg-brand text-white"
        @click="bootstrapWorkspaceSession"
      >
        Coba Hubungkan Ulang
      </button>
    </div>
  </div>

  <AppShell v-else>
    <RouterView />
  </AppShell>
</template>
