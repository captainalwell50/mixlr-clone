<?php

namespace App\Listeners;

use App\Events\InvoicePaid;
use App\Services\SubscriptionEntitlementService;
use Illuminate\Support\Facades\Log;

class GrantSubscriptionEntitlementOnInvoicePaid
{
    public function __construct(
        private SubscriptionEntitlementService $entitlements
    ) {}

    public function handle(InvoicePaid $event): void
    {
        $invoice = $event->invoice;

        // Only subscription invoices with billing periods generate subscription entitlements
        if (! $invoice->subscription_id || ! $invoice->billing_period_start || ! $invoice->billing_period_end) {
            return;
        }

        try {
            $this->entitlements->grantFromSettledInvoice($invoice);
        } catch (\Throwable $e) {
            // Must not roll back already-committed financial transaction
            Log::error('GrantSubscriptionEntitlementOnInvoicePaid listener failed', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
