# Legacya Ledger: Phase 2 Design, UI Map & Build Contract

Status: Phase 2 Design & Phase 3 Build Handoff Ready
References: [00-DISCOVERY-AND-STREAM-ARCHITECTURE.md](file:///C:/Users/user/Desktop/Legacya%20Sphere%20(Operations)/02%20-%20Projects/legacya-ledger/00-DISCOVERY-AND-STREAM-ARCHITECTURE.md), [01-PRD-AND-SCHEMA.md](file:///C:/Users/user/Desktop/Legacya%20Sphere%20(Operations)/02%20-%20Projects/legacya-ledger/01-PRD-AND-SCHEMA.md)

---

## 1. Core User Flows (Phase 2)

### Flow A: Tenant Onboarding & Stream Setup
1. User creates workspace (`POST /api/v1/tenants`) -> system seeds Indonesian **PSAK/UMKM** starter Chart of Accounts (`1xxx` to `6xxx`) and current open `fiscal_periods` row (`YYYY-MM`).
2. User generates a **Stream Source Key** (`source_app`: `legacya-pos`, `mini-erp`, or `n8n`) -> system displays the HMAC signing secret once and stores only a hash/encrypted secret.
3. User maps `event_type` (e.g., `pos.sale.completed`) to debit/credit COA rules (`Dr 1102 Bank QRIS`, `Cr 4101 Penjualan`, `Cr 2102 PPN Keluaran`).

### Flow B: Live Cross-Project Event Streaming
1. Producer (`Legacya-Pos-Ui`, `mini-erp`, or n8n) sends `POST /api/v1/streams/events` with `X-Legacya-Source`, `X-Legacya-Timestamp`, and `X-Legacya-Signature` (`HMAC-SHA256`).
2. `StreamSignatureMiddleware` verifies signature and `+-5` minute replay window (`401` on mismatch/stale).
3. `StreamIngestionService` checks `(tenant_id, idempotency_key)` in `stream_inbox`:
   - Duplicate -> returns `200 OK` (`{ "status": "duplicate_ignored" }`), zero duplicate journal lines.
   - Mapped rule found -> posts balanced `journal_entries` + `journal_lines` inside a single DB transaction, writes `ledger.posted` to `stream_outbox`.
   - No matching rule -> stores as `needs_review` in the Review Queue.
4. Frontend subscribes to `GET /api/v1/streams/feed` (SSE or cursor polling) to show live incoming transactions.

### Flow C: Gemini AI Receipt OCR & Bank Mutation Queue
1. User uploads receipt photo/PDF or bank CSV (`POST /api/v1/ai/extract-receipt` or `/api/v1/ai/categorize-transactions`).
2. `GeminiAccountingService` calls `gemini-3.5-flash-lite` (fallback `gemini-flash-lite-latest`) using `GEMINI_API_KEY` with strict JSON schema (`vendor`, `date`, `lines`, `ppn_amount`, `total`, `suggested_coa_code`, `confidence`).
3. Output is validated by PHP (`total == sum(lines) + ppn_amount`, valid `account_id` in `tenant_id`).
4. Job lands in `ai_extraction_jobs` (`completed`, never auto-posted below `0.85` confidence). Accountant reviews side-by-side and clicks **Approve & Post**, creating a balanced `journal_entries` record.

### Flow D: Financial Statements & Audit Drill-Down
1. **Laba Rugi (P&L):** Aggregates `revenue` (`4xxx`), `cogs` (`5xxx`), and `expense` (`6xxx`) over `from..to` with optional comparison range.
2. **Neraca (Balance Sheet):** Aggregates `asset` (`1xxx`), `liability` (`2xxx`), and `equity` (`3xxx` + retained/current earnings) as of `as_of`, displaying an explicit `Balanced` check (`Assets == Liabilities + Equity`).
3. Clicking any account row opens **Buku Besar (General Ledger)** filtered to `account_id`, linking back to the `source_type` (`invoice`, `bill`, `stream`, `ai_approved`).

---

## 2. UI Direction & Vue 3 Component Map

Follows Legacya's enterprise fintech light theme (established in `Legacya-Pos-Ui`):
- **Palette:** Canvas `#F6F9FC`, Card `#FFFFFF` (`border-slate-200`, `rounded-2xl`), Primary `#4A7FA7`, Text `#1E293B` / `#64748B`, Success `#22C55E`, Warning `#F59E0B`, Danger `#EF4444`.
- **Numbers:** Apply `tabular-nums` on every IDR figure, debit/credit column, and balance sheet total.
- **UX States (Mandatory):** Every page and panel implements explicit **Loading** (skeleton), **Error** (retry banner), and **Empty** (actionable CTA) states.

| Component (`resources/js/components/`) | Responsibility |
|---|---|
| `AppShell.vue` | Sidebar nav (`Dashboard`, `Stream Live`, `AI Review`, `Invoices & Bills`, `Journals`, `COA`, `Reports`, `Settings`), active tenant badge |
| `StreamFeedPanel.vue` | Real-time incoming events from `Legacya-Pos-Ui` / `mini-erp` / n8n with status pills (`posted`, `needs_review`, `failed`) |
| `AiReviewCard.vue` | Side-by-side receipt/mutation preview + Gemini extracted fields + confidence badge + 1-click Approve/Edit COA |
| `JournalBuilderDrawer.vue` | Manual double-entry journal modal enforcing live `Total Debit == Total Credit` before enabling Post |
| `FinancialStatementTable.vue` | Shared hierarchical table for Laba Rugi, Neraca, and Trial Balance with drill-down click handler |
| `TenantStreamSettings.vue` | Manage `stream_sources` secrets and `event_type -> COA` mapping rules |

---

## 3. Phase 1 Engineering & TDD Contract (Silicon Build Spec)

Build inside `C:\Users\user\Desktop\Legacya Sphere (Operations)\02 - Projects\legacya-ledger\` (Laravel 11 + Vue 3 + Tailwind v3 + Vite + Pest + Vitest) on branch `feat/phase-1-core-ledger` and open a tracked GitHub PR on `legacyasphere-id/legacya-ledger` (do not push directly to `main`).

### Mandatory Pest Invariants (RED -> GREEN -> REFACTOR)
1. **Tenant Isolation:** Tenant A cannot read, post, reverse, or view reports/streams belonging to Tenant B (`403`/`404`).
2. **Double-Entry Law:** `JournalPostingService::post()` rejects any entry where `SUM(debit) !== SUM(credit)` or any line has negative/both-nonzero debit+credit (`422`).
3. **Immutable Posted Journals & Period Lock:** Updating/deleting a `posted` journal fails (`422`); reversing creates a mirrored entry; posting into a `closed` `fiscal_periods` fails (`422`).
4. **Stream Security & Idempotency:** Invalid/expired `X-Legacya-Signature` returns `401`; replaying the same `(tenant_id, idempotency_key)` returns `200 duplicate_ignored` without duplicate ledger lines.
5. **Gemini AI Boundary:** `GeminiAccountingService` mocks verify `gemini-3.5-flash-lite` (with `gemini-flash-lite-latest` fallback), rejects malformed/unbalanced AI JSON (`failed` status), and never auto-posts `confidence < 0.85`.
6. **Balance Sheet Identity:** After posting mixed sales, purchase bills, payments, and stream events, `GET /api/v1/reports/balance-sheet` verifies `total_assets === total_liabilities + total_equity`.
