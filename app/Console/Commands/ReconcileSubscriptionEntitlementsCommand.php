<?php

namespace App\Console\Commands;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\SubscriptionEntitlement;
use App\Services\SubscriptionEntitlementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcileSubscriptionEntitlementsCommand extends Command
{
    protected $signature = 'billing:reconcile-entitlements {--dry-run : Report without creating missing entitlements}';

    protected $description = 'Reconcile missing subscription entitlements for fully settled paid invoices.';

    public function handle(SubscriptionEntitlementService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // Select all valid, paid subscription invoices that lack an entitlement record
        $invoices = Invoice::query()
            ->whereNotNull('subscription_id')
            ->whereNotNull('billing_period_start')
            ->whereNotNull('billing_period_end')
            ->where('status', InvoiceStatus::Paid->value)
            ->whereNotIn('status', [InvoiceStatus::Void->value, InvoiceStatus::Cancelled->value, 'void', 'cancelled'])
            ->where('amount_due', '<=', 0)
            ->whereColumn('amount_paid', '>=', 'total')
            ->whereDoesntHave('entitlement')
            ->orderBy('id')
            ->get();

        $this->info("Found {$invoices->count()} settled invoice(s) missing subscription entitlements.");

        $reconciledCount = 0;
        $failedCount = 0;

        foreach ($invoices as $invoice) {
            if ($dryRun) {
                $this->line(" [Dry-run] Would reconcile invoice #{$invoice->invoice_number} (Org: {$invoice->organization_id}, Plan: {$invoice->plan_id})");
                $reconciledCount++;
                continue;
            }

            try {
                $service->grantFromSettledInvoice($invoice);
                $this->info(" Reconciled invoice #{$invoice->invoice_number}");
                $reconciledCount++;
            } catch (\Throwable $e) {
                $this->error(" Failed to reconcile invoice #{$invoice->invoice_number}: {$e->getMessage()}");
                Log::error('billing:reconcile-entitlements failed on invoice', [
                    'invoice_id' => $invoice->id,
                    'error' => $e->getMessage(),
                ]);
                $failedCount++;
            }
        }

        $this->info("Reconciliation complete. Reconciled: {$reconciledCount}, Failed: {$failedCount}.");

        return $failedCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
