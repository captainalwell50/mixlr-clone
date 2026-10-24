<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Entitlement Enforcement
    |--------------------------------------------------------------------------
    |
    | When false, the legacy subscription status behavior remains authoritative
    | for allowsBroadcast(), while entitlement resolution runs in shadow mode.
    | When true, allowsBroadcast() strictly requires an active, valid
    | SubscriptionEntitlement record for paid subscriptions.
    |
    */
    'entitlement_enforcement' => (bool) env('BILLING_ENTITLEMENT_ENFORCEMENT', false),

    /*
    |--------------------------------------------------------------------------
    | Free plan window
    |--------------------------------------------------------------------------
    |
    | New channels start on Free with broadcast access for this many days
    | from signup. After that they must subscribe. Reminder emails go out
    | this many days before the window ends.
    |
    */

    'free_days' => (int) env('BILLING_FREE_DAYS', 30),

    'reminder_days' => (int) env('BILLING_FREE_REMINDER_DAYS', 7),

    /*
    | Pending Paystack checkouts are confirmed server-to-server when the
    | browser callback or webhook is dropped.
    */
    'confirm_grace_seconds' => (int) env('BILLING_CONFIRM_GRACE_SECONDS', 90),

    'confirm_retry_seconds' => (int) env('BILLING_CONFIRM_RETRY_SECONDS', 90),

    'confirm_lookback_days' => (int) env('BILLING_CONFIRM_LOOKBACK_DAYS', 3),

    /*
    | Hosted checkout is a one-time charge (all dashboard channels). After a
    | successful payment we create a Paystack subscription for auto-renew
    | when the authorization is reusable (typically card).
    */
    'paystack_channels' => [
        'card',
        'bank',
        'ussd',
        'qr',
        'mobile_money',
        'bank_transfer',
    ],

];
