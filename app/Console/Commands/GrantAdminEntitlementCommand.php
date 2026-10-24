<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Models\SubscriptionEntitlement;
use App\Services\SubscriptionEntitlementService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class GrantAdminEntitlementCommand extends Command
{
    protected $signature = 'billing:grant-admin-entitlement
                            {subscription : The ID of the subscription (e.g. 2)}
                            {--ends-at= : Explicit expiration timestamp (e.g. "2026-11-30 23:59:59" or "2026-12-31")}
                            {--starts-at= : Explicit start timestamp (defaults to current time)}
                            {--reason=legacy_access_continuity : Administrative grant reason}
                            {--migration-version=phase4 : Migration version label}
                            {--dry-run : Preview without modifying the database}';

    protected $description = 'Explicitly grant an administrative subscription entitlement with operator-chosen period boundaries.';

    public function handle(SubscriptionEntitlementService $service): int
    {
        $subId = $this->argument('subscription');
        $subscription = Subscription::query()->with(['organization', 'plan'])->find($subId);

        if (! $subscription) {
            $this->error("Subscription #{$subId} not found.");

            return self::FAILURE;
        }

        $endsAtRaw = $this->option('ends-at');
        if (empty($endsAtRaw)) {
            $this->error('The --ends-at option is strictly required. The operator must explicitly specify the expiration timestamp.');
            $this->line('Example: php artisan billing:grant-admin-entitlement 2 --ends-at="2026-11-30 23:59:59"');

            return self::FAILURE;
        }

        try {
            $endsAt = Carbon::parse($endsAtRaw);
        } catch (\Throwable $e) {
            $this->error("Invalid --ends-at timestamp: {$endsAtRaw}");

            return self::FAILURE;
        }

        $startsAtRaw = $this->option('starts-at');
        try {
            $startsAt = $startsAtRaw ? Carbon::parse($startsAtRaw) : now();
        } catch (\Throwable $e) {
            $this->error("Invalid --starts-at timestamp: {$startsAtRaw}");

            return self::FAILURE;
        }

        if ($endsAt->lte($startsAt)) {
            $this->error("Expiration timestamp ({$endsAt->toDateTimeString()}) must be after start timestamp ({$startsAt->toDateTimeString()}).");

            return self::FAILURE;
        }

        $org = $subscription->organization;
        $plan = $subscription->plan;

        if (! $org || ! $plan) {
            $this->error("Subscription #{$subId} is missing an associated organization or plan.");

            return self::FAILURE;
        }

        $reason = (string) $this->option('reason');
        $metadata = [
            'reason' => $reason,
            'migration_version' => (string) $this->option('migration-version'),
            'previous_status' => $subscription->status->value,
            'previous_plan_id' => $subscription->plan_id,
            'previous_renews_at' => $subscription->renews_at?->toIso8601String(),
            'migration_timestamp' => now()->toIso8601String(),
        ];

        $dryRun = (bool) $this->option('dry-run');

        $this->table(
            ['Field', 'Value'],
            [
                ['Subscription ID', $subscription->id],
                ['Organization', "{$org->name} (ID: {$org->id})"],
                ['Plan', "{$plan->name} (ID: {$plan->id})"],
                ['Starts At', $startsAt->toDateTimeString()],
                ['Ends At', $endsAt->toDateTimeString()],
                ['Source', SubscriptionEntitlement::SOURCE_ADMIN],
                ['Reason', $reason],
                ['Metadata', json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)],
                ['Mode', $dryRun ? 'DRY-RUN (No database writes)' : 'APPLY (Database write)'],
            ]
        );

        if ($dryRun) {
            $this->info("DRY-RUN COMPLETE: Would grant admin entitlement to Subscription #{$subscription->id} until {$endsAt->toDateTimeString()}.");

            return self::SUCCESS;
        }

        try {
            $entitlement = $service->grantAdminComplimentary(
                organization: $org,
                plan: $plan,
                startsAt: $startsAt,
                endsAt: $endsAt,
                reason: $reason,
                metadata: $metadata,
                subscription: $subscription,
            );

            $this->info("SUCCESS: Administrative entitlement granted (ID: #{$entitlement->id}).");
            $this->line("Subscription #{$subscription->id} renews_at is now: {$subscription->fresh()->renews_at?->toDateTimeString()}");
            $this->line("Broadcasting entitlement is now ACTIVE until {$endsAt->toDateTimeString()}.");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error("Failed to grant entitlement: {$e->getMessage()}");

            return self::FAILURE;
        }
    }
}
