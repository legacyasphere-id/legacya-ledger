# Legacya Ledger: Phase 0 Discovery & Modular Stream Architecture

Status: Phase 0 & Phase 1 Architecture Draft (ready for founder review)
Project Type: Type E (Multi-Tenant SaaS) + Type C (AI-Native) + Type D (Event Streaming)
Stack: Laravel 11 (PHP 8.3) + Vue 3 (`<script setup>`, Tailwind v3) + MySQL 8+ (or Neon Postgres) + Gemini API (`gemini-3.5-flash-lite`)

---

## 1. Phase 0 Discovery

### Problem
Indonesian SMEs (UMKM, clinics, F&B, trading businesses) use Accurate Online or spreadsheets for bookkeeping, invoices, inventory, and tax reporting, but Accurate is a heavy monolith that forces every operation into one rigid UI and charges per database/module add-on. Meanwhile, Legacya Sphere already builds focused standalone apps (`Legacya-Pos-Ui`, `mini-erp` / InventoryOS, `founderos-dashboard`), so building another all-in-one monolith would duplicate code and slow down shipping.

### Core Architectural Decision (Separate Projects + Data Streaming)
Instead of building one giant Accurate clone, split the platform into **independent, single-purpose projects** connected by an **event-driven data stream** (`Outbox -> Signed Webhook / Stream Bus -> Idempotent Ledger Consumer`):

```mermaid
flowchart LR
  POS["Legacya-Pos-Ui (Sales & Orders)"] -->|"sale.completed (Webhook/Stream)"| BUS["Legacya Stream Bus / n8n"]
  INV["mini-erp / Inventory (Stock & PO)"] -->|"stock.adjusted / po.received"| BUS
  AI["Gemini AI Ingest (OCR & Classify)"] -->|"document.extracted (gemini-3.5-flash-lite)"| BUS
  BANK["Bank Mutasi / Payment Webhook"] -->|"payment.settled"| BUS
  BUS -->|"Signed JSON + Idempotency Key"| LEDGER["Legacya Ledger Core (Accounting SaaS)"]
  LEDGER -->|"ledger.posted / report.ready"| DASH["FounderOS / Client Portal"]
```

### Why Separate Projects + Streaming Wins
1. **Zero Monolith Coupling:** POS (`Legacya-Pos-Ui`), Inventory (`mini-erp`), and Accounting (`legacya-ledger`) deploy, scale, and fail independently.
2. **Client Flexibility:** A clinic only needing invoicing + Laba Rugi uses `legacya-ledger` + `Gemini AI Ingest` without paying for or seeing warehouse/POS screens; a restaurant connects `Legacya-Pos-Ui` to stream daily sales journals automatically.
3. **Audit-Safe AI Boundary:** Gemini (`gemini-3.5-flash-lite`) handles unstructured inputs (receipt photos, PDF supplier invoices, CSV bank statements, natural-language queries) and emits structured **draft** events. Deterministic Laravel ledger rules validate `SUM(debit) == SUM(credit)` before anything posts.

---

## 2. Ecosystem Project Map

| Project | Ownership / Status | Responsibility | Stream Role |
|---|---|---|---|
| `legacya-ledger` (New) | Core Accounting SaaS (Laravel 11 + Vue 3) | Multi-tenant COA, Double-Entry Journal, General Ledger, AP/AR Invoices, Cash/Bank, Laba Rugi / Neraca / Arus Kas | **Consumer & Source of Truth** for financial state |
| `legacya-ai-ingest` (or Ledger AI Worker) | Gemini API Service (`gemini-3.5-flash-lite`) | Receipt/Faktur OCR, Bank Mutation Auto-Categorization, Natural-Language Cashflow Q&A | **Producer** of `ai.journal_suggested` events |
| `Legacya-Pos-Ui` | Existing (React/Vite) | Cashier orders, discounts, daily shift close | **Producer** of `pos.shift_closed` / `sale.paid` |
| `mini-erp` (InventoryOS) | Existing (needs DB restore) | SKU stock movements, PO receiving, COGS (HPP) valuation | **Producer** of `inventory.cogs_posted` / `po.received` |
| `n8n` / Stream Relay | Type D Automation Layer | Retries, dead-letter alerts (WA/Telegram), scheduled daily closing summaries | **Router / Dead-Letter Handler** |

---

## 3. Data Streaming Contract (How Projects Talk)

Every cross-project event follows one uniform envelope so `legacya-ledger` never parses bespoke app formats inside controllers:

```json
{
  "event_id": "01JEX9K2M4N8P7Q6R5S4T3V2W1",
  "event_type": "pos.sale.completed",
  "schema_version": "1.0",
  "tenant_id": "ten_01JEX...",
  "source_app": "legacya-pos",
  "occurred_at": "2026-12-08T10:30:00+07:00",
  "idempotency_key": "pos:order:INV-20261208-0042",
  "payload": {
    "external_ref": "INV-20261208-0042",
    "currency": "IDR",
    "subtotal": 250000,
    "tax_ppn": 27500,
    "total": 277500,
    "payment_method": "qris",
    "lines": [
      { "sku": "MENU-01", "name": "Kopi Susu", "qty": 5, "unit_price": 50000, "cogs_amount": 90000 }
    ]
  }
}
```

### Transport & Reliability Rules
1. **Authentication:** Every stream request carries `X-Legacya-Source`, `X-Legacya-Timestamp`, and `X-Legacya-Signature` (`HMAC-SHA256` over `timestamp + "." + raw_body` using a per-source secret). Replay window: `+-5` minutes.
2. **Idempotency:** `stream_inbox` enforces a unique index on `(tenant_id, idempotency_key)`. Duplicate deliveries return `200 OK` with `{ "status": "duplicate_ignored" }` without double-posting journals.
3. **Outbox Pattern:** Outbound events from `legacya-ledger` (e.g., `invoice.overdue`, `journal.posted`, `period.closed`) write to `stream_outbox` inside the same DB transaction as the business write, then a queued worker dispatches them with exponential backoff (`10s`, `1m`, `5m`, `30m`).
4. **Live UI Stream:** Frontend dashboards receive real-time ledger updates via **SSE** (Server-Sent Events) or Laravel Reverb / polling cursor (`?after_event_id=...`) without heavy WebSocket setup on Phase 1.

---

## 4. Gemini API Role (`GEMINI_API_KEY`, Free Tier)

Saved in OpenBot Vault as `GEMINI_API_KEY` (verified on `gemini-3.5-flash-lite` and `gemini-flash-lite-latest`).

### Where Gemini Runs (and Where It Never Runs)
- **Allowed (AI Extraction & Suggestion):**
  1. **Receipt / Supplier Bill OCR:** Image/PDF -> strict JSON (`vendor_name`, `date`, `line_items`, `ppn_amount`, `total`, `confidence`).
  2. **Bank Mutation Categorization:** Bank CSV/mutasi descriptions (e.g., `"TRSF E-BANKING DB PLN TOKEN"`) -> suggested COA code (e.g., `6102 - Beban Listrik & Air`) + confidence score.
  3. **Financial Copilot (Read-Only):** Answers `"Berapa laba bersih bulan November vs Oktober?"` using pre-aggregated SQL summary JSON passed in context (never generating raw SQL from user prompts).
- **Forbidden (100% Deterministic):**
  - Journal balancing (`SUM(debit) == SUM(credit)` in integer **IDR** / minor units).
  - COGS / HPP calculation, PPN 11% / PPh 23 math, trial balance, and period closing locks.
  - Auto-posting low-confidence AI drafts (`confidence < 0.85` always lands in `Review Queue` for 1-click user approval).
