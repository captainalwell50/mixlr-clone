<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionEntitlement extends Model
{
    use HasFactory;

    public const SOURCE_INVOICE = 'invoice';
    public const SOURCE_ADMIN = 'admin';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_LEGACY_MIGRATION = 'legacy_migration';

    protected $fillable = [
        'organization_id',
        'subscription_id',
        'invoice_id',
        'plan_id',
        'starts_at',
        'ends_at',
        'granted_at',
        'revoked_at',
        'source',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'granted_at' => 'datetime',
            'revoked_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function isValidAt(?CarbonInterface $time = null): bool
    {
        $time = $time ?? now();

        return $this->revoked_at === null
            && $this->starts_at <= $time
            && $this->ends_at >= $time;
    }

    public function isCurrent(): bool
    {
        return $this->isValidAt(now());
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function revoke(?string $reason = null): self
    {
        $meta = $this->metadata ?? [];
        if ($reason !== null) {
            $meta['revoked_reason'] = $reason;
        }

        $this->update([
            'revoked_at' => now(),
            'metadata' => $meta,
        ]);

        return $this;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function scopeCurrent(Builder $query, ?CarbonInterface $time = null): Builder
    {
        $t = $time ?? now();

        return $query->whereNull('revoked_at')
            ->where('starts_at', '<=', $t)
            ->where('ends_at', '>=', $t);
    }
}
