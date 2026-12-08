export interface TenantSummary {
  id: string
  name: string
  slug: string
  npwp: string | null
  base_currency: string
  role?: string
}

export interface AccountItem {
  id: string
  code: string
  name: string
  type: 'asset' | 'liability' | 'equity' | 'revenue' | 'cogs' | 'expense'
  normal_balance: 'debit' | 'credit'
  is_system: boolean
  is_active: boolean
  total_debit?: number
  total_credit?: number
  balance?: number
}

export interface JournalLineItem {
  id?: string
  account_id: string
  account_code?: string
  account_name?: string
  description?: string | null
  debit: number
  credit: number
}

export interface JournalEntryItem {
  id: string
  entry_no: string
  entry_date: string
  source_type: string
  source_id: string | null
  stream_event_id?: string | null
  memo: string | null
  status: 'draft' | 'posted' | 'reversed'
  reversal_of_id: string | null
  reversed_by_id: string | null
  posted_at: string | null
  total_debit: number
  total_credit: number
  lines: JournalLineItem[]
}

export interface ContactItem {
  id: string
  kind: 'customer' | 'vendor' | 'both'
  name: string
  email: string | null
  phone_e164: string | null
  npwp: string | null
}

export interface DocumentItem {
  id: string
  kind: 'sales_invoice' | 'purchase_bill'
  doc_no: string
  contact_id: string
  contact?: ContactItem
  issue_date: string
  due_date: string
  account_id: string | null
  subtotal: number
  tax_amount: number
  total: number
  paid_amount: number
  status: 'draft' | 'posted' | 'partial' | 'paid' | 'void'
  journal_entry_id: string | null
  lines?: Array<{
    id: string
    description: string
    qty: number
    unit_price: number
    line_total: number
  }>
}

export interface StreamInboxItem {
  id: string
  source_app: string
  event_type: string
  external_event_id: string | null
  idempotency_key: string
  payload_json: Record<string, unknown>
  status: 'received' | 'processed' | 'needs_review' | 'failed'
  journal_entry_id: string | null
  error_message: string | null
  received_at: string
  processed_at: string | null
}

export interface StreamOutboxItem {
  id: string
  event_type: string
  aggregate_id: string
  payload_json: Record<string, unknown>
  status: 'pending' | 'delivered' | 'dead_letter'
  attempts: number
  created_at: string
}

export interface AiExtractionJobItem {
  id: string
  job_type: 'receipt_ocr' | 'bank_categorize' | 'qa_query'
  model: string
  input_ref: string
  raw_input_json: Record<string, unknown> | null
  extracted_json: Record<string, any> | null
  confidence: number | null
  status: 'queued' | 'completed' | 'approved' | 'rejected' | 'failed'
  error_message: string | null
  journal_entry_id: string | null
  created_at: string
}

export interface StatementSection {
  title: string
  rows: Array<{
    account_id?: string
    code?: string
    name: string
    amount: number
  }>
  totalLabel: string
  totalAmount: number
}
