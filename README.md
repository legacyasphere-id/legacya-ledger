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

## Production Deployment (Vercel Serverless PHP 8.3 & Container Targets)

Legacya Ledger is configured for single-repo **Vercel Serverless (`vercel-php@0.7.4` / PHP 8.3)** deployment via `vercel.json`, `api/index.php`, and `.vercelignore` paired with **Neon PostgreSQL** (`POSTGRES_URL` / `DATABASE_URL`). Container artifacts (`Dockerfile`, `docker/entrypoint.sh`, `railway.json`, `render.yaml`, `fly.toml`) are also included for Docker hosts.

### Vercel Serverless Architecture

- **Entrypoint & Static Assets**: `vercel.json` compiles the Vue 3 + Vite bundle (`npm run build`), serves static `/build/*` assets directly from Vercel's CDN, and routes dynamic requests to `api/index.php` (`vercel-php@0.7.4`).
- **Read-Only Filesystem Handling**: `App\Support\ServerlessRuntime` redirects Laravel storage and bootstrap caches to `/tmp/storage` and `/tmp/bootstrap/cache`, normalizes `SCRIPT_NAME` so `/api/v1/*` routes resolve accurately, and applies safe serverless defaults (`LOG_CHANNEL=stderr`, `SESSION_DRIVER=cookie`, `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`, `TRUSTED_PROXIES=*`, `FORCE_HTTPS=true`) when not explicitly overridden.
- **Neon Postgres SSL Normalization**: `config/database.php` resolves `DB_URL`, `POSTGRES_URL` (Vercel Neon default), `DATABASE_URL`, `POSTGRES_URL_NON_POOLING`, or `DATABASE_URL_UNPOOLED`, normalizing `postgres://` and SSL flags (`sslmode=require`) for PHP `pdo_pgsql`.
- **Serverless Cron Endpoint**: `GET /api/v1/cron/tick` verifies `Authorization: Bearer <CRON_SECRET>` using `hash_equals()` (`503` if unset, `401` if invalid) and runs `ledger:dispatch-outbox` and `ledger:run-recurring`, returning JSON execution counts. Vercel Cron invokes it automatically on schedule (`15 0 * * *` in `vercel.json`), and external schedulers can call it at finer intervals.

### Required Vercel Environment Variables

| Variable | Example / Default | Notes |
|---|---|---|
| `APP_ENV` | `production` | Forces HTTPS URL generation in production |
| `APP_DEBUG` | `false` | Must stay `false` on public deployments |
| `APP_KEY` | `base64:...` | Generate locally with `php artisan key:generate --show` |
| `APP_URL` | `https://legacya-ledger.vercel.app` | Public Vercel HTTPS origin |
| `DB_CONNECTION` | `pgsql` | Auto-detected when `POSTGRES_URL` is present |
| `POSTGRES_URL` (or `DATABASE_URL`) | `postgresql://...` | Injected automatically by the Vercel Neon Postgres integration |
| `TRUSTED_PROXIES` | `*` | Defaulted automatically on Vercel (`VERCEL=1`) |
| `FORCE_HTTPS` | `true` | Defaulted automatically on Vercel (`VERCEL=1`) |
| `CRON_SECRET` | `32+ char random token` | Authenticates Vercel Cron and external `GET /api/v1/cron/tick` requests |
| `LEDGER_BILLING_WEBHOOK_SECRET` | `whsec_...` | Stripe (`Stripe-Signature`) or Lemon Squeezy (`X-Signature`) signing secret |
| `LEDGER_BILLING_ENFORCED` | `false` (`true` to enforce quotas) | Enforces plan journal/webhook/recurring limits and active subscription status |
| `GEMINI_API_KEY` | `AIza...` | Optional server-only key for receipt extraction and Ledger Copilot |

### Schema Migration & Stripe Sandbox Webhook Testing (Stripe CLI v1.56+)

```bash
# 1. Run initial database migrations against Neon Postgres (using POSTGRES_URL_NON_POOLING or DATABASE_URL)
DB_CONNECTION=pgsql DB_URL="<POSTGRES_URL_NON_POOLING>" php artisan migrate --force
DB_CONNECTION=pgsql DB_URL="<POSTGRES_URL_NON_POOLING>" php artisan ledger:sync-starter-rules

# 2. Authenticate Stripe CLI and forward signed events to your Vercel HTTPS endpoint
stripe login
stripe listen --forward-to https://<your-vercel-domain>/api/v1/billing/webhook

# 3. Copy the printed whsec_... secret into LEDGER_BILLING_WEBHOOK_SECRET in Vercel Project Settings

# 4. Trigger a sandbox subscription upgrade for a specific tenant ULID
stripe trigger customer.subscription.updated \
  --add customer.subscription:metadata[tenant_id]=<TENANT_ULID> \
  --add customer.subscription:metadata[plan]=growth
```