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

            $startsAt = Carbon::parse($invoice->billing_period_start);
            $endsAt = Carbon::parse($invoice->billing_period_end);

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
                $this->updateSubscriptionSummary($subscription, $entitlement);
            }

            SubscriptionEntitlementGranted::dispatch($entitlement);

            return $entitlement;
        }, 5);
    }

    /**
     * Grant administrative complimentary entitlement (e.g. support or operator comp).
     * Explicitly recorded with source='admin' and invoice_id=null.
     * Idempotent: repeated calls for the same subscription and period return existing entitlement.
     */
    public function grantAdminComplimentary(
        Organization $organization,
        Plan $plan,
        ?DateTimeInterface $startsAt = null,
        ?DateTimeInterface $endsAt = null,
        ?string $reason = null,
        array $metadata = [],
        ?Subscription $subscription = null,
    ): SubscriptionEntitlement {
        $subscription = $subscription ?? $organization->subscription;
        if ($subscription === null) {
            $subscription = Subscription::query()->create([
                'organization_id' => $organization->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Active,
            ]);
            $organization->setRelation('subscription', $subscription);
        }

        $start = $startsAt ? Carbon::instance($startsAt)->utc() : now()->utc();
        $end = $endsAt ? Carbon::instance($endsAt)->utc() : $plan->periodEndFrom($start)->utc();

        // Idempotency check 1: before entering transaction
        $existing = SubscriptionEntitlement::query()
            ->where('subscription_id', $subscription->id)
            ->where('source', SubscriptionEntitlement::SOURCE_ADMIN)
            ->whereNull('revoked_at')
            ->where('plan_id', $plan->id)
            ->where('starts_at', $start)
            ->where('ends_at', $end)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($organization, $subscription, $plan, $start, $end, $reason, $metadata): SubscriptionEntitlement {
            // Idempotency check 2: inside transaction lock
            $existing = SubscriptionEntitlement::query()
                ->where('subscription_id', $subscription->id)
                ->where('source', SubscriptionEntitlement::SOURCE_ADMIN)
                ->whereNull('revoked_at')
                ->where('plan_id', $plan->id)
                ->where('starts_at', $start)
                ->where('ends_at', $end)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            try {
                $entitlement = SubscriptionEntitlement::query()->create([
                    'organization_id' => $organization->id,
                    'subscription_id' => $subscription->id,
                    'invoice_id' => null,
                    'plan_id' => $plan->id,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'granted_at' => now(),
                    'source' => SubscriptionEntitlement::SOURCE_ADMIN,
                    'metadata' => array_merge([
                        'reason' => $reason ?? 'admin_assignment',
                    ], $metadata),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                return SubscriptionEntitlement::query()
                    ->where('subscription_id', $subscription->id)
                    ->where('source', SubscriptionEntitlement::SOURCE_ADMIN)
                    ->whereNull('revoked_at')
                    ->where('starts_at', $start)
                    ->where('ends_at', $end)
                    ->firstOrFail();
            }

            $this->updateSubscriptionSummary($subscription, $entitlement);

            SubscriptionEntitlementGranted::dispatch($entitlement);

            return $entitlement;
        }, 5);
    }

    /**
     * Grant an explicit one-time legacy migration entitlement for legitimate existing
     * subscribers predating the authoritative invoice engine where proven period evidence exists.
     */
    public function grantLegacyMigration(
        Organization $organization,
        Plan $plan,
        DateTimeInterface $startsAt,
        DateTimeInterface $endsAt,
        array $metadata = [],
        ?Subscription $subscription = null,
    ): SubscriptionEntitlement {
        $subscription = $subscription ?? $organization->subscription;
        if (! $subscription) {
            throw new DomainException("Cannot grant migration entitlement: organization {$organization->id} has no subscription.");
        }

        $start = Carbon::instance($startsAt);
        $end = Carbon::instance($endsAt);

        if ($end->lt($start)) {
            throw new DomainException('Cannot grant migration entitlement: ends_at cannot precede starts_at.');
        }

        $existing = SubscriptionEntitlement::query()
            ->where('subscription_id', $subscription->id)
            ->where('source', SubscriptionEntitlement::SOURCE_LEGACY_MIGRATION)
            ->whereNull('revoked_at')
            ->where('plan_id', $plan->id)
            ->where('starts_at', $start)
            ->where('ends_at', $end)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($organization, $subscription, $plan, $start, $end, $metadata): SubscriptionEntitlement {
            $existing = SubscriptionEntitlement::query()
                ->where('subscription_id', $subscription->id)
                ->where('source', SubscriptionEntitlement::SOURCE_LEGACY_MIGRATION)
                ->whereNull('revoked_at')
                ->where('plan_id', $plan->id)
                ->where('starts_at', $start)
                ->where('ends_at', $end)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            try {
                $entitlement = SubscriptionEntitlement::query()->create([
                    'organization_id' => $organization->id,
                    'subscription_id' => $subscription->id,
                    'invoice_id' => null,
                    'plan_id' => $plan->id,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'granted_at' => now(),
                    'source' => SubscriptionEntitlement::SOURCE_LEGACY_MIGRATION,
                    'metadata' => [
                        'migration_version' => $metadata['migration_version'] ?? '1.0',
                        'previous_subscription_status' => $metadata['previous_subscription_status'] ?? $subscription->status->value,
                        'previous_plan_id' => $metadata['previous_plan_id'] ?? $subscription->plan_id,
                        'previous_renews_at' => $metadata['previous_renews_at'] ?? $subscription->renews_at?->toIso8601String(),
                        'migration_timestamp' => $metadata['migration_timestamp'] ?? now()->toIso8601String(),
                    ],
                ]);
            } catch (UniqueConstraintViolationException $e) {
                return SubscriptionEntitlement::query()
                    ->where('subscription_id', $subscription->id)
                    ->where('source', SubscriptionEntitlement::SOURCE_LEGACY_MIGRATION)
                    ->whereNull('revoked_at')
                    ->where('starts_at', $start)
                    ->where('ends_at', $end)
                    ->firstOrFail();
            }

            $this->updateSubscriptionSummary($subscription, $entitlement);

            SubscriptionEntitlementGranted::dispatch($entitlement);

            return $entitlement;
        }, 5);
    }

    /**
     * Advance subscription summary mutable fields strictly when the given entitlement
     * is authoritative for the current or newest subscription period.
     *
     * Invariants:
     * - Never move renews_at backwards.
     * - Never regress plan_id from an older historical entitlement.
     * - Only mark status = Active when entitlement is current or future.
     */
    public function updateSubscriptionSummary(Subscription $subscription, SubscriptionEntitlement $newEntitlement): void
    {
        $latestEntitlement = $subscription->entitlements()
            ->whereNull('revoked_at')
            ->orderByDesc('ends_at')
            ->orderByDesc('id')
            ->first();

        if ($latestEntitlement === null) {
            $latestEntitlement = $newEntitlement;
        }

        // Authoritative only if it is the latest recorded entitlement AND not older than current renews_at
        $isAuthoritative = ($latestEntitlement->id === $newEntitlement->id)
            && ($subscription->renews_at === null || $newEntitlement->ends_at->gte($subscription->renews_at));

        if ($isAuthoritative) {
            // Never move renews_at backwards
            if ($subscription->renews_at === null || $newEntitlement->ends_at->gte($subscription->renews_at)) {
                $subscription->renews_at = $newEntitlement->ends_at->copy();
            }

            $subscription->plan_id = $newEntitlement->plan_id;

            if ($newEntitlement->isCurrent() || $newEntitlement->ends_at->isFuture()) {
                $subscription->status = SubscriptionStatus::Active;
                $subscription->trial_ends_at = null;
                $subscription->ends_at = null;
            }
        } else {
            // Historical settlement:
            // Do NOT regress plan_id.
            // Do NOT move renews_at backwards.
            // Only set Active if this historical entitlement happens to be current right now.
            if ($newEntitlement->isCurrent() && ! $subscription->status->allowsBroadcast()) {
                $subscription->status = SubscriptionStatus::Active;
            }
        }

        $subscription->save();
    }

    public function revoke(SubscriptionEntitlement $entitlement, ?string $reason = null): SubscriptionEntitlement
    {
        return $entitlement->revoke($reason);
    }
}
