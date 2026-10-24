<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Events\SubscriptionEntitlementGranted;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionEntitlement;
use Carbon\Carbon;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class SubscriptionEntitlementService
{
    /**
     * Grant an authoritative subscription entitlement from a fully settled invoice.
     *
     * Invariants:
     * - Invoice must belong to a subscription and organization
     * - Invoice must have plan_id and explicit billing period boundaries
     * - Invoice status must be 'paid' with amount_due == 0 and amount_paid >= total
     * - Invoice must not be void or cancelled
     * - Entitlement period derives strictly from invoice billing period
     * - Idempotent: exactly one entitlement per invoice (UNIQUE invoice_id)
     */
    public function grantFromSettledInvoice(Invoice $invoice): SubscriptionEntitlement
    {
        // Invariant 1: Structural relationships
        if (! $invoice->subscription_id || ! $invoice->organization_id) {
            throw new DomainException("Cannot grant entitlement: invoice #{$invoice->invoice_number} is missing subscription or organization.");
        }

        if (! $invoice->plan_id) {
            throw new DomainException("Cannot grant entitlement: invoice #{$invoice->invoice_number} has no plan assigned.");
        }

        // Invariant 2: Billing period present
        if (! $invoice->billing_period_start || ! $invoice->billing_period_end) {
            throw new DomainException("Cannot grant entitlement: invoice #{$invoice->invoice_number} has no billing period boundaries.");
        }

        // Invariant 3: Invoice must not be terminal void/cancelled
        $statusStr = $invoice->status instanceof InvoiceStatus ? $invoice->status->value : (string) $invoice->status;
        if (in_array($statusStr, [InvoiceStatus::Void->value, InvoiceStatus::Cancelled->value, 'void', 'cancelled'], true)) {
            throw new DomainException("Cannot grant entitlement for void or cancelled invoice #{$invoice->invoice_number}.");
        }

        // Invariant 4: Fully settled
        if ($statusStr !== InvoiceStatus::Paid->value || (int) $invoice->amount_due > 0 || (int) $invoice->amount_paid < (int) $invoice->total) {
            throw new DomainException("Cannot grant entitlement for un-settled invoice #{$invoice->invoice_number} (status: {$statusStr}, due: {$invoice->amount_due}).");
        }

        // Idempotency: return existing entitlement if already granted
        $existing = SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($invoice): SubscriptionEntitlement {
            // Re-check inside transaction lock
            $existing = SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->first();
            if ($existing !== null) {
                return $existing;
            }

            $startsAt = Carbon::parse($invoice->billing_period_start)->startOfDay();
            $endsAt = Carbon::parse($invoice->billing_period_end)->endOfDay();

            try {
                $entitlement = SubscriptionEntitlement::query()->create([
                    'organization_id' => $invoice->organization_id,
                    'subscription_id' => $invoice->subscription_id,
                    'invoice_id' => $invoice->id,
                    'plan_id' => $invoice->plan_id,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'granted_at' => now(),
                    'source' => SubscriptionEntitlement::SOURCE_INVOICE,
                    'metadata' => [
                        'invoice_number' => $invoice->invoice_number,
                        'total' => $invoice->total,
                        'currency' => $invoice->currency,
                    ],
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Concurrent race: retrieve the winning entitlement record
                return SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->firstOrFail();
            }

            // Synchronize subscription lifecycle and authoritative renews_at
            $subscription = $invoice->subscription;
            if ($subscription !== null) {
                $subscription->plan_id = $invoice->plan_id;
                $subscription->status = SubscriptionStatus::Active;
                $subscription->trial_ends_at = null;
                $subscription->ends_at = null;
                $subscription->renews_at = Carbon::parse($invoice->billing_period_end)->startOfDay();
                $subscription->save();
            }

            SubscriptionEntitlementGranted::dispatch($entitlement);

            return $entitlement;
        }, 5);
    }

    /**
     * Grant administrative complimentary entitlement (e.g. support or operator comp).
     * Explicitly recorded with source='admin' and invoice_id=null.
     */
    public function grantAdminComplimentary(
        Organization $organization,
        Plan $plan,
        ?DateTimeInterface $startsAt = null,
        ?DateTimeInterface $endsAt = null,
        ?string $reason = null,
    ): SubscriptionEntitlement {
        $subscription = $organization->subscription;
        if ($subscription === null) {
            $subscription = Subscription::query()->create([
                'organization_id' => $organization->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Active,
            ]);
            $organization->setRelation('subscription', $subscription);
        }

        $start = $startsAt ? Carbon::instance($startsAt) : now();
        $end = $endsAt ? Carbon::instance($endsAt) : $plan->periodEndFrom($start);

        return DB::transaction(function () use ($organization, $subscription, $plan, $start, $end, $reason): SubscriptionEntitlement {
            $entitlement = SubscriptionEntitlement::query()->create([
                'organization_id' => $organization->id,
                'subscription_id' => $subscription->id,
                'invoice_id' => null,
                'plan_id' => $plan->id,
                'starts_at' => $start,
                'ends_at' => $end,
                'granted_at' => now(),
                'source' => SubscriptionEntitlement::SOURCE_ADMIN,
                'metadata' => [
                    'reason' => $reason ?? 'admin_assignment',
                ],
            ]);

            $subscription->plan_id = $plan->id;
            $subscription->status = SubscriptionStatus::Active;
            $subscription->trial_ends_at = null;
            $subscription->ends_at = null;
            $subscription->renews_at = $end;
            $subscription->save();

            SubscriptionEntitlementGranted::dispatch($entitlement);

            return $entitlement;
        }, 5);
    }

    public function revoke(SubscriptionEntitlement $entitlement, ?string $reason = null): SubscriptionEntitlement
    {
        return $entitlement->revoke($reason);
    }
}
