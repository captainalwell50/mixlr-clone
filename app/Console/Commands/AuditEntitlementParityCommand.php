<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use Illuminate\Console\Command;

class AuditEntitlementParityCommand extends Command
{
    protected $signature = 'billing:audit-entitlement-parity
                            {--subscription= : Filter by specific subscription ID}
                            {--organization= : Filter by specific organization ID}';

    protected $description = 'Perform a read-only parity audit comparing legacy subscription broadcast access with Phase 4 entitlement-based access.';

    public function handle(): int
    {
        $query = Subscription::query()->with(['organization', 'plan', 'entitlements']);

        if ($subId = $this->option('subscription')) {
            $query->where('id', $subId);
        }

        if ($orgId = $this->option('organization')) {
            $query->where('organization_id', $orgId);
        }

        $subscriptions = $query->orderBy('id')->get();

        $rows = [];
        $matchAllowed = 0;
        $matchDenied = 0;
        $oldAllowedNewDenied = 0;
        $oldDeniedNewAllowed = 0;

        foreach ($subscriptions as $sub) {
            $legacy = $sub->legacyAllowsBroadcast();
            $entitlement = $sub->entitlementAllowsBroadcast();

            if ($legacy && $entitlement) {
                $classification = 'MATCH_ALLOWED';
                $matchAllowed++;
            } elseif (! $legacy && ! $entitlement) {
                $classification = 'MATCH_DENIED';
                $matchDenied++;
            } elseif ($legacy && ! $entitlement) {
                $classification = 'OLD_ALLOWED_NEW_DENIED';
                $oldAllowedNewDenied++;
            } else {
                $classification = 'OLD_DENIED_NEW_ALLOWED';
                $oldDeniedNewAllowed++;
            }

            $rows[] = [
                'ID' => $sub->id,
                'Org' => $sub->organization?->name ?? "Org #{$sub->organization_id}",
                'Plan' => $sub->plan?->name ?? 'None',
                'Status' => $sub->status->value,
                'Renews At' => $sub->renews_at?->format('Y-m-d H:i') ?? 'NULL',
                'Legacy' => $legacy ? 'ALLOWED' : 'DENIED',
                'Entitlement' => $entitlement ? 'ALLOWED' : 'DENIED',
                'Classification' => $classification,
            ];
        }

        $this->table(
            ['ID', 'Org', 'Plan', 'Status', 'Renews At', 'Legacy', 'Entitlement', 'Classification'],
            $rows
        );

        $this->newLine();
        $this->info('--- Parity Audit Summary ---');
        $this->line("Total Subscriptions Audited: {$subscriptions->count()}");
        $this->line("MATCH_ALLOWED:              {$matchAllowed}");
        $this->line("MATCH_DENIED:               {$matchDenied}");
        $this->line("OLD_ALLOWED_NEW_DENIED:     {$oldAllowedNewDenied}");
        $this->line("OLD_DENIED_NEW_ALLOWED:     {$oldDeniedNewAllowed}");

        if ($oldAllowedNewDenied > 0) {
            $this->error("CRITICAL RISK: {$oldAllowedNewDenied} active creator(s) would LOSE broadcast access under enforcement!");
        }

        if ($oldDeniedNewAllowed > 0) {
            $this->warn("REVIEW REQUIRED: {$oldDeniedNewAllowed} inactive creator(s) would GAIN unexpected access under enforcement!");
        }

        if ($oldAllowedNewDenied === 0 && $oldDeniedNewAllowed === 0) {
            $this->info('PARITY PERFECT: Zero access regressions or unexpected grants detected.');
        }

        return self::SUCCESS;
    }
}
