# Legacya Ledger: Phase 1 PRD & Multi-Tenant Schema

Scope: Core Accounting SaaS (`legacya-ledger`) + Stream Ingestion API + Gemini AI Categorization Worker
Standard: Legacya Sphere Unified Framework (`CLAUDE.md`, Type E + Type C)

---

## 1. Phase 1 MVP Capabilities (Accurate Core, Decoupled)

### A. Multi-Tenant Foundation (Day-One Isolation)
- Every business table includes `tenant_id` (UUID/ULID) indexed as the leading key.
- Global Laravel scope + `EnsureTenantAccess` middleware prevents cross-tenant reads/writes.
- Roles per tenant: `owner`, `accountant`, `staff` (view/upload receipts only), `api_stream` (machine token).

### B. Chart of Accounts (COA) & Double-Entry Ledger
- Default Indonesian **PSAK / UMKM** starter COA seeded on tenant creation:
  - `1xxx` Aset (Kas, Bank BCA/Mandiri, Piutang Usaha, Persediaan, PPN Masukan)
  - `2xxx` Kewajiban (Utang Usaha, PPN Keluaran, Utang Pajak PPh)
  - `3xxx` Ekuitas (Modal Disetor, Laba Ditahan)
  - `4xxx` Pendapatan (Penjualan, Pendapatan Lainnya)
  - `5xxx` HPP / Beban Pokok Penjualan
  - `6xxx` Beban Operasional (Gaji, Sewa, Listrik/Internet, Marketing, Penyusutan)
- **Immutable Journals:** Posted `journal_entries` cannot be edited or deleted. Corrections create a reversing entry (`reversal_of_id`) + replacement entry for full audit trail.
- All monetary values stored as signed `BIGINT` (`amount_idr` in whole Rupiah, or `amount_minor` for multi-currency).

### C. Invoicing (Sales AR & Purchase AP) + Cash/Bank
- **Sales Invoices:** Draft -> Sent -> Partial Paid -> Paid -> Void. Generates automatic journal entries (`Dr Piutang / Cr Pendapatan + Cr PPN Keluaran`) upon posting.
- **Purchase Bills:** Draft -> Approved -> Paid. Supports uploading supplier bill image/PDF -> Gemini OCR prefill.
- **Cash & Bank Reconciliation:** Import CSV mutasi or stream payment events -> Gemini suggests matching COA or open invoice -> 1-click reconcile.

### D. Accurate-Grade Financial Reports (Real-Time SQL)
1. **Laba Rugi (Profit & Loss):** Date-range + period comparison (`MoM` / `YoY`).
2. **Neraca (Balance Sheet):** `Assets == Liabilities + Equity` verified as an automated invariant check.
3. **Arus Kas (Cash Flow Summary):** Operating, Investing, Financing inflows/outflows.
4. **Buku Besar & Neraca Saldo (General Ledger & Trial Balance):** Per-account drill-down back to source invoice or stream event.

### E. Stream Ingestion & AI Review Queue
- External apps (`Legacya-Pos-Ui`, `mini-erp`, n8n) send signed events to `POST /api/v1/streams/events`.
- Tenant-configurable **Mapping Rules** translate incoming `event_type` (e.g., `pos.sale.completed`) into deterministic journal templates (e.g., `Dr 1102 Bank QRIS`, `Cr 4101 Penjualan`, `Cr 2102 PPN Keluaran`).
- Unmapped or AI-parsed events enter `ai_suggestions` (`pending_review`) until approved or auto-posted above threshold.

---

## 2. Core Database Schema (MySQL 8+)

```sql
-- 1. Tenants & Memberships
CREATE TABLE tenants (
  id CHAR(26) PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(80) NOT NULL UNIQUE,
  npwp VARCHAR(30) NULL,
  base_currency CHAR(3) NOT NULL DEFAULT 'IDR',
  fiscal_year_start_month TINYINT NOT NULL DEFAULT 1,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
);

-- 2. Chart of Accounts
CREATE TABLE accounts (
  id CHAR(26) PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(120) NOT NULL,
  type ENUM('asset','liability','equity','revenue','cogs','expense') NOT NULL,
  normal_balance ENUM('debit','credit') NOT NULL,
  parent_id CHAR(26) NULL,
  is_system BOOLEAN NOT NULL DEFAULT FALSE,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  UNIQUE KEY uq_accounts_tenant_code (tenant_id, code),
  INDEX idx_accounts_tenant_type (tenant_id, type)
);

-- 3. Accounting Periods (Locking)
CREATE TABLE fiscal_periods (
  id CHAR(26) PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  period_ym CHAR(7) NOT NULL, -- e.g. '2026-12'
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  closed_at TIMESTAMP NULL,
  closed_by CHAR(26) NULL,
  UNIQUE KEY uq_period_tenant (tenant_id, period_ym)
);

-- 4. Double-Entry Journal Header (Immutable once posted)
CREATE TABLE journal_entries (
  id CHAR(26) PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  entry_no VARCHAR(40) NOT NULL,
  entry_date DATE NOT NULL,
  source_type VARCHAR(40) NOT NULL, -- 'manual','invoice','bill','stream','ai_approved'
  source_id CHAR(26) NULL,
  stream_event_id CHAR(26) NULL,
  memo VARCHAR(255) NULL,
  status ENUM('draft','posted','reversed') NOT NULL DEFAULT 'draft',
  reversal_of_id CHAR(26) NULL,
  posted_at TIMESTAMP NULL,
  created_by CHAR(26) NULL,
  UNIQUE KEY uq_journal_tenant_no (tenant_id, entry_no),
  INDEX idx_journal_tenant_date (tenant_id, entry_date, status)
);

-- 5. Journal Lines (Sum of debit must equal sum of credit)
CREATE TABLE journal_lines (
  id CHAR(26) PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  journal_entry_id CHAR(26) NOT NULL,
  account_id CHAR(26) NOT NULL,
  contact_id CHAR(26) NULL,
  description VARCHAR(255) NULL,
  debit BIGINT NOT NULL DEFAULT 0,
  credit BIGINT NOT NULL DEFAULT 0,
  INDEX idx_jlines_tenant_account (tenant_id, account_id),
  INDEX idx_jlines_entry (journal_entry_id)
);

-- 6. Contacts (Customers & Vendors)
CREATE TABLE contacts (
  id CHAR(26) PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  kind ENUM('customer','vendor','both') NOT NULL,
  name VARCHAR(150) NOT NULL,
  email VARCHAR(150) NULL,
  phone_e164 VARCHAR(30) NULL,
  npwp VARCHAR(30) NULL,
  INDEX idx_contacts_tenant_kind (tenant_id, kind)
);

-- 7. Invoices & Bills (AR / AP)
CREATE TABLE documents (
  id CHAR(26) PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  kind ENUM('sales_invoice','purchase_bill') NOT NULL,
  doc_no VARCHAR(40) NOT NULL,
  contact_id CHAR(26) NOT NULL,
  issue_date DATE NOT NULL,
  due_date DATE NOT NULL,
  subtotal BIGINT NOT NULL DEFAULT 0,
  tax_amount BIGINT NOT NULL DEFAULT 0,
  total BIGINT NOT NULL DEFAULT 0,
  paid_amount BIGINT NOT NULL DEFAULT 0,
  status ENUM('draft','posted','partial','paid','void') NOT NULL DEFAULT 'draft',
  journal_entry_id CHAR(26) NULL,
  external_ref VARCHAR(100) NULL,
  UNIQUE KEY uq_doc_tenant_no (tenant_id, kind, doc_no),
  INDEX idx_doc_tenant_due (tenant_id, kind, status, due_date)
);

-- 8. Stream Inbox (Idempotent Event Consumer)
CREATE TABLE stream_inbox (
  id CHAR(26) PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  source_app VARCHAR(50) NOT NULL,
  event_type VARCHAR(80) NOT NULL,
  idempotency_key VARCHAR(160) NOT NULL,
  payload_json JSON NOT NULL,
  status ENUM('received','processed','needs_review','failed') NOT NULL DEFAULT 'received',
  journal_entry_id CHAR(26) NULL,
  error_message VARCHAR(500) NULL,
  received_at TIMESTAMP NOT NULL,
  processed_at TIMESTAMP NULL,
  UNIQUE KEY uq_inbox_idempotency (tenant_id, idempotency_key),
  INDEX idx_inbox_status (tenant_id, status, received_at)
);

-- 9. Stream Outbox (Reliable Event Producer)
CREATE TABLE stream_outbox (
  id CHAR(26) PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  event_type VARCHAR(80) NOT NULL,
  aggregate_id CHAR(26) NOT NULL,
  payload_json JSON NOT NULL,
  status ENUM('pending','delivered','dead_letter') NOT NULL DEFAULT 'pending',
  attempts TINYINT NOT NULL DEFAULT 0,
  next_attempt_at TIMESTAMP NOT NULL,
  created_at TIMESTAMP NOT NULL,
  INDEX idx_outbox_dispatch (status, next_attempt_at)
);

-- 10. Gemini AI Extraction & Categorization Jobs
CREATE TABLE ai_extraction_jobs (
  id CHAR(26) PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  job_type ENUM('receipt_ocr','bank_categorize','qa_query') NOT NULL,
  model VARCHAR(60) NOT NULL DEFAULT 'gemini-3.5-flash-lite',
  input_ref VARCHAR(255) NOT NULL,
  extracted_json JSON NULL,
  confidence DECIMAL(4,3) NULL,
  status ENUM('queued','completed','approved','rejected','failed') NOT NULL DEFAULT 'queued',
  created_at TIMESTAMP NOT NULL,
  INDEX idx_ai_jobs_tenant (tenant_id, status, created_at)
);
```

---

## 3. API Surface (v1)

- **Tenant & COA:** `GET /api/v1/accounts`, `POST /api/v1/accounts`
- **Journals & Posting:** `GET /api/v1/journals`, `POST /api/v1/journals` (validates `SUM(debit) == SUM(credit)` and open fiscal period), `POST /api/v1/journals/{id}/reverse`
- **Invoices & Bills:** `POST /api/v1/documents`, `POST /api/v1/documents/{id}/post`, `POST /api/v1/documents/{id}/payments`
- **Reports:** `GET /api/v1/reports/profit-loss`, `GET /api/v1/reports/balance-sheet`, `GET /api/v1/reports/cash-flow`, `GET /api/v1/reports/trial-balance`
- **Data Stream Endpoints:**
  - `POST /api/v1/streams/events` (HMAC-SHA256 verified + idempotent consumer)
  - `GET /api/v1/streams/feed` (SSE or cursor-paginated feed for downstream dashboards / n8n)
  - `POST /api/v1/streams/rules` (map `event_type` -> debit/credit COA template)
- **Gemini AI Endpoints (`GEMINI_API_KEY`):**
  - `POST /api/v1/ai/extract-receipt` (queues or runs `gemini-3.5-flash-lite` structured JSON extraction -> creates draft `purchase_bill` or `ai_extraction_job`)
  - `POST /api/v1/ai/categorize-transactions` (batch bank CSV classification -> Review Queue)
  - `POST /api/v1/ai/ask-ledger` (read-only cashflow & P&L Q&A over pre-aggregated SQL metrics)

---

## 4. Suggested Build Sequence (Superpowers + TDD)

1. **Repo 1 (`legacya-ledger`):** Laravel 11 + MySQL 8 + Vue 3 scaffold, `tenant_id` middleware, PSAK COA seeder, double-entry `JournalPostingService` with Pest invariant tests (`Assets == Liabilities + Equity`, zero imbalance allowed).
2. **Stream Bus + First Connector:** Implement `POST /api/v1/streams/events` + `stream_inbox` + `stream_outbox`, then connect **one** real producer (`Legacya-Pos-Ui` shift/order webhook or n8n test stream).
3. **Gemini AI Worker (`gemini-3.5-flash-lite`):** Receipt OCR + bank mutation categorizer feeding `ai_extraction_jobs` -> Review Queue -> 1-click post.
4. **Inventory Connector (`mini-erp`):** Restore `mini-erp` DB and stream `po.received` / `cogs.posted` events into `legacya-ledger`.
