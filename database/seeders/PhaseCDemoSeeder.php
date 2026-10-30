<?php

namespace Database\Seeders;

use App\Enums\CreatorType;
use App\Enums\DigitalLibraryMediaKind;
use App\Enums\DigitalLibrarySellerStatus;
use App\Enums\DigitalLibrarySeriesStatus;
use App\Enums\DigitalLibrarySourceType;
use App\Enums\DigitalLibraryTeacherStatus;
use App\Enums\EventAccess;
use App\Enums\EventStatus;
use App\Enums\OrgRole;
use App\Models\DigitalLibraryCategory;
use App\Models\DigitalLibraryItem;
use App\Models\DigitalLibrarySeller;
use App\Models\DigitalLibrarySeries;
use App\Models\DigitalLibraryTeacher;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Recording;
use App\Models\Stream;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PhaseCDemoSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Create / Get Consumer User for My Library Empty State QA
        $consumer = User::query()->firstOrCreate(
            ['email' => 'listener@soundmix.test'],
            [
                'name' => 'Amara Kalu',
                'password' => Hash::make('secret123'),
                'is_admin' => false,
            ]
        );

        $admin = User::query()->first() ?? User::query()->create([
            'email' => 'admin@soundmix.test',
            'name' => 'SoundMix Admin',
            'password' => Hash::make('secret123'),
            'is_admin' => true,
        ]);

        // 2. Organizations & Channels
        $radioOrg = Organization::query()->firstOrCreate(
            ['slug' => 'metro-radio'],
            [
                'name' => 'Metro Radio 98.5',
                'tagline' => 'Evening Afrobeat Countdown, Traffic & News',
                'creator_type' => CreatorType::Radio,
                'city' => 'Lagos',
                'country_code' => 'NG',
                'is_public' => true,
            ]
        );

        $musicOrg = Organization::query()->firstOrCreate(
            ['slug' => 'blue-note-studio'],
            [
                'name' => 'Blue Note Studio',
                'tagline' => 'Late night jazz quartet sessions and acoustic showcases',
                'creator_type' => CreatorType::EventOrganizer,
                'city' => 'Cape Town',
                'country_code' => 'ZA',
                'is_public' => true,
            ]
        );

        $comedyOrg = Organization::query()->firstOrCreate(
            ['slug' => 'standup-africa'],
            [
                'name' => 'Standup Africa Network',
                'tagline' => 'Unfiltered comedy sets, crowd work & riffs',
                'creator_type' => CreatorType::EventOrganizer,
                'city' => 'Nairobi',
                'country_code' => 'KE',
                'is_public' => true,
            ]
        );

        $churchOrg = Organization::query()->firstOrCreate(
            ['slug' => 'hope-church'],
            [
                'name' => 'Hope Global Church',
                'tagline' => 'Midweek Word, worship and communion broadcasts',
                'creator_type' => CreatorType::Church,
                'city' => 'London',
                'country_code' => 'GB',
                'is_public' => true,
            ]
        );

        $venturesOrg = Organization::query()->firstOrCreate(
            ['slug' => 'ventures-studio'],
            [
                'name' => 'Ventures Studio',
                'tagline' => 'The Founders Journal: Tech, capital & growth across Africa',
                'creator_type' => CreatorType::Radio,
                'city' => 'Nairobi',
                'country_code' => 'KE',
                'is_public' => true,
            ]
        );

        $ambientOrg = Organization::query()->firstOrCreate(
            ['slug' => 'ambient-collective'],
            [
                'name' => 'Ambient Collective',
                'tagline' => 'Soundscapes After Dark: Binaural audio & modular synths',
                'creator_type' => CreatorType::EventOrganizer,
                'city' => 'Cape Town',
                'country_code' => 'ZA',
                'is_public' => true,
            ]
        );

        $leadershipOrg = Organization::query()->firstOrCreate(
            ['slug' => 'leadership-institute'],
            [
                'name' => 'Leadership Institute',
                'tagline' => 'Wisdom for Leadership: Governance, integrity & mastery',
                'creator_type' => CreatorType::Radio,
                'city' => 'Accra',
                'country_code' => 'GH',
                'is_public' => true,
            ]
        );

        // 3. Streams for Organizations
        foreach ([$radioOrg, $musicOrg, $comedyOrg, $churchOrg, $venturesOrg, $ambientOrg, $leadershipOrg] as $org) {
            $stream = Stream::query()->firstOrCreate(
                ['organization_id' => $org->id],
                [
                    'uuid' => (string) Str::uuid(),
                    'title' => $org->name.' Main Stream',
                ]
            );
        }

        // 4. Live Events
        Event::query()->updateOrCreate(
            ['title' => 'Metro Drive FM: Evening Afrobeat Countdown & Traffic'],
            [
                'organization_id' => $radioOrg->id,
                'uuid' => (string) Str::uuid(),
                'status' => EventStatus::Live,
                'access' => EventAccess::Public,
                'started_at' => now()->subMinutes(45),
                'show_listener_count' => true,
                'chat_enabled' => false,
            ]
        );

        Event::query()->updateOrCreate(
            ['title' => 'Late Night Quartet Sessions Vol. 4 (Live from The Loft)'],
            [
                'organization_id' => $musicOrg->id,
                'uuid' => (string) Str::uuid(),
                'status' => EventStatus::Live,
                'access' => EventAccess::Public,
                'started_at' => now()->subMinutes(30),
                'show_listener_count' => true,
                'chat_enabled' => false,
            ]
        );

        Event::query()->updateOrCreate(
            ['title' => 'The Laugh Lab: Open Mic Unfiltered Live'],
            [
                'organization_id' => $comedyOrg->id,
                'uuid' => (string) Str::uuid(),
                'status' => EventStatus::Live,
                'access' => EventAccess::Public,
                'started_at' => now()->subMinutes(15),
                'show_listener_count' => true,
                'chat_enabled' => true,
            ]
        );

        Event::query()->updateOrCreate(
            ['title' => 'Midweek Communion & Word: Walking in Authority'],
            [
                'organization_id' => $churchOrg->id,
                'uuid' => (string) Str::uuid(),
                'status' => EventStatus::Live,
                'access' => EventAccess::Public,
                'started_at' => now()->subMinutes(50),
                'show_listener_count' => true,
                'chat_enabled' => false,
                'scripture_ref' => 'Ephesians 6:10-18',
                'scripture_text' => 'Finally, my brethren, be strong in the Lord, and in the power of his might.',
                'scripture_updated_at' => now()->subMinutes(5),
            ]
        );

        // 5. Upcoming Broadcasts
        Event::query()->updateOrCreate(
            ['title' => 'Tech Horizons Africa 2026: AI Keynote & Panel'],
            [
                'organization_id' => $venturesOrg->id,
                'uuid' => (string) Str::uuid(),
                'status' => EventStatus::Scheduled,
                'access' => EventAccess::Public,
                'scheduled_at' => now()->addDay()->setTime(9, 30),
            ]
        );

        Event::query()->updateOrCreate(
            ['title' => 'The Acoustic Sanctuary: Live Unplugged Showcase'],
            [
                'organization_id' => $musicOrg->id,
                'uuid' => (string) Str::uuid(),
                'status' => EventStatus::Scheduled,
                'access' => EventAccess::Public,
                'scheduled_at' => now()->addDay()->setTime(18, 0),
            ]
        );

        Event::query()->updateOrCreate(
            ['title' => 'Sunday Morning Continental Choral & Matins'],
            [
                'organization_id' => $churchOrg->id,
                'uuid' => (string) Str::uuid(),
                'status' => EventStatus::Scheduled,
                'access' => EventAccess::Public,
                'scheduled_at' => now()->next('Sunday')->setTime(8, 0),
            ]
        );

        Event::query()->updateOrCreate(
            ['title' => 'The Late Night Football Breakdown: Derby Post-Match'],
            [
                'organization_id' => $radioOrg->id,
                'uuid' => (string) Str::uuid(),
                'status' => EventStatus::Scheduled,
                'access' => EventAccess::Public,
                'scheduled_at' => now()->next('Saturday')->setTime(21, 0),
            ]
        );

        // 6. Recordings & Episodes
        $venturesStream = Stream::query()->where('organization_id', $venturesOrg->id)->first();
        Recording::query()->firstOrCreate(
            ['title' => 'How Independent Audio Platforms Navigate Algorithmic Gatekeepers'],
            [
                'stream_id' => $venturesStream->id,
                'relative_path' => 'recordings/founders-38.mp3',
                'duration_raw' => '2640',
                'size_bytes' => 45000000,
                'completed_at' => now()->subDays(2),
                'is_public' => true,
                'source' => Recording::SOURCE_ASSEMBLED,
            ]
        );

        $ambientStream = Stream::query()->where('organization_id', $ambientOrg->id)->first();
        Recording::query()->firstOrCreate(
            ['title' => 'Polyphonic Reverberation & Midnight Analog Drift'],
            [
                'stream_id' => $ambientStream->id,
                'relative_path' => 'recordings/ambient-19.mp3',
                'duration_raw' => '3720',
                'size_bytes' => 62000000,
                'completed_at' => now()->subDays(4),
                'is_public' => true,
                'source' => Recording::SOURCE_STUDIO,
            ]
        );

        $leadStream = Stream::query()->where('organization_id', $leadershipOrg->id)->first();
        Recording::query()->firstOrCreate(
            ['title' => 'The Architect\'s Mindset: Principles of Enduring Institutions'],
            [
                'stream_id' => $leadStream->id,
                'relative_path' => 'recordings/wisdom-42.mp3',
                'duration_raw' => '2280',
                'size_bytes' => 38000000,
                'completed_at' => now()->subDays(6),
                'is_public' => true,
                'source' => Recording::SOURCE_ASSEMBLED,
            ]
        );

        $radioStream = Stream::query()->where('organization_id', $radioOrg->id)->first();
        Recording::query()->firstOrCreate(
            ['title' => 'Morning Rush: The Global Energy Transition & Urban Mobility'],
            [
                'stream_id' => $radioStream->id,
                'relative_path' => 'recordings/metro-rush.mp3',
                'duration_raw' => '4440',
                'size_bytes' => 74000000,
                'completed_at' => now()->subDays(1),
                'is_public' => true,
                'source' => Recording::SOURCE_MEDIAMTX,
            ]
        );

        $churchStream = Stream::query()->where('organization_id', $churchOrg->id)->first();
        Recording::query()->firstOrCreate(
            ['title' => 'Sunday Evening Choral Celebration & Benediction'],
            [
                'stream_id' => $churchStream->id,
                'relative_path' => 'recordings/hope-sunday.mp3',
                'duration_raw' => '3130',
                'size_bytes' => 52000000,
                'completed_at' => now()->subDays(3),
                'is_public' => true,
                'source' => Recording::SOURCE_ASSEMBLED,
                'trim_start_seconds' => 120,
            ]
        );

        // 7. Digital Library: Categories, Sellers, Teachers & Series
        $catAudio = DigitalLibraryCategory::query()->firstOrCreate(
            ['slug' => 'audio-craft'],
            ['name' => 'Audio Craft', 'enabled' => true, 'display_order' => 1]
        );
        $catLead = DigitalLibraryCategory::query()->firstOrCreate(
            ['slug' => 'leadership'],
            ['name' => 'Leadership', 'enabled' => true, 'display_order' => 2]
        );
        $catPod = DigitalLibraryCategory::query()->firstOrCreate(
            ['slug' => 'podcasting'],
            ['name' => 'Podcasting', 'enabled' => true, 'display_order' => 3]
        );
        $catFaith = DigitalLibraryCategory::query()->firstOrCreate(
            ['slug' => 'faith-theology'],
            ['name' => 'Faith & Theology', 'enabled' => true, 'display_order' => 4]
        );

        $seller = DigitalLibrarySeller::query()->firstOrCreate(
            ['organization_id' => $musicOrg->id],
            [
                'status' => DigitalLibrarySellerStatus::Approved,
                'approved_at' => now(),
            ]
        );

        // Teacher 1: Sarah Jenkins
        $t1 = DigitalLibraryTeacher::query()->firstOrCreate(
            ['public_handle' => 'sarahjenkins'],
            [
                'seller_id' => $seller->id,
                'organization_id' => $musicOrg->id,
                'display_name' => 'Sarah Jenkins',
                'slug' => 'sarah-jenkins',
                'ministry_name' => 'Sound Design & Mix',
                'status' => DigitalLibraryTeacherStatus::Active,
                'verified_at' => now(),
            ]
        );

        // Teacher 2: Dr. Arinze Okoye
        $t2 = DigitalLibraryTeacher::query()->firstOrCreate(
            ['public_handle' => 'drarinze'],
            [
                'seller_id' => $seller->id,
                'organization_id' => $leadershipOrg->id,
                'display_name' => 'Dr. Arinze Okoye',
                'slug' => 'dr-arinze-okoye',
                'ministry_name' => 'Leadership Institute',
                'status' => DigitalLibraryTeacherStatus::Active,
                'verified_at' => now(),
            ]
        );

        // Teacher 3: Marcus Vance
        $t3 = DigitalLibraryTeacher::query()->firstOrCreate(
            ['public_handle' => 'marcusvance'],
            [
                'seller_id' => $seller->id,
                'organization_id' => $venturesOrg->id,
                'display_name' => 'Marcus Vance',
                'slug' => 'marcus-vance',
                'ministry_name' => 'Narrative Audio',
                'status' => DigitalLibraryTeacherStatus::Active,
                'verified_at' => now(),
            ]
        );

        // Teacher 4: Bishop Nathan Daniels
        $t4 = DigitalLibraryTeacher::query()->firstOrCreate(
            ['public_handle' => 'bishopdaniels'],
            [
                'seller_id' => $seller->id,
                'organization_id' => $churchOrg->id,
                'display_name' => 'Bishop Nathan Daniels',
                'slug' => 'bishop-nathan-daniels',
                'ministry_name' => 'Kingdom Studies',
                'status' => DigitalLibraryTeacherStatus::Active,
                'verified_at' => now(),
            ]
        );

        // Series 1
        $s1 = DigitalLibrarySeries::query()->firstOrCreate(
            ['slug' => 'broadcast-audio-mastering'],
            [
                'organization_id' => $musicOrg->id,
                'seller_id' => $seller->id,
                'teacher_id' => $t1->id,
                'category_id' => $catAudio->id,
                'title' => 'Advanced Broadcast Audio & Low-Latency Mastering',
                'description' => 'Gain staging, WebRTC compression curves, real-time EQ filtering, and acoustic containment for multi-microphone studios.',
                'price_minor' => 15000,
                'currency' => 'NGN',
                'status' => DigitalLibrarySeriesStatus::Published,
                'sales_enabled' => true,
                'published_at' => now()->subDays(10),
                'position' => 1,
            ]
        );
        for ($i = 1; $i <= 6; $i++) {
            DigitalLibraryItem::query()->firstOrCreate(
                ['series_id' => $s1->id, 'position' => $i],
                [
                    'title' => 'Session '.$i.': Audio Engineering Module',
                    'duration_seconds' => 1950,
                    'media_kind' => DigitalLibraryMediaKind::Audio,
                    'source_type' => DigitalLibrarySourceType::Upload,
                    'status' => 'ready',
                ]
            );
        }

        // Series 2
        $s2 = DigitalLibrarySeries::query()->firstOrCreate(
            ['slug' => 'institutional-governance'],
            [
                'organization_id' => $leadershipOrg->id,
                'seller_id' => $seller->id,
                'teacher_id' => $t2->id,
                'category_id' => $catLead->id,
                'title' => 'The Principles of Enduring Institutional Governance',
                'description' => 'Structural integrity in leadership, navigating transition periods, and building resilient teams across complex ecosystems.',
                'price_minor' => 25000,
                'currency' => 'NGN',
                'status' => DigitalLibrarySeriesStatus::Published,
                'sales_enabled' => true,
                'published_at' => now()->subDays(12),
                'position' => 2,
            ]
        );
        for ($i = 1; $i <= 8; $i++) {
            DigitalLibraryItem::query()->firstOrCreate(
                ['series_id' => $s2->id, 'position' => $i],
                [
                    'title' => 'Session '.$i.': Executive Governance Mastery',
                    'duration_seconds' => 2100,
                    'media_kind' => DigitalLibraryMediaKind::Audio,
                    'source_type' => DigitalLibrarySourceType::Upload,
                    'status' => 'ready',
                ]
            );
        }
    }
}
