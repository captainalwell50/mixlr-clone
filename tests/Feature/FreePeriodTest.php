<?php

namespace Tests\Feature;

use App\Enums\OrgRole;
use App\Enums\StreamStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Stream;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\FreePlanExpiredNotification;
use App\Notifications\FreePlanReminderNotification;
use App\Services\FreePeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class FreePeriodTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_free_plan_cannot_go_live(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $org = Organization::query()->create(['name' => 'Old Org', 'slug' => 'expired-org']);
        $org->users()->attach($user->id, ['role' => OrgRole::Owner->value]);
        $stream = Stream::query()->create([
            'organization_id' => $org->id,
            'uuid' => fake()->uuid(),
            'title' => 'Main',
            'status' => StreamStatus::Offline,
        ]);
        $this->grantFreeBroadcast($org, now()->subDay());

        $this->assertFalse($org->fresh()->allowsBroadcast());

        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'studio.session.go-live',
            now()->addHour(),
            ['stream' => $stream],
        );

        $this->actingAs($user)
            ->postJson($url, ['title' => 'Sunday'])
            ->assertStatus(402);
    }

    public function test_cannot_restart_free_after_expiry(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $org = Organization::query()->create([
            'name' => 'Ended',
            'slug' => 'ended-free',
            'created_at' => now()->subDays(40),
        ]);
        $org->users()->attach($user->id, ['role' => OrgRole::Owner->value]);
        $plan = $this->freePlan();
        Subscription::query()->create([
            'organization_id' => $org->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
            'trial_ends_at' => now()->subDay(),
        ]);

        $this->actingAs($user)
            ->post(route('billing.checkout', $plan))
            ->assertRedirect();

        $this->assertFalse($org->fresh()->allowsBroadcast());
        $this->assertTrue($org->fresh()->subscription?->trial_ends_at?->isPast());

        $this->actingAs($user)
            ->post(route('billing.trial'))
            ->assertRedirect(route('billing.plans'));

        $this->assertFalse($org->fresh()->allowsBroadcast());
    }

    public function test_paid_checkout_restores_broadcast(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $org = Organization::query()->create(['name' => 'Paid Org', 'slug' => 'paid-restore']);
        $org->users()->attach($user->id, ['role' => OrgRole::Owner->value]);
        $this->grantFreeBroadcast($org, now()->subDay());

        $paid = Plan::query()->create([
            'name' => 'Starter',
            'slug' => 'starter-test',
            'amount' => 500000,
            'currency' => 'NGN',
            'interval' => 'monthly',
            'limits' => ['live_streaming' => true],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        config(['services.paystack.secret_key' => null]);

        $this->actingAs($user)
            ->post(route('billing.checkout', $paid))
            ->assertRedirect(route('creator.home'));

        $org->refresh();
        $this->assertTrue($org->allowsBroadcast());
        $this->assertNull($org->subscription?->trial_ends_at);
        $this->assertNotNull($org->subscription?->renews_at);
        $this->assertTrue($org->subscription?->renews_at?->isFuture());
        $this->assertFalse($org->needsUpgradeCta());
    }

    public function test_notify_command_sends_reminder_and_expiry_once(): void
    {
        Notification::fake();

        $owner = User::factory()->create(['is_admin' => false]);
        $remindOrg = Organization::query()->create(['name' => 'Soon', 'slug' => 'soon-free']);
        $remindOrg->users()->attach($owner->id, ['role' => OrgRole::Owner->value]);
        $this->grantFreeBroadcast($remindOrg, now()->addDays(5));

        $expiredOwner = User::factory()->create(['is_admin' => false]);
        $expiredOrg = Organization::query()->create(['name' => 'Done', 'slug' => 'expired-free']);
        $expiredOrg->users()->attach($expiredOwner->id, ['role' => OrgRole::Owner->value]);
        $this->grantFreeBroadcast($expiredOrg, now()->subDay());

        $this->artisan('billing:notify-free-period')->assertSuccessful();

        Notification::assertSentTo($owner, FreePlanReminderNotification::class);
        Notification::assertSentTo($expiredOwner, FreePlanExpiredNotification::class);
        $this->assertNotNull($remindOrg->fresh()->subscription?->free_reminder_sent_at);
        $this->assertNotNull($expiredOrg->fresh()->subscription?->free_expired_notified_at);
        $this->assertSame(SubscriptionStatus::Cancelled, $expiredOrg->fresh()->subscription?->status);

        Notification::fake();
        $this->artisan('billing:notify-free-period')->assertSuccessful();
        Notification::assertNothingSent();
    }

    public function test_backfill_stamps_free_clock_from_signup(): void
    {
        $org = Organization::query()->create([
            'name' => 'Legacy',
            'slug' => 'legacy-org',
        ]);
        $org->forceFill(['created_at' => now()->subDays(10)])->save();

        $count = app(FreePeriodService::class)->backfill();
        $this->assertGreaterThan(0, $count);

        $org->refresh();
        $this->assertNotNull($org->subscription?->trial_ends_at);
        $this->assertTrue($org->allowsBroadcast());
        $this->assertEqualsWithDelta(
            $org->created_at->copy()->addDays(30)->timestamp,
            $org->subscription->trial_ends_at->timestamp,
            2,
        );
    }

    public function test_studio_shows_upgrade_for_free_accounts(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $org = Organization::query()->create(['name' => 'Studio Org', 'slug' => 'studio-upgrade']);
        $org->users()->attach($user->id, ['role' => OrgRole::Owner->value]);
        $stream = Stream::query()->create([
            'organization_id' => $org->id,
            'uuid' => fake()->uuid(),
            'title' => 'Main',
            'status' => StreamStatus::Offline,
        ]);
        $this->grantFreeBroadcast($org);

        $this->actingAs($user)
            ->get(route('admin.streams.studio', $stream))
            ->assertOk()
            ->assertSee('Upgrade', false)
            ->assertSee('mixer-hero-plan-name', false)
            ->assertSee('Free', false)
            ->assertSee('DAYS LEFT', false)
            ->assertSee('mixer-hero-upgrade', false)
            ->assertSee(route('billing.plans'), false);

        $this->actingAs($user)
            ->get(route('creator.home'))
            ->assertOk()
            ->assertSee('Upgrade', false);
    }

    public function test_studio_hero_upgrade_appears_within_seven_days(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $org = Organization::query()->create(['name' => 'Soon Org', 'slug' => 'studio-soon']);
        $org->users()->attach($user->id, ['role' => OrgRole::Owner->value]);
        $stream = Stream::query()->create([
            'organization_id' => $org->id,
            'uuid' => fake()->uuid(),
            'title' => 'Main',
            'status' => StreamStatus::Offline,
        ]);
        $this->grantFreeBroadcast($org, now()->addDays(7));

        $this->actingAs($user)
            ->get(route('admin.streams.studio', $stream))
            ->assertOk()
            ->assertSee('mixer-hero-upgrade', false)
            ->assertSee('DAYS LEFT', false);
    }

    public function test_studio_hero_upgrade_appears_when_free_ended(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $org = Organization::query()->create(['name' => 'Ended Org', 'slug' => 'studio-ended']);
        $org->users()->attach($user->id, ['role' => OrgRole::Owner->value]);
        $stream = Stream::query()->create([
            'organization_id' => $org->id,
            'uuid' => fake()->uuid(),
            'title' => 'Main',
            'status' => StreamStatus::Offline,
        ]);
        $this->grantFreeBroadcast($org, now()->subDay());

        $this->actingAs($user)
            ->get(route('admin.streams.studio', $stream))
            ->assertOk()
            ->assertSee('mixer-hero-upgrade', false)
            ->assertSee('mixer-hero-plan-name', false)
            ->assertSee('ENDED', false);
    }

    public function test_studio_hero_shows_auto_renew_for_paid_accounts(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $org = Organization::query()->create(['name' => 'Paid Studio', 'slug' => 'studio-paid']);
        $org->users()->attach($user->id, ['role' => OrgRole::Owner->value]);
        $stream = Stream::query()->create([
            'organization_id' => $org->id,
            'uuid' => fake()->uuid(),
            'title' => 'Main',
            'status' => StreamStatus::Offline,
        ]);
        $starter = Plan::query()->create([
            'name' => 'Starter',
            'slug' => 'starter-hero',
            'amount' => 500000,
            'currency' => 'NGN',
            'interval' => 'monthly',
            'limits' => ['live_streaming' => true],
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $sub = Subscription::query()->create([
            'organization_id' => $org->id,
            'plan_id' => $starter->id,
            'status' => SubscriptionStatus::Active,
            'trial_ends_at' => null,
            'renews_at' => now()->addDays(7),
        ]);

        \App\Models\SubscriptionEntitlement::query()->create([
            'organization_id' => $org->id,
            'subscription_id' => $sub->id,
            'plan_id' => $starter->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(7),
            'granted_at' => now(),
            'source' => \App\Models\SubscriptionEntitlement::SOURCE_INVOICE,
        ]);

        $this->actingAs($user)
            ->get(route('admin.streams.studio', $stream))
            ->assertOk()
            ->assertDontSee('AUTO RENEWS IN', false)
            ->assertDontSee('mixer-hero-renew-label', false)
            ->assertDontSee('DAYS LEFT', false)
            ->assertDontSee('>Upgrade</a>', false);
    }

    public function test_creator_home_api_includes_billing_upgrade_fields(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $org = Organization::query()->create(['name' => 'Api Org', 'slug' => 'api-upgrade']);
        $org->users()->attach($user->id, ['role' => OrgRole::Owner->value]);
        Stream::query()->create([
            'organization_id' => $org->id,
            'uuid' => fake()->uuid(),
            'title' => 'Main',
            'status' => StreamStatus::Offline,
        ]);
        $this->grantFreeBroadcast($org);

        \Laravel\Sanctum\Sanctum::actingAs($user);

        $this->getJson('/api/v1/creator/home')
            ->assertOk()
            ->assertJsonPath('needs_upgrade', true)
            ->assertJsonPath('billing_url', route('billing.plans'))
            ->assertJsonPath('can_broadcast', true);
    }

    private function freePlan(): Plan
    {
        return Plan::query()->firstOrCreate(
            ['slug' => 'free'],
            [
                'name' => 'Free',
                'amount' => 0,
                'currency' => 'NGN',
                'interval' => 'monthly',
                'is_active' => true,
                'sort_order' => 0,
            ],
        );
    }
}
