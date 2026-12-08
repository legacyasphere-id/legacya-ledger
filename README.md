# Legacya Ledger

Modular multi-tenant double-entry accounting SaaS built for Indonesian SMEs (PSAK/UMKM) that consumes signed real-time transaction streams from standalone Legacya Sphere apps (`Legacya-Pos-Ui`, `mini-erp`, `n8n`) and extracts receipts/bank mutations via Gemini AI (`gemini-3.5-flash-lite` with `gemini-flash-lite-latest` fallback).

## Architecture & Core Invariants

- **Stack**: Laravel 11 (PHP 8.3), Vue 3 (`<script setup>` + TypeScript), Tailwind CSS v3, Vite 5, Pest 3, and Vitest 2.
- **Day-One Multi-Tenant Isolation**: Every domain table carries `tenant_id` (ULID) enforced by `BelongsToTenant` global scopes and `EnsureTenantAccess` (`X-Tenant-Id` + active `tenant_memberships`).
- **Deterministic Double-Entry Law**: `JournalPostingService` enforces whole-Rupiah integer balancing (`SUM(debit) === SUM(credit)`), mutually exclusive debit/credit lines, immutable `posted` journals (corrections via mirrored `reversal` entries only), and `fiscal_periods` period locks.
- **Signed Idempotent Event Stream**: `POST /api/v1/streams/events` verifies `HMAC-SHA256` signatures (`X-Legacya-Source`, `X-Legacya-Timestamp`, `X-Legacya-Signature`) within a `+-5` minute replay window, deduplicates `(tenant_id, idempotency_key)` in `stream_inbox`, maps `event_type` rules into balanced journals, and records outbound events in `stream_outbox`.
- **Audit-Safe Gemini AI Boundary**: `GeminiAccountingService` reads `GEMINI_API_KEY` from server environment variables, validates structured JSON math (`sum(lines) + ppn_amount === total`), and holds `confidence < 0.85` extractions in the Review Queue until approved by an accountant.

## Documentation

- [00-DISCOVERY-AND-STREAM-ARCHITECTURE.md](./docs/00-DISCOVERY-AND-STREAM-ARCHITECTURE.md)
- [01-PRD-AND-SCHEMA.md](./docs/01-PRD-AND-SCHEMA.md)
- [02-DESIGN-AND-API-CONTRACT.md](./docs/02-DESIGN-AND-API-CONTRACT.md)

## Local Setup & Verification

```bash
cp .env.example .env
php artisan key:generate
php artisan migrate --seed

# Backend Pest invariant suite
php artisan test

# Frontend Vitest suite & production asset build
npm test
npm run build
```
