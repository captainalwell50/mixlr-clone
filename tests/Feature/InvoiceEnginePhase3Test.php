<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\OrgRole;
use App\Enums\SubscriptionStatus;
use App\Events\InvoicePaid;
use App\Events\InvoicePartiallyPaid;
use App\Events\PaymentAttemptSucceeded;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentAttempt;
use App\Models\PaymentCheckout;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\InvoiceSettlementService;
use App\Services\PaystackPaymentConfirmationService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InvoiceEnginePhase3Test extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Organization $org;
    private Plan $starterPlan;
    private Plan $proPlan;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.paystack.secret_key' => 'sk_test_secret']);

        $this->user = User::factory()->create(['is_admin' => false]);
        $this->org = Organization::query()->create([
            'name' => 'Living Waters Media',
            'slug' => 'living-waters-'.uniqid(),
        ]);
        $this->org->users()->attach($this->user->id, ['role' => OrgRole::Owner->value]);

        $this->starterPlan = Plan::query()->create([
            'name' => 'Starter',
            'slug' => 'starter-'.uniqid(),
            'paystack_plan_code' => 'PLN_starter_phase3',
            'amount' => 500000,
            'currency' => 'NGN',
            'interval' => 'monthly',
            'limits' => ['live_streaming' => true],
            'is_active' => true,
            'is_custom' => false,
            'sort_order' => 1,
        ]);

        $this->proPlan = Plan::query()->create([
            'name' => 'Pro',
            'slug' => 'pro-'.uniqid(),
            'paystack_plan_code' => 'PLN_pro_phase3',
            'amount' => 1200000,
            'currency' => 'NGN',
            'interval' => 'monthly',
            'limits' => ['live_streaming' => true],
            'is_active' => true,
            'is_custom' => false,
            'sort_order' => 2,
        ]);
    }

    /** 1. Checkout creates PaymentAttempt for authoritative invoice */
    public function test_checkout_creates_payment_attempt_for_authoritative_invoice(): void
    {
        $this->fakePaystack();

        $response = $this->actingAs($this->user)
            ->post(route('billing.checkout', $this->starterPlan));

        $response->assertRedirect('https://checkout.paystack.com/test');

        $invoice = Invoice::query()->first();
        $this->assertNotNull($invoice);
        $this->assertSame('open', $invoice->status);
        $this->assertSame(500000, $invoice->total);

        $attempt = PaymentAttempt::query()->first();
        $this->assertNotNull($attempt);
        $this->assertSame($invoice->id, $attempt->invoice_id);
        $this->assertSame($this->org->id, $attempt->organization_id);
        $this->assertSame(500000, $attempt->amount);
        $this->assertSame('NGN', $attempt->currency);
        $this->assertSame('pending', $attempt->status);
        $this->assertNotNull($attempt->payment_checkout_id);

        $checkout = PaymentCheckout::query()->first();
        $this->assertNotNull($checkout);
        $this->assertSame($checkout->id, $attempt->payment_checkout_id);
        $this->assertSame($attempt->reference, $checkout->reference);
    }

    /** 2. Retry creates another attempt but reuses same invoice */
    public function test_retry_creates_another_attempt_but_reuses_same_invoice(): void
    {
        $this->fakePaystack();

        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));
        $this->assertSame(1, Invoice::query()->count());
        $this->assertSame(1, PaymentAttempt::query()->count());

        $firstInvoice = Invoice::query()->first();
        $firstAttempt = PaymentAttempt::query()->first();

        // Creator retries checkout for same plan
        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));

        // Invoice is reused, NOT duplicated
        $this->assertSame(1, Invoice::query()->count());
        $this->assertSame(2, PaymentAttempt::query()->count());

        $secondAttempt = PaymentAttempt::query()->latest('id')->first();
        $this->assertNotSame($firstAttempt->reference, $secondAttempt->reference);
        $this->assertSame($firstInvoice->id, $secondAttempt->invoice_id);
        $this->assertSame('pending', $secondAttempt->status);
    }

    /** 3. Failed attempt remains historical */
    public function test_failed_attempt_remains_historical(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'billing_period_start' => now()->startOfDay(),
            'billing_period_end' => now()->addMonth()->startOfDay(),
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $ref = 'lma_failed_'.uniqid();
        $attempt = PaymentAttempt::query()->create([
            'invoice_id' => $invoice->id,
            'organization_id' => $this->org->id,
            'reference' => $ref,
            'provider' => 'paystack',
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => PaymentAttempt::STATUS_PENDING,
            'initiated_at' => now(),
        ]);

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $result = $confirmation->confirmFromPaystackData([
            'status' => 'failed',
            'reference' => $ref,
            'gateway_response' => 'Insufficient funds',
        ]);

        $this->assertFalse($result);

        $attempt->refresh();
        $this->assertSame(PaymentAttempt::STATUS_FAILED, $attempt->status);
        $this->assertSame('failed', $attempt->failure_reason);
        $this->assertNotNull($attempt->failed_at);
        $this->assertNull($attempt->confirmed_at);
    }

    /** 4. Failed attempt creates no allocation */
    public function test_failed_attempt_creates_no_allocation(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'billing_period_start' => now()->startOfDay(),
            'billing_period_end' => now()->addMonth()->startOfDay(),
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $ref = 'lma_fail_no_alloc_'.uniqid();
        PaymentAttempt::query()->create([
            'invoice_id' => $invoice->id,
            'organization_id' => $this->org->id,
            'reference' => $ref,
            'provider' => 'paystack',
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => PaymentAttempt::STATUS_PENDING,
            'initiated_at' => now(),
        ]);

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $confirmation->confirmFromPaystackData([
            'status' => 'failed',
            'reference' => $ref,
        ]);

        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSame(0, Payment::query()->count());

        $invoice->refresh();
        $this->assertSame('open', $invoice->status);
        $this->assertSame(0, $invoice->amount_paid);
        $this->assertSame(500000, $invoice->amount_due);
    }

    /** 5. Successful provider confirmation creates/reuses confirmed Payment */
    public function test_successful_provider_confirmation_creates_or_reuses_confirmed_payment(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'billing_period_start' => now()->startOfDay(),
            'billing_period_end' => now()->addMonth()->startOfDay(),
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $ref = 'lma_succ_'.uniqid();
        $attempt = PaymentAttempt::query()->create([
            'invoice_id' => $invoice->id,
            'organization_id' => $this->org->id,
            'reference' => $ref,
            'provider' => 'paystack',
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => PaymentAttempt::STATUS_PENDING,
            'initiated_at' => now(),
        ]);

        $checkout = PaymentCheckout::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_id' => $invoice->id,
            'reference' => $ref,
            'status' => PaymentCheckout::STATUS_PENDING,
            'amount' => 500000,
            'currency' => 'NGN',
        ]);
        $attempt->update(['payment_checkout_id' => $checkout->id]);

        $payload = [
            'status' => 'success',
            'reference' => $ref,
            'id' => 'pstk_tx_12345',
            'amount' => 500000,
            'currency' => 'NGN',
            'channel' => 'card',
            'customer' => ['customer_code' => 'CUS_test'],
            'metadata' => [
                'organization_id' => $this->org->id,
                'plan_id' => $this->starterPlan->id,
                'invoice_id' => $invoice->id,
            ],
        ];

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $ok = $confirmation->confirmFromPaystackData($payload);

        $this->assertTrue($ok);
        $this->assertSame(1, Payment::query()->count());

        $payment = Payment::query()->first();
        $this->assertSame($ref, $payment->reference);
        $this->assertSame('pstk_tx_12345', $payment->provider_reference);
        $this->assertSame(500000, $payment->amount);
        $this->assertSame('NGN', $payment->currency);
        $this->assertSame(Payment::STATUS_SUCCEEDED, $payment->status);
        $this->assertNotNull($payment->confirmed_at);
        $this->assertSame($attempt->id, $payment->payment_attempt_id);

        // Re-confirming with same payload reuses the same payment
        $confirmation->confirmFromPaystackData($payload);
        $this->assertSame(1, Payment::query()->count());
    }

    /** 6. Successful payment creates PaymentAllocation */
    public function test_successful_payment_creates_payment_allocation(): void
    {
        $this->fakePaystack();

        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));
        $checkout = PaymentCheckout::query()->first();

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $confirmation->confirmReference($checkout->reference);

        $this->assertSame(1, PaymentAllocation::query()->count());
        $allocation = PaymentAllocation::query()->first();

        $payment = Payment::query()->first();
        $invoice = Invoice::query()->first();

        $this->assertSame($payment->id, $allocation->payment_id);
        $this->assertSame($invoice->id, $allocation->invoice_id);
        $this->assertSame(500000, $allocation->amount);
        $this->assertNotNull($allocation->allocated_at);
    }

    /** 7. Full allocation sets invoice paid */
    public function test_full_allocation_sets_invoice_paid(): void
    {
        $this->fakePaystack();

        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));
        $checkout = PaymentCheckout::query()->first();

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $confirmation->confirmReference($checkout->reference);

        $invoice = Invoice::query()->first();
        $this->assertSame('paid', $invoice->status);
        $this->assertTrue($invoice->isPaid());
        $this->assertSame(500000, $invoice->amount_paid);
        $this->assertSame(0, $invoice->amount_due);
    }

    /** 8. paid_at set on first full settlement */
    public function test_paid_at_set_on_first_full_settlement(): void
    {
        $this->fakePaystack();

        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));
        $checkout = PaymentCheckout::query()->first();

        $invoice = Invoice::query()->first();
        $this->assertNull($invoice->paid_at);

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $confirmation->confirmReference($checkout->reference);

        $invoice->refresh();
        $this->assertNotNull($invoice->paid_at);
        $firstPaidAt = $invoice->paid_at;

        // Idempotent second confirmation preserves original paid_at
        $confirmation->confirmReference($checkout->reference);
        $invoice->refresh();
        $this->assertSame($firstPaidAt->timestamp, $invoice->paid_at->timestamp);
    }

    /** 9. Repeated confirmation does not duplicate Payment */
    public function test_repeated_confirmation_does_not_duplicate_payment(): void
    {
        $this->fakePaystack();

        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));
        $checkout = PaymentCheckout::query()->first();

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $confirmation->confirmReference($checkout->reference);
        $confirmation->confirmReference($checkout->reference);
        $confirmation->confirmReference($checkout->reference);

        $this->assertSame(1, Payment::query()->count());
    }

    /** 10. Repeated confirmation does not duplicate allocation */
    public function test_repeated_confirmation_does_not_duplicate_allocation(): void
    {
        $this->fakePaystack();

        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));
        $checkout = PaymentCheckout::query()->first();

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $confirmation->confirmReference($checkout->reference);
        $confirmation->confirmReference($checkout->reference);

        $this->assertSame(1, PaymentAllocation::query()->count());
    }

    /** 11. Repeated confirmation does not fire InvoicePaid twice */
    public function test_repeated_confirmation_does_not_fire_invoice_paid_twice(): void
    {
        Event::fake([InvoicePaid::class]);

        $this->fakePaystack();

        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));
        $checkout = PaymentCheckout::query()->first();

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $confirmation->confirmReference($checkout->reference);

        Event::assertDispatched(InvoicePaid::class, 1);

        // Second confirmation
        $confirmation->confirmReference($checkout->reference);

        Event::assertDispatched(InvoicePaid::class, 1);
    }

    /** 12. Callback + webhook same reference remains idempotent */
    public function test_callback_and_webhook_same_reference_remains_idempotent(): void
    {
        Event::fake([InvoicePaid::class]);

        $this->fakePaystack();

        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));
        $checkout = PaymentCheckout::query()->first();

        // 1. User returns via Callback
        $response = $this->actingAs($this->user)->get(route('billing.callback', ['reference' => $checkout->reference]));
        $response->assertRedirect(route('creator.home'));

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, PaymentAllocation::query()->count());
        $invoice = Invoice::query()->first();
        $this->assertSame('paid', $invoice->status);
        $firstPaidAt = $invoice->paid_at;

        // 2. Webhook arrives slightly later with same reference
        $payload = [
            'event' => 'charge.success',
            'data' => [
                'status' => 'success',
                'reference' => $checkout->reference,
                'id' => 'pstk_123',
                'amount' => 500000,
                'currency' => 'NGN',
                'customer' => ['customer_code' => 'CUS_test'],
                'metadata' => [
                    'organization_id' => $this->org->id,
                    'plan_id' => $this->starterPlan->id,
                    'invoice_id' => $invoice->id,
                ],
            ],
        ];

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $confirmation->confirmFromPaystackData($payload['data']);

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, PaymentAllocation::query()->count());
        $invoice->refresh();
        $this->assertSame($firstPaidAt->timestamp, $invoice->paid_at->timestamp);
        Event::assertDispatched(InvoicePaid::class, 1);
    }

    /** 13. Partial allocation produces partially_paid */
    public function test_partial_allocation_produces_partially_paid(): void
    {
        Event::fake([InvoicePartiallyPaid::class, InvoicePaid::class]);

        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->proPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->proPlan->id,
            'billing_period_start' => now()->startOfDay(),
            'billing_period_end' => now()->addMonth()->startOfDay(),
            'subtotal' => 1200000,
            'total' => 1200000,
            'amount_paid' => 0,
            'amount_due' => 1200000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        // Confirmed partial payment of 500000 towards 1200000 invoice
        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'lma_part_'.uniqid(),
            'provider' => 'paystack',
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $settlement = app(InvoiceSettlementService::class);
        $settlement->settlePayment($payment, $invoice);

        $invoice->refresh();
        $this->assertSame('partially_paid', $invoice->status);
        $this->assertSame(500000, $invoice->amount_paid);
        $this->assertSame(700000, $invoice->amount_due);
        $this->assertNull($invoice->paid_at);

        Event::assertDispatched(InvoicePartiallyPaid::class, 1);
        Event::assertNotDispatched(InvoicePaid::class);
    }

    /** 14. amount_paid derived correctly from allocations */
    public function test_amount_paid_derived_correctly_from_allocations(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->proPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->proPlan->id,
            'billing_period_start' => now()->startOfDay(),
            'billing_period_end' => now()->addMonth()->startOfDay(),
            'subtotal' => 1000000,
            'total' => 1000000,
            'amount_paid' => 0,
            'amount_due' => 1000000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $payment1 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'p1_'.uniqid(),
            'amount' => 350000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $payment2 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'p2_'.uniqid(),
            'amount' => 250000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $settlement = app(InvoiceSettlementService::class);
        $settlement->settlePayment($payment1, $invoice);
        $settlement->settlePayment($payment2, $invoice);

        $invoice->refresh();
        $this->assertSame(600000, $invoice->amount_paid);
        $this->assertSame(400000, $invoice->amount_due);
    }

    /** 15. amount_due derived correctly */
    public function test_amount_due_derived_correctly(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'billing_period_start' => now()->startOfDay(),
            'billing_period_end' => now()->addMonth()->startOfDay(),
            'subtotal' => 700000,
            'total' => 700000,
            'amount_paid' => 0,
            'amount_due' => 700000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'due_test_'.uniqid(),
            'amount' => 450000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        $invoice->refresh();
        $this->assertSame(250000, $invoice->amount_due);
        $this->assertSame(450000, $invoice->amount_paid);
    }

    /** 16. Overpayment does not over-allocate invoice */
    public function test_overpayment_does_not_over_allocate_invoice(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'billing_period_start' => now()->startOfDay(),
            'billing_period_end' => now()->addMonth()->startOfDay(),
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        // Overpayment: 800000 confirmed for a 500000 invoice
        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'overpay_'.uniqid(),
            'amount' => 800000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        $invoice->refresh();
        $this->assertSame(500000, $invoice->amount_paid);
        $this->assertSame(0, $invoice->amount_due);
        $this->assertSame('paid', $invoice->status);

        // Exactly 500000 allocated to the invoice
        $allocation = PaymentAllocation::query()->where('invoice_id', $invoice->id)->first();
        $this->assertSame(500000, $allocation->amount);
    }

    /** 17. Unallocated overpayment remains accounted for */
    public function test_unallocated_overpayment_remains_accounted_for(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'billing_period_start' => now()->startOfDay(),
            'billing_period_end' => now()->addMonth()->startOfDay(),
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'unalloc_'.uniqid(),
            'amount' => 800000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        $this->assertSame(500000, $payment->allocatedAmount());
        $this->assertSame(300000, $payment->unallocatedAmount());
        $this->assertFalse($payment->isFullyAllocated());
    }

    /** 18. Multiple confirmed payments can settle one invoice */
    public function test_multiple_confirmed_payments_can_settle_one_invoice(): void
    {
        Event::fake([InvoicePaid::class, InvoicePartiallyPaid::class]);

        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'billing_period_start' => now()->startOfDay(),
            'billing_period_end' => now()->addMonth()->startOfDay(),
            'subtotal' => 500000,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $payment1 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'part1_'.uniqid(),
            'amount' => 200000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $payment2 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'part2_'.uniqid(),
            'amount' => 300000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $settlement = app(InvoiceSettlementService::class);

        // First payment partially settles
        $settlement->settlePayment($payment1, $invoice);
        $invoice->refresh();
        $this->assertSame('partially_paid', $invoice->status);
        $this->assertSame(200000, $invoice->amount_paid);
        $this->assertSame(300000, $invoice->amount_due);
        Event::assertDispatched(InvoicePartiallyPaid::class, 1);
        Event::assertNotDispatched(InvoicePaid::class);

        // Second payment completes settlement
        $settlement->settlePayment($payment2, $invoice);
        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(500000, $invoice->amount_paid);
        $this->assertSame(0, $invoice->amount_due);
        $this->assertNotNull($invoice->paid_at);
        Event::assertDispatched(InvoicePaid::class, 1);

        $this->assertSame(2, PaymentAllocation::query()->where('invoice_id', $invoice->id)->count());
    }

    /** 19. Failed attempt followed by success settles correctly */
    public function test_failed_attempt_followed_by_success_settles_correctly(): void
    {
        $this->fakePaystack();

        // 1. First checkout attempt
        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));
        $attempt1 = PaymentAttempt::query()->first();
        $invoice = Invoice::query()->first();

        // Mark attempt 1 as failed
        $confirmation = app(PaystackPaymentConfirmationService::class);
        $confirmation->confirmFromPaystackData([
            'status' => 'failed',
            'reference' => $attempt1->reference,
        ]);
        $attempt1->refresh();
        $this->assertSame('failed', $attempt1->status);
        $this->assertSame('open', $invoice->fresh()->status);

        // 2. Creator retries checkout
        $this->actingAs($this->user)->post(route('billing.checkout', $this->starterPlan));
        $this->assertSame(2, PaymentAttempt::query()->count());
        $attempt2 = PaymentAttempt::query()->latest('id')->first();
        $this->assertNotSame($attempt1->reference, $attempt2->reference);

        // Attempt 2 succeeds
        $confirmation->confirmFromPaystackData([
            'status' => 'success',
            'reference' => $attempt2->reference,
            'amount' => 500000,
            'currency' => 'NGN',
            'customer' => ['customer_code' => 'CUS_test'],
            'metadata' => ['invoice_id' => $invoice->id],
        ]);

        $attempt1->refresh();
        $attempt2->refresh();
        $invoice->refresh();

        $this->assertSame('failed', $attempt1->status);
        $this->assertSame('succeeded', $attempt2->status);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(500000, $invoice->amount_paid);
        $this->assertSame(0, $invoice->amount_due);
    }

    /** 20. Issued financial facts remain immutable after settlement */
    public function test_issued_financial_facts_remain_immutable_after_settlement(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $start = Carbon::parse('2026-10-19')->startOfDay();
        $end = Carbon::parse('2026-11-18')->startOfDay();
        $issuedAt = Carbon::parse('2026-10-19 10:00:00');

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'SM-2026-000888',
            'billing_period_start' => $start,
            'billing_period_end' => $end,
            'currency' => 'NGN',
            'subtotal' => 500000,
            'discount_total' => 0,
            'tax_total' => 0,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Open->value,
            'issued_at' => $issuedAt,
        ]);

        $invoice->lines()->create([
            'description' => 'Starter monthly subscription',
            'quantity' => 1,
            'unit_amount' => 500000,
            'subtotal' => 500000,
            'total' => 500000,
        ]);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'immut_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        app(InvoiceSettlementService::class)->settlePayment($payment, $invoice);

        $invoice->refresh();

        // Immutable financial facts are strictly preserved:
        $this->assertSame('SM-2026-000888', $invoice->invoice_number);
        $this->assertSame($this->org->id, $invoice->organization_id);
        $this->assertSame($sub->id, $invoice->subscription_id);
        $this->assertSame($this->starterPlan->id, $invoice->plan_id);
        $this->assertSame('2026-10-19', $invoice->billing_period_start->toDateString());
        $this->assertSame('2026-11-18', $invoice->billing_period_end->toDateString());
        $this->assertSame('NGN', $invoice->currency);
        $this->assertSame(500000, $invoice->subtotal);
        $this->assertSame(0, $invoice->discount_total);
        $this->assertSame(0, $invoice->tax_total);
        $this->assertSame(500000, $invoice->total);
        $this->assertSame($issuedAt->timestamp, $invoice->issued_at->timestamp);
        $this->assertSame(1, $invoice->lines()->count());
        $this->assertSame('Starter monthly subscription', $invoice->lines->first()->description);

        // Only settlement fields changed:
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(500000, $invoice->amount_paid);
        $this->assertSame(0, $invoice->amount_due);
        $this->assertNotNull($invoice->paid_at);
    }

    /** 21. Legacy checkout without invoice_id still confirms safely */
    public function test_legacy_checkout_without_invoice_id_still_confirms_safely(): void
    {
        $ref = 'legacy_no_invoice_'.uniqid();
        PaymentCheckout::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_id' => null, // legacy checkout without invoice_id
            'reference' => $ref,
            'status' => PaymentCheckout::STATUS_PENDING,
            'amount' => $this->starterPlan->amount,
            'currency' => 'NGN',
        ]);

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $ok = $confirmation->confirmFromPaystackData([
            'status' => 'success',
            'reference' => $ref,
            'amount' => 500000,
            'currency' => 'NGN',
            'customer' => ['customer_code' => 'CUS_legacy'],
            'metadata' => ['organization_id' => $this->org->id, 'plan_id' => $this->starterPlan->id],
        ]);

        $this->assertTrue($ok);
        $this->assertSame(1, Payment::query()->where('reference', $ref)->count());
        $this->assertSame(1, PaymentAllocation::query()->count());

        $invoice = Invoice::query()->where('payment_reference', $ref)->first();
        $this->assertNotNull($invoice);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(500000, $invoice->amount_paid);
        $this->assertSame(0, $invoice->amount_due);
    }

    /** 22. Active Phase 2 invoice uniqueness remains intact */
    public function test_active_phase2_invoice_uniqueness_remains_intact(): void
    {
        $start = Carbon::parse('2026-10-19')->startOfDay();
        $end = Carbon::parse('2026-11-18')->startOfDay();

        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active,
        ]);

        // First active invoice
        Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'billing_period_start' => $start,
            'billing_period_end' => $end,
            'total' => 500000,
            'status' => InvoiceStatus::Open->value,
        ]);

        // Second active invoice for same period must violate SQLite partial unique index
        $this->expectException(QueryException::class);
        Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->proPlan->id,
            'billing_period_start' => $start,
            'billing_period_end' => $end,
            'total' => 1200000,
            'status' => InvoiceStatus::Open->value,
        ]);
    }

    /** 23. SQLite constraints enforce duplicate protection */
    public function test_sqlite_constraints_enforce_duplicate_protection(): void
    {
        $ref = 'uniq_ref_'.uniqid();

        Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => $ref,
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        // Duplicate payment reference violation
        try {
            Payment::query()->create([
                'organization_id' => $this->org->id,
                'reference' => $ref,
                'amount' => 500000,
                'currency' => 'NGN',
                'status' => Payment::STATUS_SUCCEEDED,
                'confirmed_at' => now(),
            ]);
            $this->fail('Expected QueryException for duplicate payment reference.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
        }

        // Duplicate allocation for same (payment_id, invoice_id)
        $payment = Payment::query()->where('reference', $ref)->first();
        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'total' => 500000,
            'status' => InvoiceStatus::Open->value,
        ]);

        PaymentAllocation::query()->create([
            'payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'amount' => 250000,
            'allocated_at' => now(),
        ]);

        try {
            PaymentAllocation::query()->create([
                'payment_id' => $payment->id,
                'invoice_id' => $invoice->id,
                'amount' => 250000,
                'allocated_at' => now(),
            ]);
            $this->fail('Expected QueryException for duplicate (payment_id, invoice_id) allocation.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
        }
    }

    /** 24. Transaction failure does not leave half-created records */
    public function test_transaction_failure_does_not_leave_half_created_records(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Trialing,
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
        ]);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'tx_fail_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        try {
            DB::transaction(function () use ($payment, $invoice) {
                PaymentAllocation::query()->create([
                    'payment_id' => $payment->id,
                    'invoice_id' => $invoice->id,
                    'amount' => 500000,
                    'allocated_at' => now(),
                ]);

                // Simulate unexpected crash before commit
                throw new \RuntimeException('Database or network connection failed abruptly.');
            });
        } catch (\RuntimeException $e) {
            // Expected
        }

        // Allocation was rolled back cleanly
        $this->assertSame(0, PaymentAllocation::query()->count());
        $invoice->refresh();
        $this->assertSame(0, $invoice->amount_paid);
        $this->assertSame('open', $invoice->status);
    }

    /** 25. Cancelled/void invoice cannot be accidentally settled */
    public function test_cancelled_or_void_invoice_cannot_be_accidentally_settled(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active,
        ]);

        $voidInvoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Void->value,
            'currency' => 'NGN',
        ]);

        $cancelledInvoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Cancelled->value,
            'currency' => 'NGN',
        ]);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'settle_void_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $settlement = app(InvoiceSettlementService::class);

        // Attempting to settle void invoice must throw DomainException
        try {
            $settlement->settlePayment($payment, $voidInvoice);
            $this->fail('Expected DomainException when settling void invoice.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Cannot settle void invoice', $e->getMessage());
        }

        // Attempting to settle cancelled invoice must throw DomainException
        try {
            $settlement->settlePayment($payment, $cancelledInvoice);
            $this->fail('Expected DomainException when settling cancelled invoice.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Cannot settle cancelled invoice', $e->getMessage());
        }

        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSame('void', $voidInvoice->fresh()->status);
        $this->assertSame('cancelled', $cancelledInvoice->fresh()->status);
    }

    /**
     * Hardening 1 (Sequential Baseline): Multi-payment sequential settlement.
     * When two different confirmed payments target the same invoice sequentially:
     * SUM(payment_allocations.amount WHERE invoice_id = X) <= invoice.total.
     * The first allocates 700000; the second allocates 0, remaining as unallocated on payment B.
     */
    public function test_sequential_multi_payment_settlement_allocates_at_most_invoice_total(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'INV-CONCUR-700K',
            'subtotal' => 700000,
            'discount_total' => 0,
            'tax_total' => 0,
            'total' => 700000,
            'amount_paid' => 0,
            'amount_due' => 700000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $paymentA = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_concurrent_a_'.uniqid(),
            'amount' => 700000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $paymentB = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_concurrent_b_'.uniqid(),
            'amount' => 700000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $settlement = app(InvoiceSettlementService::class);

        // First payment settles invoice fully
        $settlement->settlePayment($paymentA, $invoice);

        // Second payment settles against the now-paid invoice
        $settlement->settlePayment($paymentB, $invoice);

        // Invariant check: SUM(payment_allocations.amount WHERE invoice_id = X) <= invoice.total
        $totalAllocatedToInvoice = (int) PaymentAllocation::query()
            ->where('invoice_id', $invoice->id)
            ->sum('amount');

        $this->assertSame(700000, $totalAllocatedToInvoice);
        $this->assertLessThanOrEqual($invoice->total, $totalAllocatedToInvoice);

        // Invoice state
        $freshInvoice = $invoice->fresh();
        $this->assertSame(InvoiceStatus::Paid->value, $freshInvoice->status);
        $this->assertSame(700000, $freshInvoice->amount_paid);
        $this->assertSame(0, $freshInvoice->amount_due);

        // Payment A state: fully allocated
        $this->assertSame(700000, $paymentA->allocatedAmount());
        $this->assertSame(0, $paymentA->unallocatedAmount());

        // Payment B state: 0 allocated to invoice, 700000 unallocated balance
        $this->assertSame(0, $paymentB->allocatedAmount());
        $this->assertSame(700000, $paymentB->unallocatedAmount());

        // Exactly one allocation record exists for invoice (from Payment A)
        $this->assertSame(1, PaymentAllocation::query()->where('invoice_id', $invoice->id)->count());
        $allocation = PaymentAllocation::query()->where('invoice_id', $invoice->id)->first();
        $this->assertSame($paymentA->id, $allocation->payment_id);
        $this->assertSame(700000, $allocation->amount);
    }

    /**
     * Hardening 2: Provider reference delivery ordering and uniqueness.
     * Webhook arrives first, then callback, then manual verification.
     * Verifies that the same provider transaction arriving in any order creates:
     * exactly one Payment, one PaymentAllocation, and one settlement transition.
     */
    public function test_provider_reference_delivery_ordering_and_uniqueness(): void
    {
        $this->fakePaystack();

        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => $this->starterPlan->amount,
            'amount_paid' => 0,
            'amount_due' => $this->starterPlan->amount,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $checkoutRef = 'soundmix_ref_ord_'.uniqid();
        $providerRef = 'pstk_tx_unique_'.uniqid();

        $attempt = PaymentAttempt::query()->create([
            'organization_id' => $this->org->id,
            'invoice_id' => $invoice->id,
            'reference' => $checkoutRef,
            'provider_reference' => $providerRef,
            'provider' => 'paystack',
            'amount' => $this->starterPlan->amount,
            'currency' => 'NGN',
            'status' => PaymentAttempt::STATUS_PENDING,
            'initiated_at' => now(),
        ]);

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

        $paystackPayload = [
            'status' => 'success',
            'reference' => $checkoutRef,
            'id' => $providerRef,
            'amount' => $this->starterPlan->amount,
            'currency' => 'NGN',
            'paid_at' => now()->toIso8601String(),
            'channel' => 'card',
            'metadata' => [
                'organization_id' => $this->org->id,
                'plan_id' => $this->starterPlan->id,
                'invoice_id' => $invoice->id,
            ],
            'customer' => ['customer_code' => 'CUS_ord'],
            'authorization' => ['authorization_code' => 'AUTH_ord', 'reusable' => true, 'channel' => 'card'],
        ];

        Event::fake([PaymentAttemptSucceeded::class, InvoicePaid::class]);

        $confirmation = app(PaystackPaymentConfirmationService::class);

        // 1. Order 1: Webhook arrives first
        $res1 = $confirmation->confirmFromPaystackData($paystackPayload);
        $this->assertTrue($res1);

        // 2. Order 2: Callback arrives second
        $res2 = $confirmation->confirmFromPaystackData($paystackPayload);
        $this->assertTrue($res2);

        // 3. Order 3: Manual admin/cron verification arrives third
        $res3 = $confirmation->confirmReference($checkoutRef);
        $this->assertTrue($res3);

        // Invariants
        $this->assertSame(1, Payment::query()->where('reference', $checkoutRef)->count());
        $this->assertSame(1, PaymentAllocation::query()->where('invoice_id', $invoice->id)->count());

        $freshInvoice = $invoice->fresh();
        $this->assertSame(InvoiceStatus::Paid->value, $freshInvoice->status);
        $this->assertSame($this->starterPlan->amount, $freshInvoice->amount_paid);
        $this->assertSame(0, $freshInvoice->amount_due);

        // Assert events were fired exactly once
        Event::assertDispatched(InvoicePaid::class, 1);
        Event::assertDispatched(PaymentAttemptSucceeded::class, 1);
    }

    /**
     * Hardening 3: Event after-commit safety.
     * Downstream listener exceptions must NOT roll back financial records.
     */
    public function test_event_after_commit_safety_listener_exception_does_not_rollback_settlement(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 200000,
            'amount_paid' => 0,
            'amount_due' => 200000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_event_fail_'.uniqid(),
            'amount' => 200000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        // Register a listener that blows up
        Event::listen(InvoicePaid::class, function () {
            throw new \RuntimeException('Simulated downstream webhook or analytics crash');
        });

        $settlement = app(InvoiceSettlementService::class);

        // Must complete without throwing the listener's exception to caller
        $settlement->settlePayment($payment, $invoice);

        // The financial records must be durably committed in the database
        $freshInvoice = $invoice->fresh();
        $this->assertSame(InvoiceStatus::Paid->value, $freshInvoice->status);
        $this->assertSame(200000, $freshInvoice->amount_paid);
        $this->assertSame(0, $freshInvoice->amount_due);
        $this->assertSame(1, PaymentAllocation::query()->where('invoice_id', $invoice->id)->count());
    }

    /**
     * Hardening 4: Legacy checkout confirmed twice produces single invoice and allocation.
     * Legacy checkout without invoice_id confirmed twice produces:
     * exactly one legacy invoice, one Payment, one allocation, zero duplicate settlements.
     */
    public function test_legacy_checkout_confirmed_twice_produces_single_invoice_and_allocation(): void
    {
        $this->fakePaystack();
        $ref = 'legacy_twice_'.uniqid();

        $checkout = PaymentCheckout::query()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_id' => null, // Legacy checkout
            'reference' => $ref,
            'paystack_reference' => $ref,
            'amount' => $this->starterPlan->amount,
            'currency' => 'NGN',
            'status' => PaymentCheckout::STATUS_PENDING,
        ]);

        $payload = [
            'status' => 'success',
            'reference' => $ref,
            'id' => 'pstk_tx_leg_twice',
            'amount' => $this->starterPlan->amount,
            'currency' => 'NGN',
            'paid_at' => now()->toIso8601String(),
            'channel' => 'card',
            'metadata' => [
                'organization_id' => $this->org->id,
                'plan_id' => $this->starterPlan->id,
                // No invoice_id in metadata
            ],
            'customer' => ['customer_code' => 'CUS_leg_twice'],
            'authorization' => ['authorization_code' => 'AUTH_leg_twice', 'reusable' => true, 'channel' => 'card'],
        ];

        $confirmation = app(PaystackPaymentConfirmationService::class);

        // First confirmation
        $res1 = $confirmation->confirmFromPaystackData($payload);
        $this->assertTrue($res1);

        // Second confirmation
        $res2 = $confirmation->confirmFromPaystackData($payload);
        $this->assertTrue($res2);

        // Assertions: exactly 1 legacy Invoice, 1 Payment, 1 PaymentAllocation
        $invoices = Invoice::query()->where('organization_id', $this->org->id)->get();
        $this->assertCount(1, $invoices);
        $legacyInvoice = $invoices->first();

        $this->assertSame($ref, $legacyInvoice->payment_reference);
        $this->assertSame(InvoiceStatus::Paid->value, $legacyInvoice->status);
        $this->assertSame($this->starterPlan->amount, $legacyInvoice->amount_paid);

        $this->assertSame(1, Payment::query()->where('reference', $ref)->count());
        $this->assertSame(1, PaymentAllocation::query()->where('invoice_id', $legacyInvoice->id)->count());
        $this->assertSame($legacyInvoice->id, $checkout->fresh()->invoice_id);
    }

    /**
     * Hardening 5: Legacy checkout reuses existing historical invoice without duplication.
     * Legacy checkout without invoice_id where matching historical invoice already exists
     * safely resolves and reuses it without fabricating duplicate invoices.
     * Exact lookup key:
     * Key 1: where payment_reference = $reference
     * Key 2: where organization_id = $org->id AND subscription_id = $sub->id AND status NOT IN ('void', 'cancelled')
     */
    public function test_legacy_checkout_reuses_existing_historical_invoice_without_duplication(): void
    {
        $this->fakePaystack();

        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now(),
        ]);

        // Pre-existing Phase 2 generated open invoice for this subscription
        $existingInvoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_number' => 'INV-HISTORICAL-001',
            'subtotal' => $this->starterPlan->amount,
            'discount_total' => 0,
            'tax_total' => 0,
            'total' => $this->starterPlan->amount,
            'amount_paid' => 0,
            'amount_due' => $this->starterPlan->amount,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $ref = 'legacy_hist_'.uniqid();

        // Legacy checkout created without invoice_id
        $checkout = PaymentCheckout::query()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'plan_id' => $this->starterPlan->id,
            'invoice_id' => null,
            'reference' => $ref,
            'paystack_reference' => $ref,
            'amount' => $this->starterPlan->amount,
            'currency' => 'NGN',
            'status' => PaymentCheckout::STATUS_PENDING,
        ]);

        $payload = [
            'status' => 'success',
            'reference' => $ref,
            'id' => 'pstk_tx_leg_hist',
            'amount' => $this->starterPlan->amount,
            'currency' => 'NGN',
            'paid_at' => now()->toIso8601String(),
            'channel' => 'card',
            'metadata' => [
                'organization_id' => $this->org->id,
                'plan_id' => $this->starterPlan->id,
            ],
            'customer' => ['customer_code' => 'CUS_leg_hist'],
            'authorization' => ['authorization_code' => 'AUTH_leg_hist', 'reusable' => true, 'channel' => 'card'],
        ];

        $confirmation = app(PaystackPaymentConfirmationService::class);
        $res = $confirmation->confirmFromPaystackData($payload);

        $this->assertTrue($res);

        // Total invoices in system for this organization must still be 1 (no duplicate fabricated)
        $invoices = Invoice::query()->where('organization_id', $this->org->id)->get();
        $this->assertCount(1, $invoices);

        $resolvedInvoice = $invoices->first();
        $this->assertSame($existingInvoice->id, $resolvedInvoice->id);
        $this->assertSame($ref, $resolvedInvoice->payment_reference);
        $this->assertSame(InvoiceStatus::Paid->value, $resolvedInvoice->status);
        $this->assertSame($this->starterPlan->amount, $resolvedInvoice->amount_paid);

        // Checkout updated with the resolved invoice id
        $this->assertSame($existingInvoice->id, $checkout->fresh()->invoice_id);
    }

    /**
     * Hardening 6: Invoice allocation sum invariant enforced transactionally.
     * Enforces that total allocated to invoice never exceeds invoice.total.
     */
    public function test_invoice_allocation_sum_invariant_enforced_transactionally(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 100000,
            'amount_paid' => 0,
            'amount_due' => 100000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_inv_inv_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        // Manually pre-seed an allocation that already maxes out the invoice
        PaymentAllocation::query()->create([
            'payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'amount' => 100000,
            'allocated_at' => now(),
        ]);

        $settlement = app(InvoiceSettlementService::class);

        // Second payment attempting to allocate more to an already-full invoice
        $payment2 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_inv_inv2_'.uniqid(),
            'amount' => 50000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        // settlePayment should detect remaining due = 0 and allocate 0
        $settlement->settlePayment($payment2, $invoice);

        $totalAllocated = (int) PaymentAllocation::query()->where('invoice_id', $invoice->id)->sum('amount');
        $this->assertLessThanOrEqual($invoice->total, $totalAllocated);
        $this->assertSame(100000, $totalAllocated);
    }

    /**
     * Hardening 7: Payment allocation sum invariant enforced transactionally.
     * Enforces that total allocated from payment never exceeds payment.amount.
     */
    public function test_payment_allocation_sum_invariant_enforced_transactionally(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now(),
        ]);

        $invoice1 = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 300000,
            'amount_paid' => 0,
            'amount_due' => 300000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $invoice2 = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 300000,
            'amount_paid' => 0,
            'amount_due' => 300000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_inv_pmt_'.uniqid(),
            'amount' => 400000, // Total available: 400,000
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $settlement = app(InvoiceSettlementService::class);

        // Settle invoice 1: allocates 300,000. Remaining payment unallocated: 100,000.
        $settlement->settlePayment($payment, $invoice1);
        $this->assertSame(300000, $payment->allocatedAmount());
        $this->assertSame(100000, $payment->unallocatedAmount());

        // Settle invoice 2: invoice2 is due 300,000, but payment only has 100,000 available.
        $settlement->settlePayment($payment, $invoice2);

        // Total allocated from payment must equal exactly 400000 <= 400000
        $this->assertSame(400000, $payment->allocatedAmount());
        $this->assertSame(0, $payment->unallocatedAmount());

        $totalAllocatedFromPayment = (int) PaymentAllocation::query()
            ->where('payment_id', $payment->id)
            ->sum('amount');
        $this->assertLessThanOrEqual($payment->amount, $totalAllocatedFromPayment);
        $this->assertSame(400000, $totalAllocatedFromPayment);

        // Invoice 2 is partially paid with 100,000
        $freshInvoice2 = $invoice2->fresh();
        $this->assertSame(InvoiceStatus::PartiallyPaid->value, $freshInvoice2->status);
        $this->assertSame(100000, $freshInvoice2->amount_paid);
        $this->assertSame(200000, $freshInvoice2->amount_due);
    }

    /**
     * Hardening 8: Failure atomicity.
     * Inject failure during settlement process; prove database rolls back cleanly.
     */
    public function test_settlement_failure_atomicity_does_not_leave_half_settled_records(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 250000,
            'amount_paid' => 0,
            'amount_due' => 250000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_atomic_'.uniqid(),
            'amount' => 250000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $settlement = app(InvoiceSettlementService::class);

        // Inject exception using DB transaction hook / simulation
        try {
            DB::transaction(function () use ($settlement, $payment, $invoice) {
                $settlement->settlePayment($payment, $invoice);
                throw new \RuntimeException('Simulated power outage / hardware fault before outer commit');
            });
            $this->fail('Expected transaction exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated power outage / hardware fault before outer commit', $e->getMessage());
        }

        // Database must have cleanly rolled back
        $this->assertSame(0, PaymentAllocation::query()->where('invoice_id', $invoice->id)->count());
        $freshInvoice = $invoice->fresh();
        $this->assertSame(InvoiceStatus::Open->value, $freshInvoice->status);
        $this->assertSame(0, $freshInvoice->amount_paid);
        $this->assertSame(250000, $freshInvoice->amount_due);
        $this->assertNull($freshInvoice->paid_at);
        $this->assertSame(250000, $payment->unallocatedAmount());
    }

    /**
     * Database Integrity Gate 1: Same provider transaction cannot create two Payments.
     * Enforced at the database level via UNIQUE(provider, provider_reference).
     */
    public function test_same_provider_transaction_cannot_create_two_payments(): void
    {
        $providerRef = 'pstk_unique_tx_'.uniqid();

        Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'ref_one_'.uniqid(),
            'provider' => 'paystack',
            'provider_reference' => $providerRef,
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);

        // Attempting to insert a second Payment with the same provider and provider_reference must fail
        Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'ref_two_'.uniqid(),
            'provider' => 'paystack',
            'provider_reference' => $providerRef,
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);
    }

    /**
     * Database Integrity Gate 2: Different provider transactions can create separate Payments.
     */
    public function test_different_provider_transactions_can_create_separate_payments(): void
    {
        $payment1 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'ref_diff_1_'.uniqid(),
            'provider' => 'paystack',
            'provider_reference' => 'pstk_diff_1_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $payment2 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'ref_diff_2_'.uniqid(),
            'provider' => 'paystack',
            'provider_reference' => 'pstk_diff_2_'.uniqid(),
            'amount' => 500000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $this->assertNotSame($payment1->id, $payment2->id);
        $this->assertSame(2, Payment::query()->whereIn('id', [$payment1->id, $payment2->id])->count());
    }

    /**
     * Database Integrity Gate 3: Null provider_reference behaves safely before confirmation.
     * Partial unique index allows multiple null provider_reference records.
     */
    public function test_null_provider_reference_behaves_safely_before_confirmation(): void
    {
        $p1 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'ref_null_1_'.uniqid(),
            'provider' => 'paystack',
            'provider_reference' => null,
            'amount' => 100000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $p2 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'ref_null_2_'.uniqid(),
            'provider' => 'paystack',
            'provider_reference' => null,
            'amount' => 200000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $this->assertNull($p1->provider_reference);
        $this->assertNull($p2->provider_reference);
        $this->assertSame(2, Payment::query()->whereIn('id', [$p1->id, $p2->id])->count());
    }

    /**
     * Database Integrity Gate 4: Callback + webhook race converges to one Payment.
     */
    public function test_callback_and_webhook_race_converges_to_one_payment(): void
    {
        $this->fakePaystack();

        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => $this->starterPlan->amount,
            'amount_paid' => 0,
            'amount_due' => $this->starterPlan->amount,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $checkoutRef = 'soundmix_race_ref_'.uniqid();
        $providerRef = 'pstk_race_tx_'.uniqid();

        PaymentCheckout::query()->create([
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

        $payload = [
            'status' => 'success',
            'reference' => $checkoutRef,
            'id' => $providerRef,
            'amount' => $this->starterPlan->amount,
            'currency' => 'NGN',
            'paid_at' => now()->toIso8601String(),
            'channel' => 'card',
            'metadata' => [
                'organization_id' => $this->org->id,
                'plan_id' => $this->starterPlan->id,
                'invoice_id' => $invoice->id,
            ],
            'customer' => ['customer_code' => 'CUS_race'],
            'authorization' => ['authorization_code' => 'AUTH_race', 'reusable' => true, 'channel' => 'card'],
        ];

        $confirmation = app(PaystackPaymentConfirmationService::class);

        // Simulate two simultaneous callers (callback and webhook)
        $resA = $confirmation->confirmFromPaystackData($payload);
        $resB = $confirmation->confirmFromPaystackData($payload);

        $this->assertTrue($resA);
        $this->assertTrue($resB);

        // Exact DB counts: exactly 1 payment and 1 allocation
        $this->assertSame(1, Payment::query()->where('provider_reference', $providerRef)->count());
        $this->assertSame(1, PaymentAllocation::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(InvoiceStatus::Paid->value, $invoice->fresh()->status);
        $this->assertSame(0, $invoice->fresh()->amount_due);
    }

    /**
     * Database Integrity Gate 5: Allocation sum never exceeds invoice total under competing payments.
     */
    public function test_allocation_sum_never_exceeds_invoice_total_under_competing_payments(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 600000,
            'amount_paid' => 0,
            'amount_due' => 600000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $payment1 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_compete_1_'.uniqid(),
            'provider' => 'paystack',
            'provider_reference' => 'pstk_comp_1_'.uniqid(),
            'amount' => 400000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $payment2 = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_compete_2_'.uniqid(),
            'provider' => 'paystack',
            'provider_reference' => 'pstk_comp_2_'.uniqid(),
            'amount' => 400000,
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $settlement = app(InvoiceSettlementService::class);
        $settlement->settlePayment($payment1, $invoice);
        $settlement->settlePayment($payment2, $invoice);

        $totalAllocated = (int) PaymentAllocation::query()->where('invoice_id', $invoice->id)->sum('amount');
        $this->assertSame(600000, $totalAllocated);
        $this->assertLessThanOrEqual($invoice->total, $totalAllocated);

        $fresh = $invoice->fresh();
        $this->assertSame(InvoiceStatus::Paid->value, $fresh->status);
        $this->assertSame(600000, $fresh->amount_paid);
        $this->assertSame(0, $fresh->amount_due);

        $this->assertSame(400000, $payment1->allocatedAmount());
        $this->assertSame(0, $payment1->unallocatedAmount());

        $this->assertSame(200000, $payment2->allocatedAmount());
        $this->assertSame(200000, $payment2->unallocatedAmount());
    }

    /**
     * Database Integrity Gate 6: Payment allocation sum never exceeds payment amount across invoices.
     */
    public function test_payment_allocation_sum_never_exceeds_payment_amount(): void
    {
        $sub = Subscription::query()->create([
            'organization_id' => $this->org->id,
            'plan_id' => $this->starterPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now(),
        ]);

        $invA = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $invB = Invoice::query()->create([
            'organization_id' => $this->org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $this->starterPlan->id,
            'total' => 500000,
            'amount_paid' => 0,
            'amount_due' => 500000,
            'status' => InvoiceStatus::Open->value,
            'currency' => 'NGN',
            'issued_at' => now(),
        ]);

        $payment = Payment::query()->create([
            'organization_id' => $this->org->id,
            'reference' => 'pay_split_'.uniqid(),
            'provider' => 'paystack',
            'provider_reference' => 'pstk_split_'.uniqid(),
            'amount' => 700000, // Total available: 700,000
            'currency' => 'NGN',
            'status' => Payment::STATUS_SUCCEEDED,
            'confirmed_at' => now(),
        ]);

        $settlement = app(InvoiceSettlementService::class);
        $settlement->settlePayment($payment, $invA);
        $settlement->settlePayment($payment, $invB);

        $totalAllocatedFromPayment = (int) PaymentAllocation::query()
            ->where('payment_id', $payment->id)
            ->sum('amount');

        $this->assertSame(700000, $totalAllocatedFromPayment);
        $this->assertLessThanOrEqual($payment->amount, $totalAllocatedFromPayment);
        $this->assertSame(0, $payment->unallocatedAmount());

        $this->assertSame(500000, $invA->fresh()->amount_paid);
        $this->assertSame(0, $invA->fresh()->amount_due);
        $this->assertSame(InvoiceStatus::Paid->value, $invA->fresh()->status);

        $this->assertSame(200000, $invB->fresh()->amount_paid);
        $this->assertSame(300000, $invB->fresh()->amount_due);
        $this->assertSame(InvoiceStatus::PartiallyPaid->value, $invB->fresh()->status);
    }

    /**
     * Database Integrity Gate 7: Real multi-process SQLite race condition test.
     * Two separate OS processes with separate database connections compete
     * simultaneously against a real SQLite database file.
     * Proves that under lock contention and concurrency, DB::transaction retries safely,
     * and SUM(allocations) <= invoice.total converges cleanly with zero violations.
     */
    public function test_sqlite_competing_concurrent_processes_converge_safely(): void
    {
        $dbPath = sys_get_temp_dir() . '/soundmix_race_' . uniqid() . '.sqlite';
        touch($dbPath);

        try {
            $phpBin = PHP_BINARY;
            $artisan = base_path('artisan');
            exec(sprintf('DB_CONNECTION=sqlite DB_DATABASE=%s %s %s migrate --force 2>&1', escapeshellarg($dbPath), escapeshellarg($phpBin), escapeshellarg($artisan)), $migOut, $migExit);
            $this->assertSame(0, $migExit, 'Migration on temporary SQLite file failed: ' . implode("\n", $migOut));

            config(['database.connections.sqlite_race' => [
                'driver' => 'sqlite',
                'database' => $dbPath,
                'prefix' => '',
            ]]);

            $org = Organization::on('sqlite_race')->create([
                'name' => 'Concur Org',
                'slug' => 'concur-org-' . uniqid(),
            ]);

            $plan = Plan::on('sqlite_race')->create([
                'name' => 'Starter Plan',
                'slug' => 'starter-' . uniqid(),
                'amount' => 700000,
                'currency' => 'NGN',
            ]);

            $sub = Subscription::on('sqlite_race')->create([
                'organization_id' => $org->id,
                'plan_id' => $plan->id,
                'status' => 'active',
            ]);

            $invoice = Invoice::on('sqlite_race')->create([
                'organization_id' => $org->id,
                'subscription_id' => $sub->id,
                'plan_id' => $plan->id,
                'invoice_number' => 'INV-RACE-700K',
                'total' => 700000,
                'amount_paid' => 0,
                'amount_due' => 700000,
                'status' => InvoiceStatus::Open->value,
                'currency' => 'NGN',
                'issued_at' => now(),
                'due_date' => now()->addDays(7),
            ]);
            $invoiceId = $invoice->id;

            $paymentA = Payment::on('sqlite_race')->create([
                'organization_id' => $org->id,
                'reference' => 'pay_proc_a_' . uniqid(),
                'provider' => 'paystack',
                'provider_reference' => 'pstk_race_a_' . uniqid(),
                'amount' => 700000,
                'currency' => 'NGN',
                'status' => Payment::STATUS_SUCCEEDED,
                'confirmed_at' => now(),
            ]);
            $paymentAId = $paymentA->id;

            $paymentB = Payment::on('sqlite_race')->create([
                'organization_id' => $org->id,
                'reference' => 'pay_proc_b_' . uniqid(),
                'provider' => 'paystack',
                'provider_reference' => 'pstk_race_b_' . uniqid(),
                'amount' => 700000,
                'currency' => 'NGN',
                'status' => Payment::STATUS_SUCCEEDED,
                'confirmed_at' => now(),
            ]);
            $paymentBId = $paymentB->id;

            $workerScript = sys_get_temp_dir() . '/soundmix_worker_' . uniqid() . '.php';
            $workerCode = <<<'PHP'
<?php
require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$paymentId = (int) $argv[1];
$invoiceId = (int) $argv[2];

$payment = \App\Models\Payment::findOrFail($paymentId);
$invoice = \App\Models\Invoice::findOrFail($invoiceId);

$settlement = app(\App\Services\InvoiceSettlementService::class);
$settlement->settlePayment($payment, $invoice);
exit(0);
PHP;
            $base = base_path();
            $workerCode = str_replace("__DIR__ . '/vendor", "'" . $base . "/vendor", $workerCode);
            $workerCode = str_replace("__DIR__ . '/bootstrap", "'" . $base . "/bootstrap", $workerCode);
            file_put_contents($workerScript, $workerCode);

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $cmdA = sprintf('DB_CONNECTION=sqlite DB_DATABASE=%s %s %s %d %d', escapeshellarg($dbPath), escapeshellarg($phpBin), escapeshellarg($workerScript), $paymentAId, $invoiceId);
            $cmdB = sprintf('DB_CONNECTION=sqlite DB_DATABASE=%s %s %s %d %d', escapeshellarg($dbPath), escapeshellarg($phpBin), escapeshellarg($workerScript), $paymentBId, $invoiceId);

            $procA = proc_open($cmdA, $descriptors, $pipesA);
            $procB = proc_open($cmdB, $descriptors, $pipesB);

            $this->assertIsResource($procA);
            $this->assertIsResource($procB);

            $outA = stream_get_contents($pipesA[1]);
            $errA = stream_get_contents($pipesA[2]);
            fclose($pipesA[0]); fclose($pipesA[1]); fclose($pipesA[2]);
            $statusA = proc_close($procA);

            $outB = stream_get_contents($pipesB[1]);
            $errB = stream_get_contents($pipesB[2]);
            fclose($pipesB[0]); fclose($pipesB[1]); fclose($pipesB[2]);
            $statusB = proc_close($procB);

            $this->assertSame(0, $statusA, "Process A failed: {$outA} {$errA}");
            $this->assertSame(0, $statusB, "Process B failed: {$outB} {$errB}");

            $totalAllocated = (int) PaymentAllocation::on('sqlite_race')->where('invoice_id', $invoiceId)->sum('amount');
            $this->assertSame(700000, $totalAllocated, "Total allocated to invoice must be exactly 700000 after contention");

            $freshInv = Invoice::on('sqlite_race')->find($invoiceId);
            $this->assertSame('paid', $freshInv->status);
            $this->assertSame(700000, (int) $freshInv->amount_paid);
            $this->assertSame(0, (int) $freshInv->amount_due);

            $allocA = (int) PaymentAllocation::on('sqlite_race')->where('payment_id', $paymentAId)->sum('amount');
            $this->assertLessThanOrEqual(700000, $allocA);

            $allocB = (int) PaymentAllocation::on('sqlite_race')->where('payment_id', $paymentBId)->sum('amount');
            $this->assertLessThanOrEqual(700000, $allocB);

            $this->assertSame(700000, $allocA + $allocB);
        } finally {
            if (isset($workerScript) && file_exists($workerScript)) {
                @unlink($workerScript);
            }
            if (isset($dbPath) && file_exists($dbPath)) {
                @unlink($dbPath);
            }
        }
    }

    private function fakePaystack(): void
    {
        $org = $this->org;
        $plan = $this->starterPlan;

        Http::fake(function ($request) use ($org, $plan) {
            $url = $request->url();
            $reference = 'ref_test_'.uniqid();

            if (str_contains($url, '/customer')) {
                return Http::response(['status' => true, 'data' => ['customer_code' => 'CUS_phase3']]);
            }
            if (str_contains($url, '/transaction/initialize')) {
                return Http::response(['status' => true, 'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/test',
                    'access_code' => 'acc_phase3',
                    'reference' => $reference,
                ]]);
            }
            if (str_contains($url, '/transaction/verify/')) {
                $refFromUrl = basename(parse_url($url, PHP_URL_PATH));
                return Http::response(['status' => true, 'data' => [
                    'status' => 'success',
                    'reference' => $refFromUrl,
                    'id' => 'pstk_phase3_tx',
                    'amount' => $plan->amount,
                    'currency' => $plan->currency,
                    'metadata' => [
                        'organization_id' => $org->id,
                        'plan_id' => $plan->id,
                        'paystack_plan_code' => $plan->paystack_plan_code,
                    ],
                    'customer' => ['customer_code' => 'CUS_phase3'],
                    'authorization' => [
                        'authorization_code' => 'AUTH_phase3',
                        'reusable' => true,
                        'channel' => 'card',
                    ],
                ]]);
            }
            if (str_contains($url, '/subscription')) {
                return Http::response(['status' => true, 'data' => [
                    'subscription_code' => 'SUB_phase3',
                    'email_token' => 'tok_phase3',
                ]]);
            }

            return Http::response(['status' => false, 'message' => 'unfaked'], 404);
        });
    }
}
