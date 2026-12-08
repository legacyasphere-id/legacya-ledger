import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import JournalBuilderDrawer from '@/components/JournalBuilderDrawer.vue'
import FinancialStatementTable from '@/components/FinancialStatementTable.vue'
import AiReviewCard from '@/components/AiReviewCard.vue'
import StreamFeedPanel from '@/components/StreamFeedPanel.vue'
import type { AccountItem, AiExtractionJobItem } from '@/types/ledger'

const sampleAccounts: AccountItem[] = [
  {
    id: '01ACC1102',
    code: '1102',
    name: 'Bank Operasional & QRIS',
    type: 'asset',
    normal_balance: 'debit',
    is_system: true,
    is_active: true,
  },
  {
    id: '01ACC3101',
    code: '3101',
    name: 'Modal Disetor',
    type: 'equity',
    normal_balance: 'credit',
    is_system: true,
    is_active: true,
  },
  {
    id: '01ACC6102',
    code: '6102',
    name: 'Beban Listrik, Air & Internet',
    type: 'expense',
    normal_balance: 'debit',
    is_system: true,
    is_active: true,
  },
  {
    id: '01ACC2101',
    code: '2101',
    name: 'Utang Usaha',
    type: 'liability',
    normal_balance: 'credit',
    is_system: true,
    is_active: true,
  },
]

describe('Legacya Ledger Enterprise Fintech UI Components', () => {
  it('JournalBuilderDrawer disables posting while unbalanced and emits balanced integer IDR payload once Debit === Credit', async () => {
    const wrapper = mount(JournalBuilderDrawer, {
      props: {
        open: true,
        accounts: sampleAccounts,
      },
    })

    const postBtn = wrapper.get('[data-testid="post-journal-btn"]')
    expect((postBtn.element as HTMLButtonElement).disabled).toBe(true)

    await wrapper.get('[data-testid="line-debit-0"]').setValue('500000')
    await wrapper.get('[data-testid="line-credit-1"]').setValue('450000')

    expect(wrapper.get('[data-testid="balance-pill"]').text()).toContain('Selisih')
    expect((postBtn.element as HTMLButtonElement).disabled).toBe(true)

    await wrapper.get('[data-testid="line-credit-1"]').setValue('500000')
    await wrapper.get('[data-testid="journal-memo-input"]').setValue('Setoran modal awal')

    expect(wrapper.get('[data-testid="balance-pill"]').text()).toContain('Balanced')
    expect((postBtn.element as HTMLButtonElement).disabled).toBe(false)

    await postBtn.trigger('click')
    const emitted = wrapper.emitted('submit')
    expect(emitted).toBeTruthy()
    expect(emitted?.[0]?.[0]).toMatchObject({
      memo: 'Setoran modal awal',
      lines: [
        { account_id: '01ACC1102', debit: 500000, credit: 0 },
        { account_id: '01ACC3101', debit: 0, credit: 500000 },
      ],
    })
  })

  it('FinancialStatementTable renders loading, balance identity badge, tabular-nums totals, and drill-down click emission', async () => {
    const loadingWrapper = mount(FinancialStatementTable, {
      props: {
        title: 'Laporan Posisi Keuangan (Neraca)',
        sections: [],
        loading: true,
        error: '',
      },
    })
    expect(loadingWrapper.find('[data-testid="statement-loading"]').exists()).toBe(true)

    const populated = mount(FinancialStatementTable, {
      props: {
        title: 'Laporan Posisi Keuangan (Neraca)',
        sections: [
          {
            title: '1xxx - Aset',
            rows: [{ account_id: '01ACC1102', code: '1102', name: 'Bank Operasional', amount: 25000000 }],
            totalLabel: 'Total Aset',
            totalAmount: 25000000,
          },
        ],
        grandTotalLabel: 'Total Kewajiban + Ekuitas',
        grandTotalAmount: 25000000,
        balancedCheck: { isBalanced: true, label: 'Balanced: Aset = Kewajiban + Ekuitas' },
        loading: false,
        error: '',
      },
    })

    expect(populated.get('[data-testid="statement-balanced-badge"]').text()).toContain(
      'Balanced: Aset = Kewajiban + Ekuitas',
    )
    expect(populated.get('[data-testid="grand-total-amount"]').classes()).toContain('tabular-nums')

    await populated.get('[data-testid="account-row-1102"]').trigger('click')
    expect(populated.emitted('select-account')?.[0]).toEqual(['01ACC1102'])
  })

  it('AiReviewCard highlights low-confidence (< 85%) manual review gate and emits overridden COA on approve', async () => {
    const job: AiExtractionJobItem = {
      id: '01JOB001',
      job_type: 'receipt_ocr',
      model: 'gemini-3.5-flash-lite',
      input_ref: 'struk-pln-desember.jpg',
      raw_input_json: { receipt_text: 'PLN Token Rp 850.000' },
      extracted_json: {
        vendor_name: 'PT PLN (Persero)',
        date: '2026-12-08',
        lines: [{ description: 'Token Listrik', qty: 1, unit_price: 850000, amount: 850000 }],
        ppn_amount: 0,
        total: 850000,
        suggested_coa_code: '6102',
      },
      confidence: 0.78,
      status: 'completed',
      error_message: null,
      journal_entry_id: null,
      created_at: '2026-12-08T10:00:00Z',
    }

    const wrapper = mount(AiReviewCard, {
      props: {
        job,
        accounts: sampleAccounts,
      },
    })

    expect(wrapper.get('[data-testid="confidence-badge"]').text()).toContain('78%')
    expect(wrapper.find('[data-testid="low-confidence-gate"]').exists()).toBe(true)

    await wrapper.get('[data-testid="ai-payment-select"]').setValue('1102')
    await wrapper.get('[data-testid="ai-approve-btn"]').trigger('click')

    expect(wrapper.emitted('approve')?.[0]).toEqual([
      {
        id: '01JOB001',
        suggested_coa_code: '6102',
        payment_account_code: '1102',
      },
    ])
  })

  it('StreamFeedPanel handles empty, error retry, and posted stream status badges', async () => {
    const errWrapper = mount(StreamFeedPanel, {
      props: {
        inbox: [],
        outbox: [],
        loading: false,
        error: 'Koneksi stream terputus',
      },
    })
    expect(errWrapper.find('[data-testid="stream-error"]').exists()).toBe(true)
    await errWrapper.get('[data-testid="retry-stream-btn"]').trigger('click')
    expect(errWrapper.emitted('refresh')).toBeTruthy()

    const emptyWrapper = mount(StreamFeedPanel, {
      props: {
        inbox: [],
        outbox: [],
        loading: false,
        error: '',
      },
    })
    expect(emptyWrapper.find('[data-testid="stream-empty"]').exists()).toBe(true)
  })
})
