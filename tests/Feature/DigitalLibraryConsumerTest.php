<?php

namespace Tests\Feature;

use App\Enums\DigitalLibrarySellerStatus;
use App\Enums\DigitalLibrarySeriesStatus;
use App\Enums\OrgRole;
use App\Models\DigitalLibraryCategory;
use App\Models\DigitalLibraryEntitlement;
use App\Models\DigitalLibraryItem;
use App\Models\DigitalLibrarySeller;
use App\Models\DigitalLibrarySeries;
use App\Models\DigitalLibraryTeacher;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DigitalLibraryConsumerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
    }

    public function test_discover_displays_published_series_and_verified_creators(): void
    {
        $owner = User::factory()->create();
        $org = Organization::query()->create(['name' => 'Studio Org', 'slug' => 'studio-org', 'is_public' => true]);
        $org->users()->attach($owner->id, ['role' => OrgRole::Owner->value]);

        $seller = DigitalLibrarySeller::query()->create([
            'organization_id' => $org->id,
            'status' => DigitalLibrarySellerStatus::Approved,
            'approved_at' => now(),
        ]);

        $teacher = DigitalLibraryTeacher::query()->create([
            'seller_id' => $seller->id,
            'organization_id' => $org->id,
            'display_name' => 'Sarah Jenkins',
            'slug' => 'sarah-jenkins',
            'public_handle' => 'sarahjenkins',
            'ministry_name' => 'Sound Design & Mix',
            'status' => 'active',
            'verified_at' => now(),
            'verified_by' => $owner->id,
        ]);

        $category = DigitalLibraryCategory::query()->firstOrCreate(
            ['slug' => 'audio-craft'],
            ['name' => 'Audio Craft', 'enabled' => true, 'display_order' => 1]
        );

        $published = DigitalLibrarySeries::query()->create([
            'organization_id' => $org->id,
            'seller_id' => $seller->id,
            'teacher_id' => $teacher->id,
            'category_id' => $category->id,
            'title' => 'Broadcast Mastering',
            'slug' => 'broadcast-mastering',
            'description' => 'Advanced mixing masterclass',
            'price_minor' => 15000,
            'currency' => 'NGN',
            'status' => DigitalLibrarySeriesStatus::Published,
            'sales_enabled' => true,
            'published_at' => now(),
            'position' => 1,
        ]);

        DigitalLibraryItem::query()->create([
            'series_id' => $published->id,
            'title' => 'Gain Staging Basics',
            'position' => 1,
            'duration_seconds' => 1800,
            'media_kind' => 'audio',
            'source_type' => 'upload',
            'status' => 'ready',
        ]);

        $draft = DigitalLibrarySeries::query()->create([
            'organization_id' => $org->id,
            'seller_id' => $seller->id,
            'teacher_id' => $teacher->id,
            'category_id' => $category->id,
            'title' => 'Hidden Draft Series',
            'slug' => 'hidden-draft-series',
            'description' => 'Unpublished masterclass',
            'price_minor' => 10000,
            'currency' => 'NGN',
            'status' => DigitalLibrarySeriesStatus::Draft,
            'sales_enabled' => false,
            'position' => 2,
        ]);

        $this->get(route('digital-library.home'))
            ->assertOk()
            ->assertSee('Sarah Jenkins', false)
            ->assertSee('/@sarahjenkins', false)
            ->assertSee('Broadcast Mastering', false)
            ->assertSee('Series Details &amp; Preview', false)
            ->assertDontSee('Hidden Draft Series', false);
    }

    public function test_my_library_displays_empty_state_with_exploration_links(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('my-library'))
            ->assertOk()
            ->assertSee('Your library is still quiet.', false)
            ->assertSee('Discover Live Broadcasts', false)
            ->assertSee('Browse Podcasts', false)
            ->assertSee('Explore Digital Library', false)
            ->assertSee(route('discover'), false)
            ->assertSee(route('archive.index'), false)
            ->assertSee(route('digital-library.home'), false)
            ->assertDontSee('Recommended For You', false);
    }

    public function test_my_library_displays_purchased_series_for_entitled_user(): void
    {
        $buyer = User::factory()->create();
        $owner = User::factory()->create();
        $org = Organization::query()->create(['name' => 'Edu Org', 'slug' => 'edu-org', 'is_public' => true]);
        $org->users()->attach($owner->id, ['role' => OrgRole::Owner->value]);

        $seller = DigitalLibrarySeller::query()->create([
            'organization_id' => $org->id,
            'status' => DigitalLibrarySellerStatus::Approved,
            'approved_at' => now(),
        ]);

        $teacher = DigitalLibraryTeacher::query()->create([
            'seller_id' => $seller->id,
            'organization_id' => $org->id,
            'display_name' => 'Dr. Arinze Okoye',
            'slug' => 'dr-arinze',
            'public_handle' => 'drarinze',
            'status' => 'active',
            'verified_at' => now(),
        ]);

        $category = DigitalLibraryCategory::query()->firstOrCreate(
            ['slug' => 'leadership'],
            ['name' => 'Leadership', 'enabled' => true, 'display_order' => 1]
        );

        $series = DigitalLibrarySeries::query()->create([
            'organization_id' => $org->id,
            'seller_id' => $seller->id,
            'teacher_id' => $teacher->id,
            'category_id' => $category->id,
            'title' => 'Leadership Excellence',
            'slug' => 'leadership-excellence',
            'description' => 'Enduring principles',
            'price_minor' => 20000,
            'currency' => 'NGN',
            'status' => DigitalLibrarySeriesStatus::Published,
            'sales_enabled' => true,
            'published_at' => now(),
            'position' => 1,
        ]);

        DigitalLibraryItem::query()->create([
            'series_id' => $series->id,
            'title' => 'Module 1',
            'position' => 1,
            'media_kind' => 'audio',
            'source_type' => 'upload',
            'status' => 'ready',
        ]);

        DigitalLibraryEntitlement::query()->create([
            'user_id' => $buyer->id,
            'series_id' => $series->id,
            'status' => DigitalLibraryEntitlement::STATUS_ACTIVE,
            'granted_at' => now(),
        ]);

        $this->actingAs($buyer)
            ->get(route('my-library'))
            ->assertOk()
            ->assertSee('Leadership Excellence', false)
            ->assertSee('Dr. Arinze Okoye', false)
            ->assertSee('Active Entitlement', false)
            ->assertDontSee('Your library is still quiet.', false);
    }
}
