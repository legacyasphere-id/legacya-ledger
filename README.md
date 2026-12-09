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

## Production Deployment & Stripe Sandbox Webhooks

Legacya Ledger ships production container artifacts (`Dockerfile`, `.dockerignore`, `docker/entrypoint.sh`) plus ready-to-import manifests for **Railway** (`railway.json`), **Render** (`render.yaml`), and **Fly.io** (`fly.toml`), supporting **Neon PostgreSQL** (`pgsql`), **MySQL 8** (`mysql`), or persistent-volume **SQLite** (`sqlite`).

### Required Environment Variables

| Variable | Example / Default | Notes |
|---|---|---|
| `APP_ENV` | `production` | Enforces HTTPS URL generation and requires `APP_KEY` at container startup |
| `APP_DEBUG` | `false` | Must stay `false` on public HTTPS deployments |
| `APP_KEY` | `base64:...` | Generate locally with `php artisan key:generate --show` |
| `APP_URL` | `https://ledger.yourdomain.com` | Public HTTPS origin |
| `TRUSTED_PROXIES` | `*` | Enables `X-Forwarded-For` and `X-Forwarded-Proto` behind cloud TLS load balancers |
| `FORCE_HTTPS` | `true` | Forces `https://` scheme on generated URLs |
| `CORS_ALLOWED_ORIGINS` | `https://ledger.yourdomain.com` | Comma-separated allowed browser origins |
| `DB_CONNECTION` | `pgsql` / `mysql` / `sqlite` | Production database driver |
| `DB_URL` (or `DATABASE_URL`) | `postgresql://...` | Full database URI (Neon Postgres, Railway, Render, or Fly DB) |
| `LEDGER_BILLING_WEBHOOK_SECRET` | `whsec_...` | Stripe (`Stripe-Signature`) or Lemon Squeezy (`X-Signature`) signing secret |
| `LEDGER_BILLING_ENFORCED` | `false` (`true` to enforce quotas) | Enforces plan journal/webhook/recurring limits and active subscription status |
| `GEMINI_API_KEY` | `AIza...` | Optional server-only key for receipt extraction and Ledger Copilot |

### Container Roles & Healthchecks

- **Web (`CONTAINER_ROLE=web`, default)**: Caches config/routes/views, runs `php artisan migrate --force` and `php artisan ledger:sync-starter-rules` (when `RUN_MIGRATIONS=true`), and serves HTTP on `0.0.0.0:${PORT:-8080}`.
- **Worker (`CONTAINER_ROLE=worker`)**: Runs `php artisan queue:work --tries=3 --timeout=60 --sleep=3`.
- **Scheduler (`CONTAINER_ROLE=scheduler`)**: Runs `php artisan schedule:work` (`ledger:dispatch-outbox` every minute and `ledger:run-recurring` daily at `00:15`).
- **Health Endpoints**: `GET /up` (Laravel liveness) and `GET /api/v1/health` (JSON DB readiness + `billing_webhook_configured` boolean).

### Stripe Sandbox Webhook Testing (Stripe CLI v1.56+)

```bash
# 1. Authenticate Stripe CLI and forward signed events to local or deployed HTTPS endpoint
stripe login
stripe listen --forward-to https://<your-ledger-host>/api/v1/billing/webhook

# 2. Copy the printed whsec_... secret into LEDGER_BILLING_WEBHOOK_SECRET on your host

# 3. Trigger a sandbox subscription upgrade for a specific tenant ULID
stripe trigger customer.subscription.updated \
  --add customer.subscription:metadata[tenant_id]=<TENANT_ULID> \
  --add customer.subscription:metadata[plan]=growth
```