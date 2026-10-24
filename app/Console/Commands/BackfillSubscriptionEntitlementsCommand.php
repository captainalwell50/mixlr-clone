<?php

namespace App\Console\Commands;

use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionEntitlement;
use App\Services\SubscriptionEntitlementService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BackfillSubscriptionEntitlementsCommand extends Command
{
    protected $signature = 'billing:backfill-subscription-entitlements
                            {--apply : Execute mutations (defaults to dry-run)}
                            {--subscription= : Filter by specific subscription ID}
                            {--organization= : Filter by specific organization ID}';

    protected $description = 'Safely and idempotently backfill Phase 4 subscription entitlements for existing legitimate subscribers.';

    public function handle(SubscriptionEntitlementService $service): int
    {
        $apply = (bool) $this->option('apply');

        $this->info($apply
            ? 'EXECUTING BACKFILL WITH --apply (Mutations will be committed to database)'
            : 'EXECUTING DRY-RUN (No database mutations will be performed. Pass --apply to execute)'
        );

        $query = Subscription::query()->with(['organization', 'plan', 'invoices', 'entitlements']);

        if ($subId = $this->option('subscription')) {
            $query->where('id', $subId);
        }

        if ($orgId = $this->option('organization')) {
            $query->where('organization_id', $orgId);
        }

        $subscriptions = $query->orderBy('id')->get();

        $rows = [];
        $counts = [
            'total' => $subscriptions->count(),
            'case_a_invoice' => 0,
            'case_b_admin_comp' => 0,
            'case_c_legacy_migration' => 0,
            'case_d_ambiguous' => 0,
            'already_entitled' => 0,
            'free_or_trial_skipped' => 0,
            'inactive_skipped' => 0,
            'errors' => 0,
        ];

        foreach ($subscriptions as $sub) {
            $org = $sub->organization;
            $plan = $sub->plan;

            // 1. Skip free plan or active trial (free/trial does not receive paid entitlement records)
            if ($sub->isOnFreePeriod() || $sub->status === SubscriptionStatus::Trialing) {
                $counts['free_or_trial_skipped']++;
                $rows[] = [
                    'ID' => $sub->id,
                    'Org' => $org?->name ?? "Org #{$sub->organization_id}",
                    'Plan' => $plan?->name ?? 'Free',
                    'Status' => $sub->status->value,
                    'Case' => 'Free / Trial',
                    'Action' => 'SKIPPED (Evaluated via trial_ends_at)',
                    'Period' => $sub->trial_ends_at?->format('Y-m-d H:i') ?? 'N/A',
                ];
                continue;
            }

            // 2. Inactive / Cancelled / PastDue without active status
            if ($sub->status !== SubscriptionStatus::Active) {
                $counts['inactive_skipped']++;
                $rows[] = [
                    'ID' => $sub->id,
                    'Org' => $org?->name ?? "Org #{$sub->organization_id}",
                    'Plan' => $plan?->name ?? 'None',
                    'Status' => $sub->status->value,
                    'Case' => 'Inactive / Cancelled',
                    'Action' => 'SKIPPED (No active access)',
                    'Period' => 'N/A',
                ];
                continue;
            }

            // 3. Already has a current entitlement
            if ($sub->hasCurrentEntitlement()) {
                $counts['already_entitled']++;
                $current = $sub->currentEntitlement();
                $rows[] = [
                    'ID' => $sub->id,
                    'Org' => $org?->name ?? "Org #{$sub->organization_id}",
                    'Plan' => $plan?->name ?? 'None',
                    'Status' => $sub->status->value,
                    'Case' => 'Already Entitled',
                    'Action' => 'SKIPPED (Idempotent)',
                    'Period' => "{$current->starts_at->format('Y-m-d H:i')} to {$current->ends_at->format('Y-m-d H:i')}",
                ];
                continue;
            }

            // 4. CASE A: Paid settled invoice exists
            $settledInvoices = $sub->invoices
                ->where('status', InvoiceStatus::Paid->value)
                ->filter(fn (Invoice $inv) => (int) $inv->amount_due <= 0 && $inv->billing_period_start && $inv->billing_period_end)
                ->sortByDesc('billing_period_end');

            if ($settledInvoices->isNotEmpty()) {
                $counts['case_a_invoice']++;
                $latestInvoice = $settledInvoices->first();
                $start = Carbon::parse($latestInvoice->billing_period_start);
                $end = Carbon::parse($latestInvoice->billing_period_end);

                if ($apply) {
                    try {
                        $service->grantFromSettledInvoice($latestInvoice);
                        $action = "APPLIED (Invoice #{$latestInvoice->invoice_number})";
                    } catch (\Throwable $e) {
                        $counts['errors']++;
                        $action = "ERROR: {$e->getMessage()}";
                    }
                } else {
                    $action = "WOULD APPLY (Invoice #{$latestInvoice->invoice_number})";
                }

                $rows[] = [
                    'ID' => $sub->id,
                    'Org' => $org?->name ?? "Org #{$sub->organization_id}",
                    'Plan' => $plan?->name ?? 'None',
                    'Status' => $sub->status->value,
                    'Case' => 'Case A (Settled Invoice)',
                    'Action' => $action,
                    'Period' => "{$start->format('Y-m-d H:i')} to {$end->format('Y-m-d H:i')}",
                ];
                continue;
            }

            // 5. CASE B/C: Legacy active paid subscription with proven renews_at (Administrative assignment)
            if ($sub->renews_at !== null && $plan !== null) {
                $counts['case_b_admin_comp']++;
                $end = $sub->renews_at->copy();
                // If updated_at is within an interval before renews_at, use it as start; otherwise calculate period start
                $start = ($sub->updated_at && $sub->updated_at->lt($end))
                    ? $sub->updated_at->copy()
                    : ($plan->periodStartFrom($end) ?? $end->copy()->subMonth());

                if ($start->gte($end)) {
                    $start = $plan->periodStartFrom($end) ?? $end->copy()->subMonth();
                }

                if ($apply) {
                    try {
                        $service->grantAdminComplimentary(
                            organization: $org,
                            plan: $plan,
                            startsAt: $start,
                            endsAt: $end,
                            reason: 'legacy_admin_assignment',
                            metadata: [
                                'migration_version' => 'phase4',
                                'previous_subscription_status' => $sub->status->value,
                                'previous_plan_id' => $sub->plan_id,
                                'previous_renews_at' => $sub->renews_at->toIso8601String(),
                                'migration_timestamp' => now()->toIso8601String(),
                            ],
                            subscription: $sub,
                        );
                        $action = 'APPLIED (Admin Complimentary Entitlement)';
                    } catch (\Throwable $e) {
                        $counts['errors']++;
                        $action = "ERROR: {$e->getMessage()}";
                    }
                } else {
                    $action = 'WOULD APPLY (Admin Complimentary Entitlement)';
                }

                $rows[] = [
                    'ID' => $sub->id,
                    'Org' => $org?->name ?? "Org #{$sub->organization_id}",
                    'Plan' => $plan->name,
                    'Status' => $sub->status->value,
                    'Case' => 'Case B (Admin Assignment)',
                    'Action' => $action,
                    'Period' => "{$start->format('Y-m-d H:i')} to {$end->format('Y-m-d H:i')}",
                ];
                continue;
            }

            // 6. CASE D: Ambiguous subscription (active paid, but renews_at is NULL and no invoices exist)
            $counts['case_d_ambiguous']++;
            $rows[] = [
                'ID' => $sub->id,
                'Org' => $org?->name ?? "Org #{$sub->organization_id}",
                'Plan' => $plan?->name ?? 'Unknown',
                'Status' => $sub->status->value,
                'Case' => 'Case D (AMBIGUOUS)',
                'Action' => 'BLOCKED (renews_at is NULL, no invoices; manual review required)',
                'Period' => 'UNDEFINED',
            ];
        }

        $this->table(
            ['ID', 'Org', 'Plan', 'Status', 'Case', 'Action', 'Period'],
            $rows
        );

        $this->newLine();
        $this->info('--- Backfill Aggregate Summary ---');
        $this->line("Total Subscriptions Evaluated:     {$counts['total']}");
        $this->line("Case A (Settled Invoices):         {$counts['case_a_invoice']}");
        $this->line("Case B (Admin Complimentary):       {$counts['case_b_admin_comp']}");
        $this->line("Case C (Legacy Migration):         {$counts['case_c_legacy_migration']}");
        $this->line("Case D (Ambiguous - Review Req):   {$counts['case_d_ambiguous']}");
        $this->line("Already Entitled (Idempotent):     {$counts['already_entitled']}");
        $this->line("Free / Trial Skipped:              {$counts['free_or_trial_skipped']}");
        $this->line("Inactive / Cancelled Skipped:      {$counts['inactive_skipped']}");
        $this->line("Errors:                            {$counts['errors']}");

        if ($counts['case_d_ambiguous'] > 0) {
            $this->warn("ATTENTION: {$counts['case_d_ambiguous']} ambiguous subscription(s) detected!");
            $this->warn('Enforcement MUST NOT be enabled until ambiguous subscriptions are resolved via explicit admin assignment or renewal dates.');
        }

        return $counts['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
