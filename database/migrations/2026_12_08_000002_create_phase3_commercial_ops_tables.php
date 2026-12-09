<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('accounting_standard', 16)->default('psak')->after('fiscal_year_start_month'); // psak, ifrs
            $table->string('locale', 8)->default('id')->after('accounting_standard'); // id, en
            $table->string('plan', 24)->default('starter')->after('locale'); // starter, growth, enterprise
            $table->string('subscription_status', 24)->default('trialing')->after('plan'); // trialing, active, past_due, canceled
            $table->string('external_subscription_id', 100)->nullable()->after('subscription_status');
            $table->timestamp('billing_renews_at')->nullable()->after('external_subscription_id');
        });

        Schema::table('stream_outbox', function (Blueprint $table): void {
            $table->timestamp('delivered_at')->nullable()->after('next_attempt_at');
            $table->unsignedSmallInteger('last_http_status')->nullable()->after('delivered_at');
            $table->string('last_error', 500)->nullable()->after('last_http_status');
        });

        Schema::create('stream_subscriptions', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('label', 120);
            $table->string('target_url', 500);
            $table->json('subscribed_events');
            $table->text('secret_encrypted');
            $table->string('secret_hint', 20);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_delivered_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'is_active'], 'idx_stream_sub_tenant');
        });

        Schema::create('recurring_journal_templates', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('name', 140);
            $table->string('frequency', 20)->default('monthly'); // daily, weekly, monthly, quarterly, yearly
            $table->date('next_run_date');
            $table->timestamp('last_run_at')->nullable();
            $table->char('last_journal_entry_id', 26)->nullable();
            $table->string('memo', 255)->nullable();
            $table->json('lines_json');
            $table->boolean('is_active')->default(true);
            $table->string('created_by', 40)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'is_active', 'next_run_date'], 'idx_recurring_due');
        });

        Schema::create('billing_webhook_events', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->string('provider', 30); // lemon_squeezy, stripe, generic
            $table->string('external_event_id', 120);
            $table->char('tenant_id', 26)->nullable();
            $table->string('event_type', 80);
            $table->json('payload_json');
            $table->timestamp('processed_at');
            $table->timestamps();

            $table->unique(['provider', 'external_event_id'], 'uq_billing_provider_event');
            $table->index(['tenant_id', 'created_at'], 'idx_billing_tenant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_webhook_events');
        Schema::dropIfExists('recurring_journal_templates');
        Schema::dropIfExists('stream_subscriptions');

        Schema::table('stream_outbox', function (Blueprint $table): void {
            $table->dropColumn(['delivered_at', 'last_http_status', 'last_error']);
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn([
                'accounting_standard',
                'locale',
                'plan',
                'subscription_status',
                'external_subscription_id',
                'billing_renews_at',
            ]);
        });
    }
};
