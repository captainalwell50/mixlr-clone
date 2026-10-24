<?php

namespace App\Events;

use App\Models\SubscriptionEntitlement;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SubscriptionEntitlementGranted
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public SubscriptionEntitlement $entitlement
    ) {}
}
