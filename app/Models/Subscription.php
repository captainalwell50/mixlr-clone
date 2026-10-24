<?php

namespace App\Models;

use App\Enums\SubscriptionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subscription extends Model
{
    protected $fillable = [
        'organization_id',
        'plan_id',
        'status',
        'paystack_subscription_code',
        'paystack_email_token',
        'paystack_customer_code',
        'trial_ends_at',
        'ends_at',
        'renews_at',
        'free_reminder_sent_at',
        'free_expired_notified_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'trial_ends_at' => 'datetime',
            'ends_at' => 'datetime',
            'renews_at' => 'datetime',
            'free_reminder_sent_at' => 'datetime',
            'free_expired_notified_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function entitlements(): HasMany
    {
        return $this->hasMany(SubscriptionEntitlement::class);
    }

    public function hasCurrentEntitlement(?\Carbon\CarbonInterface $time = null): bool
    {
        $time = $time ?? now();

        return $this->entitlements()
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', $time)
            ->where('ends_at', '>=', $time)
            ->exists();
    }

    public function currentEntitlement(?\Carbon\CarbonInterface $time = null): ?SubscriptionEntitlement
    {
        $time = $time ?? now();

        return $this->entitlements()
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', $time)
            ->where('ends_at', '>=', $time)
            ->orderByDesc('ends_at')
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
    }

    public function isOnFreePeriod(): bool
    {
        $this->loadMissing('plan');

        if ($this->plan === null) {
            return true;
        }

        return $this->plan->isFree();
    }

    public function legacyAllowsBroadcast(): bool
    {
        if ($this->status === SubscriptionStatus::Trialing || $this->isOnFreePeriod()) {
            return $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
        }

        return $this->status->allowsBroadcast();
    }

    public function entitlementAllowsBroadcast(?\Carbon\CarbonInterface $time = null): bool
    {
        if ($this->status === SubscriptionStatus::Trialing || $this->isOnFreePeriod()) {
            return $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
        }

        return $this->hasCurrentEntitlement($time);
    }

    public function allowsBroadcast(): bool
    {
        $legacy = $this->legacyAllowsBroadcast();
        $entitlement = $this->entitlementAllowsBroadcast();

        if (config('billing.entitlement_enforcement', false)) {
            return $entitlement;
        }

        if ($legacy !== $entitlement) {
            \Illuminate\Support\Facades\Log::warning('Billing entitlement parity mismatch in shadow mode', [
                'subscription_id' => $this->id,
                'organization_id' => $this->organization_id,
                'status' => $this->status->value,
                'legacy_allowed' => $legacy,
                'entitlement_allowed' => $entitlement,
            ]);
        }

        return $legacy;
    }

    public function isActive(): bool
    {
        return $this->allowsBroadcast();
    }

    public function needsUpgradeCta(): bool
    {
        return $this->isOnFreePeriod() || ! $this->allowsBroadcast();
    }

    public function freeDaysRemaining(): ?int
    {
        if (! $this->isOnFreePeriod() || $this->trial_ends_at === null) {
            return null;
        }

        if ($this->trial_ends_at->isPast()) {
            return 0;
        }

        return max(0, (int) now()->startOfDay()->diffInDays($this->trial_ends_at->copy()->startOfDay()));
    }

    public function renewalAt(): ?\Carbon\CarbonInterface
    {
        if ($this->isOnFreePeriod() || ! $this->status->allowsBroadcast()) {
            return null;
        }

        $this->loadMissing('plan');

        $next = $this->renews_at?->copy()
            ?? $this->plan?->periodEndFrom($this->updated_at ?? now())
            ?? now()->addMonth();

        $guard = 0;
        while ($next->copy()->endOfDay()->isPast() && $guard++ < 48) {
            $next = $this->plan?->periodEndFrom($next) ?? $next->copy()->addMonth();
        }

        return $next;
    }

    public function renewalDaysRemaining(): ?int
    {
        $at = $this->renewalAt();
        if ($at === null) {
            return null;
        }

        return max(0, (int) now()->startOfDay()->diffInDays($at->copy()->startOfDay()));
    }
}
