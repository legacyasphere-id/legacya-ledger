<?php

namespace App\Services\Ledger;

use App\Exceptions\BillingLimitException;
use App\Models\JournalEntry;
use App\Models\RecurringJournalTemplate;
use App\Models\StreamSubscription;
use App\Models\Tenant;

class BillingPlanService
{
    /**
     * @return array<string, mixed>
     */
    public function getPlanSummary(Tenant $tenant): array
    {
        $planKey = in_array($tenant->plan, ['starter', 'growth', 'enterprise'], true)
            ? $tenant->plan
            : 'starter';

        $plans = (array) config('ledger.billing.plans', []);
        $limits = (array) ($plans[$planKey] ?? [
            'label' => ucfirst($planKey),
            'max_monthly_journals' => 250,
            'max_webhook_subscriptions' => 2,
            'max_recurring_templates' => 5,
        ]);

        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();

        $monthlyJournals = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereBetween('entry_date', [$monthStart, $monthEnd])
            ->count();

        $activeSubscriptions = StreamSubscription::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->count();

        $activeRecurring = RecurringJournalTemplate::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->count();

        return [
            'tenant_id' => $tenant->id,
            'plan' => $planKey,
            'plan_label' => (string) ($limits['label'] ?? ucfirst($planKey)),
            'subscription_status' => $tenant->subscription_status ?: 'trialing',
            'external_subscription_id' => $tenant->external_subscription_id,
            'billing_renews_at' => $tenant->billing_renews_at?->toIso8601String(),
            'enforced' => (bool) config('ledger.billing.enforced', false),
            'limits' => [
                'max_monthly_journals' => $limits['max_monthly_journals'] ?? null,
                'max_webhook_subscriptions' => $limits['max_webhook_subscriptions'] ?? null,
                'max_recurring_templates' => $limits['max_recurring_templates'] ?? null,
            ],
            'usage' => [
                'monthly_journals' => $monthlyJournals,
                'active_webhook_subscriptions' => $activeSubscriptions,
                'active_recurring_templates' => $activeRecurring,
            ],
        ];
    }

    public function assertCanPostJournal(string $tenantId): void
    {
        if (! config('ledger.billing.enforced', false)) {
            return;
        }

        $tenant = Tenant::query()->findOrFail($tenantId);
        $this->assertActiveSubscription($tenant);

        $summary = $this->getPlanSummary($tenant);
        $max = $summary['limits']['max_monthly_journals'];
        if ($max !== null && $summary['usage']['monthly_journals'] >= (int) $max) {
            throw new BillingLimitException(
                "Kuota jurnal bulanan paket {$summary['plan_label']} ({$max} jurnal/bulan) telah tercapai. Upgrade paket untuk melanjutkan posting.",
                'MONTHLY_JOURNAL_LIMIT_REACHED',
            );
        }
    }

    public function assertCanCreateWebhookSubscription(string $tenantId): void
    {
        if (! config('ledger.billing.enforced', false)) {
            return;
        }

        $tenant = Tenant::query()->findOrFail($tenantId);
        $this->assertActiveSubscription($tenant);

        $summary = $this->getPlanSummary($tenant);
        $max = $summary['limits']['max_webhook_subscriptions'];
        if ($max !== null && $summary['usage']['active_webhook_subscriptions'] >= (int) $max) {
            throw new BillingLimitException(
                "Kuota langganan outbound webhook paket {$summary['plan_label']} ({$max} endpoint aktif) telah tercapai.",
                'WEBHOOK_SUBSCRIPTION_LIMIT_REACHED',
            );
        }
    }

    public function assertCanCreateRecurringTemplate(string $tenantId): void
    {
        if (! config('ledger.billing.enforced', false)) {
            return;
        }

        $tenant = Tenant::query()->findOrFail($tenantId);
        $this->assertActiveSubscription($tenant);

        $summary = $this->getPlanSummary($tenant);
        $max = $summary['limits']['max_recurring_templates'];
        if ($max !== null && $summary['usage']['active_recurring_templates'] >= (int) $max) {
            throw new BillingLimitException(
                "Kuota template jurnal berulang paket {$summary['plan_label']} ({$max} template aktif) telah tercapai.",
                'RECURRING_TEMPLATE_LIMIT_REACHED',
            );
        }
    }

    private function assertActiveSubscription(Tenant $tenant): void
    {
        $status = $tenant->subscription_status ?: 'trialing';
        if (! in_array($status, ['trialing', 'active'], true)) {
            throw new BillingLimitException(
                "Status langganan workspace adalah {$status}. Perbarui pembayaran untuk mengaktifkan kembali transaksi.",
                'SUBSCRIPTION_INACTIVE',
            );
        }
    }
}
