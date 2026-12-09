# Legacya Ledger

Modular multi-tenant double-entry accounting SaaS built for both Indonesian SMEs (`PSAK/UMKM`) and international entities (`IFRS` English preset) that consumes and dispatches signed real-time transaction streams across Legacya Sphere apps (`Legacya-Pos-Ui`, `mini-erp`, `n8n`) and extracts receipts/bank mutations via Gemini AI (`gemini-3.5-flash-lite` with `gemini-flash-lite-latest` fallback).

## Architecture & Core Invariants

- **Stack**: Laravel 11 (PHP 8.3), Vue 3 (`<script setup>` + TypeScript), Tailwind CSS v3, Vite 5, Pest 3, and Vitest 2.
- **Day-One Multi-Tenant Isolation & RBAC**: Every domain table carries `tenant_id` (ULID) enforced by `BelongsToTenant` global scopes, `EnsureTenantAccess` (`X-Tenant-Id` + active `tenant_memberships`), and `EnsureTenantRole` (`owner`, `accountant`, `staff`, `api_stream`).
- **Deterministic Double-Entry Law**: `JournalPostingService` enforces integer currency balancing (`SUM(debit) === SUM(credit)`), mutually exclusive debit/credit lines, immutable `posted` journals (corrections via mirrored `reversal` entries only), and `fiscal_periods` period locks.
- **Inbound & Outbound HMAC Event Streams**:
  - Inbound `POST /api/v1/streams/events` verifies `HMAC-SHA256` signatures (`X-Legacya-Source`, `X-Legacya-Timestamp`, `X-Legacya-Signature`) within a `+-5` minute replay window and deduplicates `(tenant_id, idempotency_key)` in `stream_inbox`.
  - Outbound `StreamOutboxDispatcherService` (`php artisan ledger:dispatch-outbox` and `POST /api/v1/streams/outbox/dispatch`) signs `stream_outbox` payloads to tenant `StreamSubscription` webhooks with `HMAC-SHA256`, exponential backoff (`pending -> delivered | dead_letter`), manual retry, and SSRF guardrails blocking loopback, private RFC1918, and cloud metadata IPs.
- **Global IFRS / PSAK Presets & Idempotent Rule Sync**: Supports `accounting_standard` (`psak` or `ifrs`), workspace `locale` switching (`id` | `en`), and idempotent starter stream rule backfilling (`php artisan ledger:sync-starter-rules` and automatic sync on demo bootstrap).
- **Recurring Journals & CSV/PDF Report Exports**: `RecurringJournalService` (`php artisan ledger:run-recurring`) posts scheduled balanced accruals across open fiscal periods; `ReportExportService` (`GET /api/v1/reports/{report}/export?format=csv|pdf`) exports tenant-isolated `profit-loss`, `balance-sheet`, `trial-balance`, `general-ledger`, and `cash-flow` statements with CSV formula-injection defense and zero-dependency PDF 1.4 rendering.
- **SaaS Billing Readiness**: `POST /api/v1/billing/webhook` verifies `HMAC-SHA256` signatures for Lemon Squeezy (`X-Signature`) and Stripe (`Stripe-Signature`) adapters with idempotency deduplication and optional plan quota enforcement (`LEDGER_BILLING_ENFORCED=false` by default).
- **Audit-Safe Gemini AI Boundary**: `GeminiAccountingService` reads `GEMINI_API_KEY` from server environment variables, validates structured JSON math (`sum(lines) + ppn_amount === total`), and holds `confidence < 0.85` extractions in the Review Queue until approved by an accountant.

## Documentation

- [00-DISCOVERY-AND-STREAM-ARCHITECTURE.md](./docs/00-DISCOVERY-AND-STREAM-ARCHITECTURE.md)
- [01-PRD-AND-SCHEMA.md](./docs/01-PRD-AND-SCHEMA.md)
- [02-DESIGN-AND-API-CONTRACT.md](./docs/02-DESIGN-AND-API-CONTRACT.md)

## Local Setup & Operations

```bash
cp .env.example .env
php artisan key:generate
php artisan migrate --seed

# Scheduled & Operational CLI Commands
php artisan ledger:sync-starter-rules
php artisan ledger:run-recurring
php artisan ledger:dispatch-outbox

# Backend Pest invariant suite
php artisan test

# Frontend Vitest suite & production asset build
npm test
npm run build
```
