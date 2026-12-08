import { createRouter, createWebHistory } from 'vue-router'
import DashboardView from '@/views/DashboardView.vue'
import StreamLiveView from '@/views/StreamLiveView.vue'
import AiReviewView from '@/views/AiReviewView.vue'
import DocumentsView from '@/views/DocumentsView.vue'
import JournalsView from '@/views/JournalsView.vue'
import CoaView from '@/views/CoaView.vue'
import ReportsView from '@/views/ReportsView.vue'
import SettingsView from '@/views/SettingsView.vue'

export const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', name: 'dashboard', component: DashboardView },
    { path: '/streams', name: 'streams', component: StreamLiveView },
    { path: '/ai-review', name: 'ai-review', component: AiReviewView },
    { path: '/documents', name: 'documents', component: DocumentsView },
    { path: '/journals', name: 'journals', component: JournalsView },
    { path: '/coa', name: 'coa', component: CoaView },
    { path: '/reports', name: 'reports', component: ReportsView },
    { path: '/settings', name: 'settings', component: SettingsView },
  ],
})
