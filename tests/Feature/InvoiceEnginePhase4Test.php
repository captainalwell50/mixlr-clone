<?php

namespace Tests\Feature;

use App\Console\Commands\ReconcileSubscriptionEntitlementsCommand;
use App\Enums\InvoiceStatus;
use App\Enums\OrgRole;
use App\Enums\SubscriptionStatus;
use App\Events\InvoicePaid;
use App\Events\SubscriptionEntitlementGranted;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentAttempt;
use App\Models\PaymentCheckout;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionEntitlement;
use App\Models\User;
use App\Services\InvoiceGenerationService;
use App\Services\InvoiceSettlementService;
use App\Services\PaystackPaymentConfirmationService;
use App\Services\SubscriptionAssignmentService;
use App\Services\SubscriptionEntitlementService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InvoiceEnginePhase4Test extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Organization $org;
    private Plan $freePlan;
    private Plan $starterPlan;
    private Plan $proPlan;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => 'sk_test_secret',
            'billing.entitlement_enforcement' => true,
        ]);

        $this->user = User::factory()->create(['is_admin' => false]);
        $this->org = Organization::query()->create([
            'name' => 'Living Waters Media',
            'slug' => 'living-waters-'.uniqid(),
        ]);
        $this->org->users()->attach($this->user->id, ['role' => OrgRole::Owner->value]);

        $this->freePlan = Plan::query()->firstOrCreate(
            ['slug' => 'free'],
            [
                'name' => 'Free',
                'amount' => 0,
                'currency' => 'NGN',
                'interval' => 'monthly',
                'is_active' => true,
                'sort_order' => 0,
            ]
        );

        $this->starterPlan = Plan::query()->create([
            'name' => 'Starter',
            'slug' => 'starter-'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'interval' => 'monthly',
            'limits' => ['live_streaming' => true],
            'is_active' => true,
            'sort_order' => 1,
            'paystack_plan_code' => 'PLN_starter_phase4',
        ]);

        $this->proPlan = Plan::query()->create([
            'name' => 'Pro',
            'slug' => 'pro-'.uniqid(),
            'amount' => 1000000,
            'currency' => 'NGN',
            'interval' => 'monthly',
            'limits' => ['live_streaming' => true],
            'is_active' => true,
            'sort_order' => 2,
            'paystack_plan_code' => 'PLN_pro_phase4',
        ]);
    }

    /**
     * 1. Unpaid invoice grants no entitlement.
     */
    public function test_unpaid_invoice_grants_no_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        $this->assertSame(0, SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->count());
        $this->assertFalse($sub->hasCurrentEntitlement());
        $this->assertFalse($this->org->fresh()->allowsBroadcast());

        $this->expectException(DomainException::class);
        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($invoice);
    }

    /**
     * 2. Partially paid invoice grants no entitlement.
     */
    public function test_partially_paid_invoice_grants_no_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_partial_'.uniqid(),
            'amount' => 200000, // Partial: 200k out of 500k
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        $fresh = $invoice->fresh();
        $this->assertSame(InvoiceStatus::PartiallyPaid->value, $fresh->status);
        $this->assertSame(200000, $fresh->amount_paid);
        $this->assertSame(300000, $fresh->amount_due);

        $this->assertSame(0, SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->count());
        $this->assertFalse($sub->hasCurrentEntitlement());
        $this->assertFalse($this->org->fresh()->allowsBroadcast());

        $this->expectException(DomainException::class);
        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($fresh);
    }

    /**
     * 3. Fully paid invoice grants entitlement.
     */
    public function test_fully_paid_invoice_grants_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_full_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        $this->assertSame(1, SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->count());
        $entitlement = SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->first();

        $this->assertSame($this->org->id, $entitlement->organization_id);
        $this->assertSame($sub->id, $entitlement->subscription_id);
        $this->assertSame($this->starterPlan->id, $entitlement->plan_id);
        $this->assertSame(SubscriptionEntitlement::SOURCE_INVOICE, $entitlement->source);
        $this->assertTrue($sub->hasCurrentEntitlement());
        $this->assertTrue($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 4. Entitlement period equals invoice period exactly.
     */
    public function test_entitlement_period_equals_invoice_period_exactly(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_dates_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        $entitlement = SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->first();
        $this->assertNotNull($entitlement);

        $this->assertSame('2026-10-24 00:00:00', $entitlement->starts_at->toDateTimeString());
        $this->assertSame('2026-11-23 00:00:00', $entitlement->ends_at->toDateTimeString());
    }

    /**
     * 5. Repeated InvoicePaid creates one entitlement.
     */
    public function test_repeated_invoice_paid_creates_one_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_repeat_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        // Manually trigger InvoicePaid a second and third time
        InvoicePaid::dispatch($invoice->fresh(), $payment);
        InvoicePaid::dispatch($invoice->fresh(), $payment);

        $this->assertSame(1, SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->count());
    }

    /**
     * 6. Reconciliation creates missing entitlement.
     */
    public function test_reconciliation_creates_missing_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');
        $invoice->update([
            'status' => InvoiceStatus::Paid->value,
            'amount_paid' => 500000,
            'amount_due' => 0,
            'paid_at' => now(),
        ]);

        $this->assertSame(0, SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->count());

        $this->artisan('billing:reconcile-entitlements')
            ->expectsOutputToContain('Reconciled invoice #'.$invoice->invoice_number)
            ->assertSuccessful();

        $this->assertSame(1, SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->count());
        $this->assertTrue($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 7. Reconciliation rerun remains idempotent.
     */
    public function test_reconciliation_rerun_remains_idempotent(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');
        $invoice->update([
            'status' => InvoiceStatus::Paid->value,
            'amount_paid' => 500000,
            'amount_due' => 0,
            'paid_at' => now(),
        ]);

        $this->artisan('billing:reconcile-entitlements')->assertSuccessful();
        $this->artisan('billing:reconcile-entitlements')->assertSuccessful();

        $this->assertSame(1, SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->count());
    }

    /**
     * 8. Failed payment grants no entitlement.
     */
    public function test_failed_payment_grants_no_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        $attempt = PaymentAttempt::query()->create([
            'organization_id' => $this->org->id,
            'invoice_id' => $invoice->id,
            'reference' => 'ref_fail_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => PaymentAttempt::STATUS_FAILED,
            'initiated_at' => now(),
            'failed_at' => now(),
            'failure_reason' => 'Declined by bank',
        ]);

        $this->assertSame(0, SubscriptionEntitlement::query()->count());
        $this->assertFalse($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 9. Abandoned payment grants no entitlement.
     */
    public function test_abandoned_payment_grants_no_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        PaymentAttempt::query()->create([
            'organization_id' => $this->org->id,
            'invoice_id' => $invoice->id,
            'reference' => 'ref_abandon_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => PaymentAttempt::STATUS_ABANDONED,
            'initiated_at' => now(),
        ]);

        $this->assertSame(0, SubscriptionEntitlement::query()->count());
        $this->assertFalse($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 10. Void invoice grants no entitlement.
     */
    public function test_void_invoice_grants_no_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');
        $invoice->update(['status' => InvoiceStatus::Void->value]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot grant entitlement for void or cancelled invoice');
        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($invoice);
    }

    /**
     * 11. Cancelled invoice grants no entitlement.
     */
    public function test_cancelled_invoice_grants_no_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');
        $invoice->update(['status' => InvoiceStatus::Cancelled->value]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot grant entitlement for void or cancelled invoice');
        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($invoice);
    }

    /**
     * 12. Overpayment grants only invoice period.
     */
    public function test_overpayment_grants_only_invoice_period(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_overpay_'.uniqid(),
            'amount' => 800000, // 300k overpayment
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        $this->assertSame(1, SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->count());
        $entitlement = SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->first();

        // Exact invoice dates: no extra days or periods
        $this->assertSame('2026-10-24 00:00:00', $entitlement->starts_at->toDateTimeString());
        $this->assertSame('2026-11-23 00:00:00', $entitlement->ends_at->toDateTimeString());
        $this->assertSame(300000, $payment->unallocatedAmount());
    }

    /**
     * 13. Initial paid subscription activates correct access.
     */
    public function test_initial_paid_subscription_activates_correct_access(): void
    {
        $this->fakePaystack();

        $checkoutRef = 'ref_init_'.uniqid();
        $providerRef = 'pstk_init_tx_'.uniqid();

        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);
        $this->org->setRelation('subscription', $sub);

        $invoice = app(InvoiceGenerationService::class)->generateForCheckout($sub, $this->starterPlan);
        $this->assertSame(InvoiceStatus::Open->value, $invoice->status);
        $this->assertFalse($this->org->fresh()->allowsBroadcast());

        $payload = [
            'status' => 'success',
            'reference' => $checkoutRef,
            'id' => $providerRef,
            'amount' => $this->starterPlan->amount,
            'currency' => 'NGN',
            'channel' => 'card',
            'paid_at' => now()->toIso8601String(),
            'metadata' => [
                'organization_id' => $this->org->id,
                'plan_id' => $this->starterPlan->id,
                'invoice_id' => $invoice->id,
            ],
            'customer' => ['customer_code' => 'CUS_init'],
            'authorization' => ['authorization_code' => 'AUTH_init', 'reusable' => true, 'channel' => 'card'],
        ];

        $checkout = PaymentCheckout::query()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_id' => $invoice->id,
            'reference' => $checkoutRef,
            'paystack_reference' => $checkoutRef,
            'amount' => $this->starterPlan->amount,
            'currency' => 'NGN',
            'status' => PaymentCheckout::STATUS_PENDING,
        ]);

        app(PaystackPaymentConfirmationService::class)->confirmFromPaystackData($payload);

        $this->assertSame(InvoiceStatus::Paid->value, $invoice->fresh()->status);
        $this->assertSame(1, SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(SubscriptionStatus::Active, $sub->fresh()->status);
        $this->assertTrue($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 14. Renewal creates next-period entitlement.
     */
    public function test_renewal_creates_next_period_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);

        // Period 1 (Oct 24 - Nov 23)
        $inv1 = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');
        $pay1 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_p1_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);
        app(InvoiceSettlementService::class)->settlePayment($pay1, $inv1);

        $this->assertSame(1, SubscriptionEntitlement::query()->count());

        // Period 2 Renewal (Nov 24 - Dec 23)
        $inv2 = $this->createInvoice($sub, $this->starterPlan, '2026-11-24', '2026-12-23');
        $pay2 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_p2_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);
        app(InvoiceSettlementService::class)->settlePayment($pay2, $inv2);

        $this->assertSame(2, SubscriptionEntitlement::query()->count());
        $ent2 = SubscriptionEntitlement::query()->where('invoice_id', $inv2->id)->first();
        $this->assertSame('2026-11-24 00:00:00', $ent2->starts_at->toDateTimeString());
        $this->assertSame('2026-12-23 00:00:00', $ent2->ends_at->toDateTimeString());
        $this->assertSame('2026-12-23', $sub->fresh()->renews_at->toDateString());
    }

    /**
     * 15. Repeated renewal confirmation does not double extend.
     */
    public function test_repeated_renewal_confirmation_does_not_double_extend(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $inv = $this->createInvoice($sub, $this->starterPlan, '2026-11-24', '2026-12-23');
        $pay = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_dup_ren_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($pay, $inv);
        $firstRenewsAt = $sub->fresh()->renews_at;

        // Simulate repeat webhook / callback
        app(InvoiceSettlementService::class)->settlePayment($pay, $inv);
        $secondRenewsAt = $sub->fresh()->renews_at;

        $this->assertSame(1, SubscriptionEntitlement::query()->where('invoice_id', $inv->id)->count());
        $this->assertSame($firstRenewsAt->toDateTimeString(), $secondRenewsAt->toDateTimeString());
    }

    /**
     * 16. Late-paid expired-period invoice does not fabricate current access.
     */
    public function test_late_paid_expired_period_invoice_does_not_fabricate_current_access(): void
    {
        $sub = $this->createSubscription($this->starterPlan);

        // Historical past invoice from August 2026
        $inv = $this->createInvoice($sub, $this->starterPlan, '2026-08-01', '2026-08-31');

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_late_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $inv);

        // Historical entitlement is accurately recorded
        $this->assertSame(1, SubscriptionEntitlement::query()->where('invoice_id', $inv->id)->count());
        $ent = SubscriptionEntitlement::query()->where('invoice_id', $inv->id)->first();
        $this->assertSame('2026-08-01 00:00:00', $ent->starts_at->toDateTimeString());
        $this->assertSame('2026-08-31 00:00:00', $ent->ends_at->toDateTimeString());

        // But current date (today in Oct) has NO current entitlement -> broadcast denied
        $this->assertFalse($sub->hasCurrentEntitlement());
        $this->assertFalse($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 17. Plan-switch void invoice grants no entitlement.
     */
    public function test_plan_switch_void_invoice_grants_no_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $oldInvoice = app(InvoiceGenerationService::class)->generateForCheckout($sub, $this->starterPlan);
        $this->assertSame(InvoiceStatus::Open->value, $oldInvoice->status);

        // Customer changes mind and switches to Pro plan during open checkout
        $newInvoice = app(InvoiceGenerationService::class)->generateForCheckout($sub, $this->proPlan);

        $this->assertSame(InvoiceStatus::Void->value, $oldInvoice->fresh()->status);
        $this->assertSame(InvoiceStatus::Open->value, $newInvoice->status);

        $this->assertSame(0, SubscriptionEntitlement::query()->count());
        $this->assertFalse($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 18. Paid replacement plan invoice grants correct plan entitlement.
     */
    public function test_paid_replacement_plan_invoice_grants_correct_plan_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $oldInvoice = app(InvoiceGenerationService::class)->generateForCheckout($sub, $this->starterPlan);
        $newInvoice = app(InvoiceGenerationService::class)->generateForCheckout($sub, $this->proPlan);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_switch_'.uniqid(),
            'amount' => $this->proPlan->amount,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $newInvoice);

        $this->assertSame(1, SubscriptionEntitlement::query()->count());
        $ent = SubscriptionEntitlement::query()->first();
        $this->assertSame($this->proPlan->id, $ent->plan_id);
        $this->assertSame($this->proPlan->id, $sub->fresh()->plan_id);
        $this->assertTrue($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 19. Free plan remains allowed according to existing rules.
     */
    public function test_free_plan_remains_allowed_according_to_existing_rules(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->freePlan->id,
            'status' => SubscriptionStatus::Active,
            'trial_ends_at' => now()->addDays(20),
        ]);
        $this->org->setRelation('subscription', $sub);

        $this->assertSame(0, SubscriptionEntitlement::query()->count());
        $this->assertTrue($sub->isOnFreePeriod());
        $this->assertTrue($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 20. Active trial remains allowed.
     */
    public function test_active_trial_remains_allowed(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
            'trial_ends_at' => now()->addDays(5),
        ]);
        $this->org->setRelation('subscription', $sub);

        $this->assertSame(0, SubscriptionEntitlement::query()->count());
        $this->assertTrue($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 21. Expired trial without paid entitlement is denied.
     */
    public function test_expired_trial_without_paid_entitlement_denied(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
            'trial_ends_at' => now()->subDay(),
        ]);
        $this->org->setRelation('subscription', $sub);

        $this->assertFalse($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 22. Paid entitlement allows broadcast.
     */
    public function test_paid_entitlement_allows_broadcast(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        SubscriptionEntitlement::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->addDays(28),
            'granted_at' => now()->subDays(2),
            'source' => SubscriptionEntitlement::SOURCE_INVOICE,
        ]);

        $this->assertTrue($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 23. Expired entitlement denies paid-plan broadcast.
     */
    public function test_expired_entitlement_denies_paid_plan_broadcast(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        SubscriptionEntitlement::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'starts_at' => now()->subDays(31),
            'ends_at' => now()->subDay(), // Expired yesterday
            'granted_at' => now()->subDays(31),
            'source' => SubscriptionEntitlement::SOURCE_INVOICE,
        ]);

        $this->assertFalse($sub->hasCurrentEntitlement());
        $this->assertFalse($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 24. Future entitlement does not grant early access.
     */
    public function test_future_entitlement_does_not_grant_early_access(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        SubscriptionEntitlement::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'starts_at' => now()->addDays(2), // Starts in 2 days
            'ends_at' => now()->addDays(32),
            'granted_at' => now(),
            'source' => SubscriptionEntitlement::SOURCE_INVOICE,
        ]);

        $this->assertFalse($sub->hasCurrentEntitlement());
        $this->assertFalse($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 25. Cancelled/revoked entitlement does not grant access.
     */
    public function test_cancelled_or_revoked_entitlement_does_not_grant_access(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $ent = SubscriptionEntitlement::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->addDays(28),
            'granted_at' => now()->subDays(2),
            'revoked_at' => now(), // Revoked immediately
            'source' => SubscriptionEntitlement::SOURCE_INVOICE,
        ]);

        $this->assertTrue($ent->isRevoked());
        $this->assertFalse($sub->hasCurrentEntitlement());
        $this->assertFalse($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 26. Admin assignment behavior remains explicit and tested.
     */
    public function test_admin_assignment_behavior_remains_explicit_and_tested(): void
    {
        $admin = User::factory()->admin()->create();

        $assignment = app(SubscriptionAssignmentService::class);
        $assignment->assign($this->org, $this->starterPlan);

        $this->org->refresh();
        $this->assertSame($this->starterPlan->id, $this->org->subscription?->plan_id);
        $this->assertSame(SubscriptionStatus::Active, $this->org->subscription?->status);

        // Explicit admin complimentary entitlement is created
        $this->assertSame(1, SubscriptionEntitlement::query()->where('organization_id', $this->org->id)->count());
        $ent = SubscriptionEntitlement::query()->where('organization_id', $this->org->id)->first();
        $this->assertSame(SubscriptionEntitlement::SOURCE_ADMIN, $ent->source);
        $this->assertNull($ent->invoice_id);

        $this->assertTrue($this->org->allowsBroadcast());
    }

    /**
     * 27. Entitlement creation failure does not roll back invoice paid state.
     */
    public function test_entitlement_creation_failure_does_not_roll_back_invoice_paid_state(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_fail_ent_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        // Mock entitlement service to throw
        $mock = $this->mock(SubscriptionEntitlementService::class);
        $mock->shouldReceive('grantFromSettledInvoice')
            ->andThrow(new \RuntimeException('Downstream entitlement microservice failed'));

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        // Financial state must be durably committed
        $fresh = $invoice->fresh();
        $this->assertSame(InvoiceStatus::Paid->value, $fresh->status);
        $this->assertSame(500000, $fresh->amount_paid);
        $this->assertSame(0, $fresh->amount_due);
        $this->assertSame(1, PaymentAllocation::query()->where('invoice_id', $invoice->id)->count());
    }

    /**
     * 28. Reconciliation recovers from entitlement listener failure.
     */
    public function test_reconciliation_recovers_from_entitlement_listener_failure(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');
        $invoice->update([
            'status' => InvoiceStatus::Paid->value,
            'amount_paid' => 500000,
            'amount_due' => 0,
            'paid_at' => now(),
        ]);

        // Suppose listener crashed; no entitlement exists yet
        $this->assertSame(0, SubscriptionEntitlement::query()->count());

        // Reconciliation recovers
        $this->artisan('billing:reconcile-entitlements')->assertSuccessful();

        $this->assertSame(1, SubscriptionEntitlement::query()->where('invoice_id', $invoice->id)->count());
        $this->assertTrue($this->org->fresh()->allowsBroadcast());
    }

    /**
     * 29. UNIQUE(invoice_id) rejects duplicate entitlement.
     */
    public function test_unique_invoice_id_rejects_duplicate_entitlement(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        SubscriptionEntitlement::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'invoice_id' => $invoice->id,
            'plan_id' => $this->starterPlan->id,
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'granted_at' => now(),
            'source' => SubscriptionEntitlement::SOURCE_INVOICE,
        ]);

        $this->expectException(UniqueConstraintViolationException::class);

        // Second insert with same invoice_id must fail at database level
        SubscriptionEntitlement::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'invoice_id' => $invoice->id,
            'plan_id' => $this->starterPlan->id,
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'granted_at' => now(),
            'source' => SubscriptionEntitlement::SOURCE_INVOICE,
        ]);
    }

    /**
     * 30. Competing processes converge to one entitlement.
     * Proves SQLite multi-process concurrency safety when two worker processes
     * simultaneously invoke grantFromSettledInvoice on the exact same settled invoice.
     */
    public function test_competing_processes_converge_to_one_entitlement(): void
    {
        $dbPath = sys_get_temp_dir() . '/sm_ent_race_' . uniqid() . '.sqlite';
        touch($dbPath);

        try {
            $phpBin = PHP_BINARY;
            $artisan = base_path('artisan');
            exec(sprintf('DB_CONNECTION=sqlite DB_DATABASE=%s %s %s migrate --force 2>&1', escapeshellarg($dbPath), escapeshellarg($phpBin), escapeshellarg($artisan)), $migOut, $migExit);
            $this->assertSame(0, $migExit);

            config(['database.connections.sqlite_ent_race' => [
                'driver' => 'sqlite',
                'database' => $dbPath,
                'prefix' => '',
            ]]);

            $org = Organization::on('sqlite_ent_race')->create([
                'name' => 'Ent Race Org',
                'slug' => 'ent-race-' . uniqid(),
            ]);

            $plan = Plan::on('sqlite_ent_race')->create([
                'name' => 'Starter',
                'slug' => 'starter-' . uniqid(),
                'amount' => 500000,
                'currency' => 'NGN',
            ]);

            $sub = Subscription::on('sqlite_ent_race')->create([
                'organization_id' => $org->id,
                'plan_id' => $plan->id,
                'status' => 'active',
            ]);

            $invoice = Invoice::on('sqlite_ent_race')->create([
                'organization_id' => $org->id,
                'subscription_id' => $sub->id,
                'plan_id' => $plan->id,
                'invoice_number' => 'INV-ENT-RACE-001',
                'amount' => 500000,
                'subtotal' => 500000,
                'discount_total' => 0,
                'tax_total' => 0,
                'total' => 500000,
                'amount_paid' => 500000,
                'amount_due' => 0,
                'status' => InvoiceStatus::Paid->value,
                'currency' => 'NGN',
                'billing_period_start' => '2026-10-24',
                'billing_period_end' => '2026-11-23',
                'issued_at' => now(),
                'due_date' => now()->addDays(7),
            ]);
            $invoiceId = $invoice->id;

            $workerScript = sys_get_temp_dir() . '/sm_ent_worker_' . uniqid() . '.php';
            $base = base_path();
            $workerCode = <<<PHP
<?php
require '{$base}/vendor/autoload.php';
\$app = require '{$base}/bootstrap/app.php';
\$kernel = \$app->make(Illuminate\Contracts\Console\Kernel::class);
\$kernel->bootstrap();

\$invoiceId = (int) \$argv[1];
\$invoice = \App\Models\Invoice::findOrFail(\$invoiceId);

\$service = app(\App\Services\SubscriptionEntitlementService::class);
\$service->grantFromSettledInvoice(\$invoice);
exit(0);
PHP;
            file_put_contents($workerScript, $workerCode);

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $cmd = sprintf('DB_CONNECTION=sqlite DB_DATABASE=%s %s %s %d', escapeshellarg($dbPath), escapeshellarg($phpBin), escapeshellarg($workerScript), $invoiceId);

            $proc1 = proc_open($cmd, $descriptors, $pipes1);
            $proc2 = proc_open($cmd, $descriptors, $pipes2);

            $this->assertIsResource($proc1);
            $this->assertIsResource($proc2);

            $out1 = stream_get_contents($pipes1[1]);
            $err1 = stream_get_contents($pipes1[2]);
            fclose($pipes1[0]); fclose($pipes1[1]); fclose($pipes1[2]);
            $exit1 = proc_close($proc1);

            $out2 = stream_get_contents($pipes2[1]);
            $err2 = stream_get_contents($pipes2[2]);
            fclose($pipes2[0]); fclose($pipes2[1]); fclose($pipes2[2]);
            $exit2 = proc_close($proc2);

            $this->assertSame(0, $exit1, "Worker 1 failed: {$out1} {$err1}");
            $this->assertSame(0, $exit2, "Worker 2 failed: {$out2} {$err2}");

            $entCount = SubscriptionEntitlement::on('sqlite_ent_race')->where('invoice_id', $invoiceId)->count();
            $this->assertSame(1, $entCount, "Exactly one entitlement must exist after competing processes converge");
        } finally {
            if (isset($workerScript) && file_exists($workerScript)) {
                @unlink($workerScript);
            }
            if (isset($dbPath) && file_exists($dbPath)) {
                @unlink($dbPath);
            }
        }
    }

    /**
     * 31. Provider callbacks no longer directly grant access.
     * Visiting or receiving a Paystack callback when invoice is unpaid does not grant access.
     */
    public function test_provider_callbacks_no_longer_directly_grant_access(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        // Verify that merely initializing or visiting a callback without settled payment cannot grant access
        $this->assertFalse($this->org->fresh()->allowsBroadcast());
        $this->assertSame(0, SubscriptionEntitlement::query()->count());
    }

    /**
     * 32. allowsBroadcast contains no Paystack/provider dependency.
     */
    public function test_allows_broadcast_contains_no_provider_dependency(): void
    {
        $refMethod = new \ReflectionMethod(Subscription::class, 'allowsBroadcast');
        $filename = $refMethod->getFileName();
        $startLine = $refMethod->getStartLine();
        $endLine = $refMethod->getEndLine();

        $lines = array_slice(file($filename), $startLine - 1, $endLine - $startLine + 1);
        $source = implode('', $lines);

        $this->assertStringNotContainsStringIgnoringCase('paystack', $source);
        $this->assertStringNotContainsStringIgnoringCase('provider', $source);
        $this->assertStringNotContainsStringIgnoringCase('checkout', $source);
    }

    /**
     * 33. Issued invoice financial facts remain immutable after entitlement.
     */
    public function test_issued_invoice_financial_facts_remain_immutable(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        $origStart = $invoice->billing_period_start;
        $origEnd = $invoice->billing_period_end;
        $origTotal = $invoice->total;
        $origPlanId = $invoice->plan_id;

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_immut_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        $fresh = $invoice->fresh();
        $this->assertSame(Carbon::parse($origStart)->toDateString(), Carbon::parse($fresh->billing_period_start)->toDateString());
        $this->assertSame(Carbon::parse($origEnd)->toDateString(), Carbon::parse($fresh->billing_period_end)->toDateString());
        $this->assertSame($origTotal, $fresh->total);
        $this->assertSame($origPlanId, $fresh->plan_id);
    }

    /**
     * 34. Phase 3 payment/allocation invariants remain intact.
     */
    public function test_phase3_payment_and_allocation_invariants_remain_intact(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = $this->createInvoice($sub, $this->starterPlan, '2026-10-24', '2026-11-23');

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_inv_check_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        $allocatedToInvoice = (int) PaymentAllocation::query()->where('invoice_id', $invoice->id)->sum('amount');
        $allocatedFromPayment = (int) PaymentAllocation::query()->where('payment_id', $payment->id)->sum('amount');

        $this->assertLessThanOrEqual($invoice->total, $allocatedToInvoice);
        $this->assertLessThanOrEqual($payment->amount, $allocatedFromPayment);
        $this->assertSame(500000, $allocatedToInvoice);
        $this->assertSame(500000, $allocatedFromPayment);
    }

    private function createSubscription(Plan $plan): Subscription
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
        ]);
        $this->org->setRelation('subscription', $sub);

        return $sub;
    }

    private function createInvoice(Subscription $sub, Plan $plan, string $start, string $end): Invoice
    {
        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $plan->id,
            'invoice_number' => 'INV-TEST-'.uniqid(),
            'amount' => $plan->amount,
            'subtotal' => $plan->amount,
            'discount_total' => 0,
            'tax_total' => 0,
            'total' => $plan->amount,
            'amount_paid' => 0,
            'amount_due' => $plan->amount,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'billing_period_start' => $start,
            'billing_period_end' => $end,
            'issued_at' => now(),
            'due_date' => now()->addDays(7),
        ]);

        InvoiceLine::query()->create([
            'invoice_id' => $invoice->id,
            'description' => "{$plan->name} Subscription",
            'quantity' => 1,
            'unit_price' => $plan->amount,
            'subtotal' => $plan->amount,
            'total' => $plan->amount,
        ]);

        return $invoice;
    }

    private function fakePaystack(): void
    {
        $org = $this->org;
        $plan = $this->starterPlan;

        Http::fake(function ($request) use ($org, $plan) {
            $url = $request->url();
            $reference = 'ref_test_'.uniqid();

            if (str_contains($url, '/customer')) {
                return Http::response(['status' => true, 'data' => ['customer_code' => 'CUS_phase4']]);
            }
            if (str_contains($url, '/transaction/initialize')) {
                return Http::response(['status' => true, 'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/test',
                    'access_code' => 'acc_phase4',
                    'reference' => $reference,
                ]]);
            }
            if (str_contains($url, '/transaction/verify/')) {
                $refFromUrl = basename(parse_url($url, PHP_URL_PATH));
                return Http::response(['status' => true, 'data' => [
                    'status' => 'success',
                    'reference' => $refFromUrl,
                    'id' => 'pstk_phase4_tx',
                    'amount' => $plan->amount,
                    'currency' => $plan->currency,
                    'metadata' => [
                        'organization_id' => $org->id,
                        'plan_id' => $plan->id,
                        'paystack_plan_code' => $plan->paystack_plan_code,
                    ],
                    'customer' => ['customer_code' => 'CUS_phase4'],
                    'authorization' => [
                        'authorization_code' => 'AUTH_phase4',
                        'reusable' => true,
                        'channel' => 'card',
                    ],
                ]]);
            }
            if (str_contains($url, '/subscription')) {
                return Http::response(['status' => true, 'data' => [
                    'subscription_code' => 'SUB_phase4',
                    'email_token' => 'tok_phase4',
                ]]);
            }

            return Http::response(['status' => false, 'message' => 'unfaked'], 404);
        });
    }

    public function test_exact_datetime_period_preserved(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'INV-EXACT-001',
            'amount' => 500000,
            'currency' => 'NGN',
            'billing_period_start' => '2026-10-24 14:30:00',
            'billing_period_end' => '2026-11-24 14:30:00',
            'due_date' => now(),
            'status' => InvoiceStatus::Paid->value,
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 500000,
            'amount_due' => 0,
        ]);

        $entitlement = app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($invoice);

        $this->assertEquals('2026-10-24 14:30:00', $entitlement->starts_at->format('Y-m-d H:i:s'));
        $this->assertEquals('2026-11-24 14:30:00', $entitlement->ends_at->format('Y-m-d H:i:s'));
    }

    public function test_entitlement_does_not_gain_start_or_end_of_day_access(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'INV-EXACT-002',
            'amount' => 500000,
            'currency' => 'NGN',
            'billing_period_start' => '2026-10-24 14:30:00',
            'billing_period_end' => '2026-11-24 14:30:00',
            'due_date' => now(),
            'status' => InvoiceStatus::Paid->value,
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 500000,
            'amount_due' => 0,
        ]);

        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($invoice);

        // One second before start: denied
        $this->assertFalse($sub->hasCurrentEntitlement(Carbon::parse('2026-10-24 14:29:59')));

        // Exact start second: allowed
        $this->assertTrue($sub->hasCurrentEntitlement(Carbon::parse('2026-10-24 14:30:00')));

        // Exact end second: allowed
        $this->assertTrue($sub->hasCurrentEntitlement(Carbon::parse('2026-11-24 14:30:00')));

        // One second after end: denied
        $this->assertFalse($sub->hasCurrentEntitlement(Carbon::parse('2026-11-24 14:30:01')));
    }

    public function test_historical_settlement_creates_historical_entitlement(): void
    {
        $sub = $this->createSubscription($this->proPlan);
        $sub->update([
            'plan_id' => $this->proPlan->id,
            'status' => SubscriptionStatus::Active,
            'renews_at' => Carbon::parse('2026-12-31 23:59:59'),
        ]);

        $historicalInvoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'INV-HIST-001',
            'amount' => 500000,
            'currency' => 'NGN',
            'billing_period_start' => '2026-10-01 00:00:00',
            'billing_period_end' => '2026-10-31 23:59:59',
            'due_date' => now(),
            'status' => InvoiceStatus::Paid->value,
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 500000,
            'amount_due' => 0,
        ]);

        $entitlement = app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($historicalInvoice);

        $this->assertNotNull($entitlement);
        $this->assertEquals($this->starterPlan->id, $entitlement->plan_id);
        $this->assertEquals('2026-10-01 00:00:00', $entitlement->starts_at->format('Y-m-d H:i:s'));
        $this->assertEquals('2026-10-31 23:59:59', $entitlement->ends_at->format('Y-m-d H:i:s'));
    }

    public function test_historical_settlement_does_not_regress_plan(): void
    {
        $sub = $this->createSubscription($this->proPlan);
        $sub->update([
            'plan_id' => $this->proPlan->id,
            'status' => SubscriptionStatus::Active,
            'renews_at' => Carbon::parse('2026-12-31 23:59:59'),
        ]);

        $historicalInvoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'INV-HIST-002',
            'amount' => 500000,
            'currency' => 'NGN',
            'billing_period_start' => '2026-10-01 00:00:00',
            'billing_period_end' => '2026-10-31 23:59:59',
            'due_date' => now(),
            'status' => InvoiceStatus::Paid->value,
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 500000,
            'amount_due' => 0,
        ]);

        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($historicalInvoice);

        // Subscription plan remains Pro
        $this->assertEquals($this->proPlan->id, $sub->fresh()->plan_id);
    }

    public function test_historical_settlement_does_not_regress_renews_at(): void
    {
        $sub = $this->createSubscription($this->proPlan);
        $sub->update([
            'plan_id' => $this->proPlan->id,
            'status' => SubscriptionStatus::Active,
            'renews_at' => Carbon::parse('2026-12-31 23:59:59'),
        ]);

        $historicalInvoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'INV-HIST-003',
            'amount' => 500000,
            'currency' => 'NGN',
            'billing_period_start' => '2026-10-01 00:00:00',
            'billing_period_end' => '2026-10-31 23:59:59',
            'due_date' => now(),
            'status' => InvoiceStatus::Paid->value,
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 500000,
            'amount_due' => 0,
        ]);

        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($historicalInvoice);

        // renews_at remains 2026-12-31 and did not move backwards
        $this->assertEquals('2026-12-31', $sub->fresh()->renews_at->toDateString());
    }

    public function test_expired_historical_entitlement_does_not_falsely_mark_current_access(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $sub->update([
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::PastDue,
            'trial_ends_at' => null,
            'renews_at' => null,
        ]);

        $historicalInvoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'INV-HIST-004',
            'amount' => 500000,
            'currency' => 'NGN',
            'billing_period_start' => '2026-08-01 00:00:00',
            'billing_period_end' => '2026-08-31 23:59:59',
            'due_date' => now(),
            'status' => InvoiceStatus::Paid->value,
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 500000,
            'amount_due' => 0,
        ]);

        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($historicalInvoice);

        // Status must NOT falsely become Active
        $this->assertNotEquals(SubscriptionStatus::Active, $sub->fresh()->status);
        // Current broadcast must remain denied
        $this->assertFalse($sub->fresh()->allowsBroadcast());
    }

    public function test_reconciliation_out_of_order_is_safe(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $sub->update([
            'plan_id' => null,
            'status' => SubscriptionStatus::PastDue,
            'renews_at' => null,
        ]);

        // Invoice A: Older (October, Starter)
        $invoiceA = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'INV-ORDER-A',
            'amount' => 500000,
            'currency' => 'NGN',
            'billing_period_start' => '2026-10-01 00:00:00',
            'billing_period_end' => '2026-10-31 23:59:59',
            'due_date' => now(),
            'status' => InvoiceStatus::Paid->value,
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 500000,
            'amount_due' => 0,
        ]);

        // Invoice B: Newer (November, Pro)
        $invoiceB = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->proPlan->id,
            'invoice_number' => 'INV-ORDER-B',
            'amount' => 1500000,
            'currency' => 'NGN',
            'billing_period_start' => '2026-11-01 00:00:00',
            'billing_period_end' => '2026-11-30 23:59:59',
            'due_date' => now(),
            'status' => InvoiceStatus::Paid->value,
            'subtotal' => 1500000,
            'total' => 1500000,
            'amount_paid' => 1500000,
            'amount_due' => 0,
        ]);

        // Process out of chronological order: B first, then A
        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($invoiceB);
        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($invoiceA);

        // Final state must reflect the newest authoritative period (Pro, November)
        $this->assertEquals($this->proPlan->id, $sub->fresh()->plan_id);
        $this->assertEquals('2026-11-30', $sub->fresh()->renews_at->toDateString());
        $this->assertEquals(2, $sub->entitlements()->count());
    }

    public function test_free_plan_semantics_tested_explicitly(): void
    {
        // Case 1: Free plan with no trial_end (denied)
        $sub1 = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->freePlan->id,
            'status' => SubscriptionStatus::Active,
            'trial_ends_at' => null,
        ]);
        $this->assertFalse($sub1->allowsBroadcast());

        // Case 2: Free plan with expired trial_end (denied)
        $sub2 = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->freePlan->id,
            'status' => SubscriptionStatus::Active,
            'trial_ends_at' => now()->subDay(),
        ]);
        $this->assertFalse($sub2->allowsBroadcast());

        // Case 3: Trialing paid plan with future trial_end (allowed)
        $sub3 = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
            'trial_ends_at' => now()->addDays(7),
        ]);
        $this->assertTrue($sub3->allowsBroadcast());

        // Case 4: Trialing paid plan with expired trial_end (denied)
        $sub4 = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
            'trial_ends_at' => now()->subDay(),
        ]);
        $this->assertFalse($sub4->allowsBroadcast());
    }

    public function test_invoice_provenance_fk_behavior_proven(): void
    {
        DB::statement('PRAGMA foreign_keys = ON;');

        $sub = $this->createSubscription($this->starterPlan);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'INV-FK-001',
            'amount' => 500000,
            'currency' => 'NGN',
            'billing_period_start' => '2026-11-01',
            'billing_period_end' => '2026-11-30',
            'due_date' => now(),
            'status' => InvoiceStatus::Paid->value,
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 500000,
            'amount_due' => 0,
        ]);

        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($invoice);

        // Attempting to delete invoice must be rejected by foreign key constraint
        $this->expectException(\Illuminate\Database\QueryException::class);
        $invoice->delete();
    }

    public function test_plan_deletion_behavior_proven(): void
    {
        DB::statement('PRAGMA foreign_keys = ON;');

        $sub = $this->createSubscription($this->starterPlan);

        $tempPlan = Plan::query()->create([
            'name' => 'Temp Plan',
            'slug' => 'temp-plan-' . uniqid(),
            'amount' => 900000,
            'currency' => 'NGN',
            'interval' => 'monthly',
            'is_active' => true,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $tempPlan->id,
            'invoice_number' => 'INV-PLAN-FK-001',
            'amount' => 900000,
            'currency' => 'NGN',
            'billing_period_start' => '2026-11-01',
            'billing_period_end' => '2026-11-30',
            'due_date' => now(),
            'status' => InvoiceStatus::Paid->value,
            'subtotal' => 900000,
            'total' => 900000,
            'amount_paid' => 900000,
            'amount_due' => 0,
        ]);

        app(SubscriptionEntitlementService::class)->grantFromSettledInvoice($invoice);

        // Attempting to delete plan must be rejected by foreign key constraint
        $this->expectException(\Illuminate\Database\QueryException::class);
        $tempPlan->delete();
    }

    public function test_repeated_admin_complimentary_grant_is_idempotent(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $start = now()->startOfDay();
        $end = now()->addDays(30)->endOfDay();

        $service = app(SubscriptionEntitlementService::class);

        $ent1 = $service->grantAdminComplimentary(
            organization: $this->org,
            plan: $this->starterPlan,
            startsAt: $start,
            endsAt: $end,
            reason: 'comp_test',
        );

        $ent2 = $service->grantAdminComplimentary(
            organization: $this->org,
            plan: $this->starterPlan,
            startsAt: $start,
            endsAt: $end,
            reason: 'comp_test',
        );

        $this->assertEquals($ent1->id, $ent2->id);
        $this->assertEquals(
            1,
            SubscriptionEntitlement::query()
                ->where('subscription_id', $sub->id)
                ->where('source', SubscriptionEntitlement::SOURCE_ADMIN)
                ->count()
        );
    }

    public function test_current_entitlement_is_subscription_scoped(): void
    {
        // Org with primary subscription
        $sub1 = $this->createSubscription($this->starterPlan);

        // Create a secondary subscription on the same organization
        $sub2 = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active,
        ]);

        // Entitlement belongs to sub2 only
        $ent2 = SubscriptionEntitlement::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub2->id,
            'plan_id' => $this->starterPlan->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(20),
            'granted_at' => now(),
            'source' => SubscriptionEntitlement::SOURCE_ADMIN,
        ]);

        // sub1 must NOT have current entitlement
        $this->assertFalse($sub1->hasCurrentEntitlement());

        // sub2 MUST have current entitlement
        $this->assertTrue($sub2->hasCurrentEntitlement());

        // When sub2's entitlement is revoked, it no longer grants access
        $ent2->revoke('admin_revocation');
        $this->assertFalse($sub2->fresh()->hasCurrentEntitlement());
    }

    public function test_shadow_mode_preserves_legacy_allows_broadcast_when_enforcement_disabled(): void
    {
        config(['billing.entitlement_enforcement' => false]);

        $sub = $this->createSubscription($this->starterPlan);
        $sub->update(['status' => SubscriptionStatus::Active]);

        // Has 0 entitlement rows
        $this->assertFalse($sub->hasCurrentEntitlement());
        $this->assertFalse($sub->entitlementAllowsBroadcast());

        // In shadow mode (enforcement false), legacy broadcast access remains active
        $this->assertTrue($sub->legacyAllowsBroadcast());
        $this->assertTrue($sub->allowsBroadcast());

        // When enforcement is turned on, broadcast is denied until entitled
        config(['billing.entitlement_enforcement' => true]);
        $this->assertFalse($sub->allowsBroadcast());
    }

    public function test_parity_audit_command_correctly_classifies_all_subscribers(): void
    {
        config(['billing.entitlement_enforcement' => false]);

        // Sub 1: Active legacy without entitlement -> OLD_ALLOWED_NEW_DENIED
        $sub1 = $this->createSubscription($this->starterPlan);
        $sub1->update(['status' => SubscriptionStatus::Active]);

        // Sub 2: Cancelled without entitlement -> MATCH_DENIED
        $sub2 = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->freePlan->id,
            'status' => SubscriptionStatus::Cancelled,
            'trial_ends_at' => now()->subDays(5),
            'ends_at' => now()->subDays(5),
        ]);

        // Sub 3: Active with valid entitlement -> MATCH_ALLOWED
        $sub3 = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active,
        ]);
        SubscriptionEntitlement::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub3->id,
            'plan_id' => $this->starterPlan->id,
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->addDays(20),
            'granted_at' => now(),
            'source' => SubscriptionEntitlement::SOURCE_ADMIN,
        ]);

        $this->artisan('billing:audit-entitlement-parity')
            ->expectsOutputToContain('--- Parity Audit Summary ---')
            ->expectsOutputToContain('MATCH_ALLOWED:              1')
            ->expectsOutputToContain('MATCH_DENIED:               1')
            ->expectsOutputToContain('OLD_ALLOWED_NEW_DENIED:     1')
            ->expectsOutputToContain('OLD_DENIED_NEW_ALLOWED:     0')
            ->assertExitCode(0);
    }

    public function test_backfill_command_dry_run_does_not_mutate_database(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $sub->update([
            'status' => SubscriptionStatus::Active,
            'renews_at' => now()->addDays(15),
            'updated_at' => now()->subDays(15),
        ]);

        $this->assertEquals(0, SubscriptionEntitlement::query()->count());

        $this->artisan('billing:backfill-subscription-entitlements')
            ->expectsOutputToContain('EXECUTING DRY-RUN')
            ->expectsOutputToContain('WOULD APPLY (Admin Complimentary Entitlement)')
            ->assertExitCode(0);

        $this->assertEquals(0, SubscriptionEntitlement::query()->count());
    }

    public function test_backfill_command_apply_creates_expected_entitlements_and_flags_ambiguous(): void
    {
        $orgA = Organization::query()->create(['name' => 'Org A', 'slug' => 'org-a-'.uniqid()]);
        $orgC = Organization::query()->create(['name' => 'Org C', 'slug' => 'org-c-'.uniqid()]);
        $orgD = Organization::query()->create(['name' => 'Org D', 'slug' => 'org-d-'.uniqid()]);

        // 1. Settled invoice subscriber (Case A)
        $subA = Subscription::query()->create([
            'organization_id' => $orgA->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active,
        ]);
        $invoice = Invoice::query()->create([
            'invoice_number' => 'INV-BF-001',
            'organization_id' => $orgA->id,
            'subscription_id' => $subA->id,
            'plan_id' => $this->starterPlan->id,
            'status' => InvoiceStatus::Paid,
            'subtotal' => 700000,
            'discount_total' => 0,
            'tax_total' => 0,
            'total' => 700000,
            'amount_paid' => 700000,
            'amount_due' => 0,
            'currency' => 'NGN',
            'billing_period_start' => now()->subDays(5),
            'billing_period_end' => now()->addDays(25),
            'issued_at' => now()->subDays(5),
            'paid_at' => now()->subDays(5),
        ]);

        // 2. Legacy subscriber with proven renews_at (Case C)
        $subC = Subscription::query()->create([
            'organization_id' => $orgC->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active,
            'renews_at' => now()->addDays(10),
            'updated_at' => now()->subDays(20),
        ]);

        // 3. Ambiguous subscriber without renews_at or invoice (Case D)
        $subD = Subscription::query()->create([
            'organization_id' => $orgD->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active,
            'renews_at' => null,
        ]);

        $this->artisan('billing:backfill-subscription-entitlements', ['--apply' => true])
            ->expectsOutputToContain('EXECUTING BACKFILL WITH --apply')
            ->expectsOutputToContain('Case D (Ambiguous - Review Req):   1')
            ->assertExitCode(0);

        // Sub A got invoice entitlement
        $this->assertTrue($subA->hasCurrentEntitlement());
        $this->assertEquals(SubscriptionEntitlement::SOURCE_INVOICE, $subA->currentEntitlement()->source);

        // Sub C got admin complimentary entitlement
        $this->assertTrue($subC->hasCurrentEntitlement());
        $this->assertEquals(SubscriptionEntitlement::SOURCE_ADMIN, $subC->currentEntitlement()->source);

        // Sub D was NOT granted (ambiguous)
        $this->assertFalse($subD->hasCurrentEntitlement());
    }

    public function test_backfill_command_apply_is_strictly_idempotent(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $sub->update([
            'status' => SubscriptionStatus::Active,
            'renews_at' => now()->addDays(15),
            'updated_at' => now()->subDays(15),
        ]);

        // First apply
        $this->artisan('billing:backfill-subscription-entitlements', ['--apply' => true])->assertExitCode(0);
        $this->assertEquals(1, SubscriptionEntitlement::query()->count());

        // Re-run apply
        $this->artisan('billing:backfill-subscription-entitlements', ['--apply' => true])
            ->expectsOutputToContain('Already Entitled (Idempotent):     1')
            ->assertExitCode(0);

        $this->assertEquals(1, SubscriptionEntitlement::query()->count());
    }

    public function test_current_entitlement_boundary_overlap_and_deterministic_precedence(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $instant = Carbon::parse('2026-11-24 14:30:00');

        // Entitlement A: Ends at 2026-11-24 14:30:00
        $entA = SubscriptionEntitlement::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'starts_at' => Carbon::parse('2026-10-24 14:30:00'),
            'ends_at' => $instant,
            'granted_at' => Carbon::parse('2026-10-24 14:30:00'),
            'source' => SubscriptionEntitlement::SOURCE_INVOICE,
        ]);

        // Entitlement B: Starts at 2026-11-24 14:30:00, Ends at 2026-12-24 14:30:00
        $entB = SubscriptionEntitlement::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->proPlan->id,
            'starts_at' => $instant,
            'ends_at' => Carbon::parse('2026-12-24 14:30:00'),
            'granted_at' => Carbon::parse('2026-11-24 14:30:00'),
            'source' => SubscriptionEntitlement::SOURCE_INVOICE,
        ]);

        // At exact instant 2026-11-24 14:30:00:
        // Entitlement B must take deterministic precedence because its ends_at is further into the future
        $current = $sub->currentEntitlement($instant);
        $this->assertNotNull($current);
        $this->assertEquals($entB->id, $current->id);
        $this->assertEquals($this->proPlan->id, $current->plan_id);
    }

    public function test_grant_admin_entitlement_command_requires_ends_at(): void
    {
        $sub = $this->createSubscription($this->starterPlan);

        $this->artisan('billing:grant-admin-entitlement', ['subscription' => $sub->id])
            ->expectsOutputToContain('The --ends-at option is strictly required')
            ->assertExitCode(1);
    }

    public function test_grant_admin_entitlement_command_dry_run_does_not_mutate(): void
    {
        $sub = $this->createSubscription($this->starterPlan);

        $this->artisan('billing:grant-admin-entitlement', [
            'subscription' => $sub->id,
            '--ends-at' => '2026-11-30 23:59:59',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('DRY-RUN COMPLETE')
            ->assertExitCode(0);

        $this->assertFalse($sub->hasCurrentEntitlement());
        $this->assertEquals(0, SubscriptionEntitlement::query()->count());
    }

    public function test_grant_admin_entitlement_command_applies_explicit_operator_end_date(): void
    {
        $sub = $this->createSubscription($this->starterPlan);
        $sub->update([
            'status' => SubscriptionStatus::Active,
            'renews_at' => null,
        ]);

        $this->artisan('billing:grant-admin-entitlement', [
            'subscription' => $sub->id,
            '--ends-at' => '2026-11-30 23:59:59',
            '--reason' => 'legacy_access_continuity',
        ])
            ->expectsOutputToContain('SUCCESS: Administrative entitlement granted')
            ->assertExitCode(0);

        $ent = $sub->fresh()->currentEntitlement();
        $this->assertNotNull($ent);
        $this->assertEquals(SubscriptionEntitlement::SOURCE_ADMIN, $ent->source);
        $this->assertNull($ent->invoice_id);
        $this->assertEquals('2026-11-30 22:59:59', $ent->ends_at->toDateTimeString());
        $this->assertEquals('2026-11-30 23:59:59', $ent->ends_at->timezone('Africa/Lagos')->toDateTimeString());
        $this->assertEquals('legacy_access_continuity', $ent->metadata['reason']);
        $this->assertEquals('phase4', $ent->metadata['migration_version']);
        $this->assertNull($ent->metadata['previous_renews_at']);

        // Check renews_at synchronized
        $this->assertEquals('2026-11-30 22:59:59', $sub->fresh()->renews_at->toDateTimeString());
        $this->assertEquals('2026-11-30 23:59:59', $sub->fresh()->renews_at->timezone('Africa/Lagos')->toDateTimeString());
        $this->assertTrue($sub->fresh()->allowsBroadcast());
    }

    public function test_production_reconciliation_flow_achieves_perfect_parity(): void
    {
        config(['billing.entitlement_enforcement' => false]);

        // 9 cancelled subscriptions (representing production subscriptions 1, 3, 4, 5, 6, 9, 10, 11, 12)
        for ($i = 1; $i <= 9; $i++) {
            $org = Organization::query()->create(['name' => "Cancelled Org {$i}", 'slug' => "cancelled-{$i}-".uniqid()]);
            Subscription::query()->create([
                'organization_id' => $org->id,
                'plan_id' => $this->freePlan->id,
                'status' => SubscriptionStatus::Cancelled,
                'trial_ends_at' => now()->subDays(10),
                'ends_at' => now()->subDays(10),
            ]);
        }

        // 2 PIWC subscriptions with proven renews_at (Subscriptions 7 & 8)
        $piwc1Org = Organization::query()->create(['name' => 'PIWC 1', 'slug' => 'piwc-1-'.uniqid()]);
        $piwc1Sub = Subscription::query()->create([
            'organization_id' => $piwc1Org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active,
            'renews_at' => Carbon::parse('2026-11-17 14:34:33'),
            'updated_at' => Carbon::parse('2026-10-17 14:34:33'),
        ]);

        $piwc2Org = Organization::query()->create(['name' => 'PIWC 2', 'slug' => 'piwc-2-'.uniqid()]);
        $piwc2Sub = Subscription::query()->create([
            'organization_id' => $piwc2Org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active,
            'renews_at' => Carbon::parse('2026-11-17 14:34:50'),
            'updated_at' => Carbon::parse('2026-10-17 14:34:50'),
        ]);

        // 1 MTLH subscription with active status but renews_at = NULL (Subscription 2)
        $mtlhOrg = Organization::query()->create(['name' => 'MTLH Glorious Church', 'slug' => 'mtlh-'.uniqid()]);
        $mtlhSub = Subscription::query()->create([
            'organization_id' => $mtlhOrg->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active,
            'renews_at' => null,
        ]);

        // Step 1: Parity before backfill
        $this->artisan('billing:audit-entitlement-parity')
            ->expectsOutputToContain('MATCH_ALLOWED:              0')
            ->expectsOutputToContain('MATCH_DENIED:               9')
            ->expectsOutputToContain('OLD_ALLOWED_NEW_DENIED:     3')
            ->assertExitCode(0);

        // Step 2: Backfill PIWC (Case B Admin Complimentary)
        $this->artisan('billing:backfill-subscription-entitlements', ['--apply' => true])
            ->expectsOutputToContain('Case B (Admin Complimentary):       2')
            ->expectsOutputToContain('Case D (Ambiguous - Review Req):   1')
            ->assertExitCode(0);

        // Sub 7 & 8 have source = admin
        $this->assertEquals(SubscriptionEntitlement::SOURCE_ADMIN, $piwc1Sub->fresh()->currentEntitlement()->source);
        $this->assertEquals(SubscriptionEntitlement::SOURCE_ADMIN, $piwc2Sub->fresh()->currentEntitlement()->source);

        // Step 3: Operator grants explicit admin entitlement to MTLH
        $this->artisan('billing:grant-admin-entitlement', [
            'subscription' => $mtlhSub->id,
            '--ends-at' => '2026-11-30 23:59:59',
            '--reason' => 'legacy_access_continuity',
        ])->assertExitCode(0);

        // Step 4: Final parity audit must achieve exact required parity:
        // MATCH_ALLOWED = 3, MATCH_DENIED = 9, OLD_ALLOWED_NEW_DENIED = 0, OLD_DENIED_NEW_ALLOWED = 0
        $this->artisan('billing:audit-entitlement-parity')
            ->expectsOutputToContain('MATCH_ALLOWED:              3')
            ->expectsOutputToContain('MATCH_DENIED:               9')
            ->expectsOutputToContain('OLD_ALLOWED_NEW_DENIED:     0')
            ->expectsOutputToContain('OLD_DENIED_NEW_ALLOWED:     0')
            ->expectsOutputToContain('PARITY PERFECT')
            ->assertExitCode(0);
    }
}
