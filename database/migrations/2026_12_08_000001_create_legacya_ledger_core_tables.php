<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->string('name', 120);
            $table->string('slug', 80)->unique();
            $table->string('npwp', 30)->nullable();
            $table->char('base_currency', 3)->default('IDR');
            $table->unsignedTinyInteger('fiscal_year_start_month')->default(1);
            $table->timestamps();
        });

        Schema::create('tenant_memberships', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->unsignedBigInteger('user_id');
            $table->string('role', 30)->default('owner'); // owner, accountant, staff, api_stream
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id'], 'uq_membership_tenant_user');
            $table->index(['user_id', 'is_active'], 'idx_membership_user');
        });

        Schema::create('accounts', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('code', 20);
            $table->string('name', 120);
            $table->string('type', 20); // asset, liability, equity, revenue, cogs, expense
            $table->string('normal_balance', 10); // debit, credit
            $table->char('parent_id', 26)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code'], 'uq_accounts_tenant_code');
            $table->index(['tenant_id', 'type'], 'idx_accounts_tenant_type');
        });

        Schema::create('fiscal_periods', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->char('period_ym', 7);
            $table->string('status', 16)->default('open'); // open, closed
            $table->timestamp('closed_at')->nullable();
            $table->string('closed_by', 40)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'period_ym'], 'uq_period_tenant');
        });

        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('entry_no', 40);
            $table->date('entry_date');
            $table->string('source_type', 40); // manual, invoice, bill, payment, stream, ai_approved, reversal
            $table->char('source_id', 26)->nullable();
            $table->string('stream_event_id', 60)->nullable();
            $table->string('memo', 255)->nullable();
            $table->string('status', 20)->default('draft'); // draft, posted, reversed
            $table->char('reversal_of_id', 26)->nullable();
            $table->char('reversed_by_id', 26)->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->string('created_by', 40)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'entry_no'], 'uq_journal_tenant_no');
            $table->index(['tenant_id', 'entry_date', 'status'], 'idx_journal_tenant_date');
        });

        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->char('journal_entry_id', 26);
            $table->char('account_id', 26);
            $table->char('contact_id', 26)->nullable();
            $table->string('description', 255)->nullable();
            $table->bigInteger('debit')->default(0);
            $table->bigInteger('credit')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'account_id'], 'idx_jlines_tenant_account');
            $table->index(['journal_entry_id'], 'idx_jlines_entry');
        });

        Schema::create('contacts', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('kind', 20); // customer, vendor, both
            $table->string('name', 150);
            $table->string('email', 150)->nullable();
            $table->string('phone_e164', 30)->nullable();
            $table->string('npwp', 30)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'kind'], 'idx_contacts_tenant_kind');
        });

        Schema::create('documents', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('kind', 24); // sales_invoice, purchase_bill
            $table->string('doc_no', 40);
            $table->char('contact_id', 26);
            $table->date('issue_date');
            $table->date('due_date');
            $table->char('account_id', 26)->nullable();
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('tax_amount')->default(0);
            $table->bigInteger('total')->default(0);
            $table->bigInteger('paid_amount')->default(0);
            $table->string('status', 20)->default('draft'); // draft, posted, partial, paid, void
            $table->char('journal_entry_id', 26)->nullable();
            $table->string('external_ref', 100)->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'kind', 'doc_no'], 'uq_doc_tenant_no');
            $table->index(['tenant_id', 'kind', 'status', 'due_date'], 'idx_doc_tenant_due');
        });

        Schema::create('document_lines', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->char('document_id', 26);
            $table->char('account_id', 26)->nullable();
            $table->string('description', 200);
            $table->integer('qty')->default(1);
            $table->bigInteger('unit_price')->default(0);
            $table->bigInteger('line_total')->default(0);
            $table->timestamps();

            $table->index(['document_id'], 'idx_doc_lines_doc');
        });

        Schema::create('document_payments', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->char('document_id', 26);
            $table->date('payment_date');
            $table->bigInteger('amount');
            $table->char('cash_account_id', 26);
            $table->char('journal_entry_id', 26);
            $table->string('reference', 100)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'document_id'], 'idx_doc_payments_doc');
        });

        Schema::create('stream_sources', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('source_app', 50);
            $table->string('label', 120);
            $table->text('secret_encrypted');
            $table->string('secret_hint', 20);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_received_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'source_app'], 'uq_stream_source_app');
        });

        Schema::create('stream_mapping_rules', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('event_type', 80);
            $table->string('description', 160)->nullable();
            $table->string('debit_account_code', 20);
            $table->string('credit_account_code', 20);
            $table->string('tax_account_code', 20)->nullable();
            $table->string('tax_side', 10)->nullable(); // debit, credit
            $table->string('cogs_debit_account_code', 20)->nullable();
            $table->string('cogs_credit_account_code', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'event_type'], 'uq_stream_rule_event');
        });

        Schema::create('stream_inbox', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('source_app', 50);
            $table->string('event_type', 80);
            $table->string('external_event_id', 60)->nullable();
            $table->string('idempotency_key', 160);
            $table->json('payload_json');
            $table->string('status', 20)->default('received'); // received, processed, needs_review, failed
            $table->char('journal_entry_id', 26)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'idempotency_key'], 'uq_inbox_idempotency');
            $table->index(['tenant_id', 'status', 'received_at'], 'idx_inbox_status');
        });

        Schema::create('stream_outbox', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('event_type', 80);
            $table->char('aggregate_id', 26);
            $table->json('payload_json');
            $table->string('status', 20)->default('pending'); // pending, delivered, dead_letter
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at');
            $table->timestamps();

            $table->index(['status', 'next_attempt_at'], 'idx_outbox_dispatch');
            $table->index(['tenant_id', 'created_at'], 'idx_outbox_tenant');
        });

        Schema::create('ai_extraction_jobs', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('job_type', 24); // receipt_ocr, bank_categorize, qa_query
            $table->string('model', 60)->default('gemini-3.5-flash-lite');
            $table->string('input_ref', 255);
            $table->json('raw_input_json')->nullable();
            $table->json('extracted_json')->nullable();
            $table->decimal('confidence', 4, 3)->nullable();
            $table->string('status', 20)->default('queued'); // queued, completed, approved, rejected, failed
            $table->string('error_message', 500)->nullable();
            $table->char('journal_entry_id', 26)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'created_at'], 'idx_ai_jobs_tenant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_extraction_jobs');
        Schema::dropIfExists('stream_outbox');
        Schema::dropIfExists('stream_inbox');
        Schema::dropIfExists('stream_mapping_rules');
        Schema::dropIfExists('stream_sources');
        Schema::dropIfExists('document_payments');
        Schema::dropIfExists('document_lines');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('contacts');
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('fiscal_periods');
        Schema::dropIfExists('accounts');
        Schema::dropIfExists('tenant_memberships');
        Schema::dropIfExists('tenants');
    }
};
