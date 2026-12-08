import { sessionState } from '@/stores/session'

const dictionary = {
  id: {
    activeWorkspace: 'Workspace Aktif',
    newWorkspaceBtn: 'Baru',
    navDashboard: 'Dashboard',
    navStreams: 'Stream Live',
    navAiReview: 'AI Review',
    navDocuments: 'Faktur & Tagihan',
    navJournals: 'Jurnal Umum',
    navCoaPsak: 'COA (PSAK)',
    navCoaIfrs: 'COA (IFRS)',
    navReports: 'Laporan Keuangan',
    navSettings: 'Pengaturan',
    modalCreateTitle: 'Buat Workspace Perusahaan Baru',
    modalCreateSubtitle:
      'Pilih standar akuntansi PSAK (Indonesia) atau IFRS (Global English) beserta aturan mapping stream otomatis.',
    companyNameLabel: 'Nama Perusahaan / Entitas',
    accountingStandardLabel: 'Standar Akuntansi & COA',
    baseCurrencyLabel: 'Mata Uang Dasar',
    taxIdLabel: 'NPWP / Tax ID (Opsional)',
    cancelBtn: 'Batal',
    createWorkspaceBtn: 'Buat Workspace',
    provisioningBtn: 'Menyiapkan COA...',
    reportsTitlePsak: 'Laporan Keuangan Real-Time (PSAK)',
    reportsTitleIfrs: 'Real-Time Financial Statements (IFRS)',
    reportsSubtitle:
      'Klik akun mana pun pada Laba Rugi atau Neraca untuk menelusuri mutasi Buku Besar (General Ledger).',
    exportCsvBtn: 'Ekspor CSV',
    exportPdfBtn: 'Ekspor PDF',
    journalsTitle: 'Jurnal Umum & Jurnal Berulang',
    journalsSubtitle:
      'Jurnal berstatus posted bersifat immutable. Gunakan reversal untuk koreksi atau jadwalkan jurnal berulang.',
    manualJournalBtn: 'Buat Jurnal Manual',
    recurringTabBtn: 'Template Berulang',
    settingsTitle: 'Pengaturan Stream HMAC, Outbound Webhook, Periode & Paket',
    settingsSubtitle:
      'Kelola signing secret masuk/keluar, sinkronisasi rule COA, kunci periode fiskal, dan status paket SaaS.',
    streamLiveTitle: 'Stream Live Bus (Inbound & Outbound)',
    streamLiveSubtitle:
      'Konsumsi event idempoten ke jurnal double-entry dan kirim webhook ledger.posted keluar bertanda tangan HMAC.',
  },
  en: {
    activeWorkspace: 'Active Workspace',
    newWorkspaceBtn: 'New',
    navDashboard: 'Dashboard',
    navStreams: 'Stream Live',
    navAiReview: 'AI Review',
    navDocuments: 'Invoices & Bills',
    navJournals: 'Journals',
    navCoaPsak: 'COA (PSAK)',
    navCoaIfrs: 'COA (IFRS)',
    navReports: 'Financial Reports',
    navSettings: 'Settings',
    modalCreateTitle: 'Create New Company Workspace',
    modalCreateSubtitle:
      'Automatically provisions either IFRS (Global English) or PSAK (Indonesia) Chart of Accounts and stream rules.',
    companyNameLabel: 'Company / Legal Entity Name',
    accountingStandardLabel: 'Accounting Standard & COA Preset',
    baseCurrencyLabel: 'Base Currency',
    taxIdLabel: 'Tax ID / NPWP (Optional)',
    cancelBtn: 'Cancel',
    createWorkspaceBtn: 'Create Workspace',
    provisioningBtn: 'Provisioning COA...',
    reportsTitlePsak: 'Real-Time Financial Statements (PSAK)',
    reportsTitleIfrs: 'Real-Time Financial Statements (IFRS)',
    reportsSubtitle:
      'Click any account row on Profit & Loss or Balance Sheet to drill down into General Ledger movements.',
    exportCsvBtn: 'Export CSV',
    exportPdfBtn: 'Export PDF',
    journalsTitle: 'General Journal & Recurring Schedules',
    journalsSubtitle:
      'Posted entries are immutable. Use reversal entries for adjustments or automate recurring accruals.',
    manualJournalBtn: 'New Manual Journal',
    recurringTabBtn: 'Recurring Templates',
    settingsTitle: 'Stream Security, Outbound Webhooks, Fiscal Locks & Billing',
    settingsSubtitle:
      'Manage inbound/outbound HMAC secrets, starter COA rule sync, fiscal period locks, and SaaS plan readiness.',
    streamLiveTitle: 'Stream Live Bus (Inbound & Outbound)',
    streamLiveSubtitle:
      'Ingest idempotent operational events into double-entry journals and dispatch HMAC-signed outbound webhooks.',
  },
} as const

export type TranslationKey = keyof (typeof dictionary)['id']

export function t(key: TranslationKey): string {
  const lang = sessionState.locale === 'en' ? 'en' : 'id'
  return dictionary[lang][key]
}
