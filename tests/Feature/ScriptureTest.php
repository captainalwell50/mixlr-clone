<?php

namespace Tests\Feature;

use App\Enums\CreatorType;
use App\Enums\EventStatus;
use App\Enums\OrgRole;
use App\Models\DisplaySong;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Stream;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ScriptureTest extends TestCase
{
    use RefreshDatabase;

    public function test_church_can_set_and_poll_scripture(): void
    {
        [$user, $stream] = $this->churchStream();

        Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday',
            'status' => EventStatus::Live,
        ]);

        $store = URL::temporarySignedRoute('studio.scripture.store', now()->addHour(), ['stream' => $stream]);

        $response = $this->actingAs($user)
            ->postJson($store, ['ref' => 'John 3:16'])
            ->assertOk()
            ->assertJsonPath('scripture.ref', 'John 3:16')
            ->assertJsonPath('scripture.version', 'KJV');

        $this->assertStringContainsString(
            'God so loved the world',
            (string) data_get($response->json(), 'scripture.text'),
        );

        $this->getJson(route('scripture.show', $stream))
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('live_board', 'scripture')
            ->assertJsonPath('scripture.ref', 'John 3:16')
            ->assertJsonPath('scripture.version', 'KJV')
            ->assertJsonPath('song', null);
    }

    public function test_scripture_cue_overrides_live_song(): void
    {
        [$user, $stream] = $this->churchStream();
        $song = DisplaySong::query()->create([
            'organization_id' => $stream->organization_id,
            'title' => 'Amazing Grace',
            'slides' => ['Amazing grace, how sweet the sound'],
        ]);
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday',
            'status' => EventStatus::Live,
            'song_id' => $song->id,
            'song_title' => 'Amazing Grace',
            'song_text' => 'Amazing grace, how sweet the sound',
            'song_slide_index' => 0,
            'song_slide_count' => 1,
            'song_updated_at' => now()->subMinute(),
        ]);

        $store = URL::temporarySignedRoute('studio.scripture.store', now()->addHour(), ['stream' => $stream]);

        $this->actingAs($user)
            ->postJson($store, ['ref' => 'John 3:16'])
            ->assertOk()
            ->assertJsonPath('live_board', 'scripture')
            ->assertJsonPath('scripture.ref', 'John 3:16')
            ->assertJsonPath('song', null);

        $event->refresh();
        $this->assertSame('scripture', $event->liveBoardMode());
        $this->assertNull($event->song_title);
        $this->assertNull($event->song_text);

        $this->getJson(route('scripture.show', $stream))
            ->assertOk()
            ->assertJsonPath('live_board', 'scripture')
            ->assertJsonPath('scripture.ref', 'John 3:16')
            ->assertJsonPath('song', null);
    }

    public function test_clear_scripture_does_not_restore_stale_song(): void
    {
        [$user, $stream] = $this->churchStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday',
            'status' => EventStatus::Live,
            'scripture_ref' => 'John 3:16',
            'scripture_text' => 'For God so loved the world…',
            'scripture_updated_at' => now(),
            'song_title' => 'Amazing Grace',
            'song_text' => 'Amazing grace, how sweet the sound',
            'song_updated_at' => now()->subMinute(),
        ]);

        $destroy = URL::temporarySignedRoute('studio.scripture.destroy', now()->addHour(), ['stream' => $stream]);
        $this->actingAs($user)->deleteJson($destroy)->assertOk()->assertJsonPath('live_board', null);

        $event->refresh();
        $this->assertNull($event->scripture_ref);
        $this->assertNull($event->song_title);

        $this->getJson(route('scripture.show', $stream))
            ->assertOk()
            ->assertJsonPath('live_board', null)
            ->assertJsonPath('scripture', null)
            ->assertJsonPath('song', null);
    }

    public function test_listen_poll_uses_newer_scripture_when_both_cues_exist(): void
    {
        [, $stream] = $this->churchStream();
        Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday',
            'status' => EventStatus::Live,
            'scripture_ref' => 'John 10:30',
            'scripture_text' => 'I and my Father are one.',
            'scripture_updated_at' => now(),
            'song_title' => 'Amazing Grace',
            'song_text' => 'Amazing grace, how sweet the sound',
            'song_updated_at' => now()->subMinute(),
        ]);

        $this->getJson(route('scripture.show', $stream))
            ->assertOk()
            ->assertJsonPath('live_board', 'scripture')
            ->assertJsonPath('scripture.ref', 'John 10:30')
            ->assertJsonPath('song', null);
    }

    public function test_radio_org_cannot_set_scripture(): void
    {
        [$user, $stream] = $this->radioStream();
        $store = URL::temporarySignedRoute('studio.scripture.store', now()->addHour(), ['stream' => $stream]);

        $this->actingAs($user)
            ->postJson($store, ['ref' => 'John 3:16'])
            ->assertForbidden();
    }

    public function test_invalid_ref_returns_422(): void
    {
        [$user, $stream] = $this->churchStream();
        $store = URL::temporarySignedRoute('studio.scripture.store', now()->addHour(), ['stream' => $stream]);

        $this->actingAs($user)
            ->postJson($store, ['ref' => 'NotABook 1:1'])
            ->assertStatus(422);
    }

    public function test_clear_scripture(): void
    {
        [$user, $stream] = $this->churchStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday',
            'status' => EventStatus::Live,
            'scripture_ref' => 'John 3:16',
            'scripture_text' => 'For God so loved the world…',
            'scripture_updated_at' => now(),
        ]);

        $destroy = URL::temporarySignedRoute('studio.scripture.destroy', now()->addHour(), ['stream' => $stream]);

        $this->actingAs($user)->deleteJson($destroy)->assertOk();

        $event->refresh();
        $this->assertNull($event->scripture_ref);
        $this->assertNull($event->scripture_text);
    }

    public function test_event_listen_page_includes_scripture_poll_for_church(): void
    {
        [, $stream] = $this->churchStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday',
            'status' => EventStatus::Live,
        ]);

        $event->forceFill([
            'scripture_ref' => 'John 10:30',
            'scripture_text' => 'I and my Father are one.',
            'scripture_updated_at' => now(),
        ])->save();

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('data-scripture-url', false)
            ->assertSee('scripture-slide', false)
            ->assertSee('scripture-body', false)
            ->assertSee('scripture-board-name', false)
            ->assertSee('Scripture Board', false)
            ->assertSee('scripture-version', false)
            ->assertSee('(KJV)', false)
            ->assertSee('live-scripture-overlay', false)
            ->assertSee('is-visible', false)
            ->assertSee('John 10:30', false)
            ->assertSee('I and my Father are one.', false);
    }

    public function test_event_listen_page_hides_scripture_overlay_when_not_active(): void
    {
        [, $stream] = $this->churchStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday Service',
            'status' => EventStatus::Live,
            'scripture_ref' => null,
            'scripture_text' => null,
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('data-scripture-url', false)
            ->assertSee('id="live-scripture-overlay"', false)
            ->assertSee('hidden', false)
            ->assertDontSee('is-visible');
    }

    public function test_event_listen_page_excludes_scripture_overlay_for_non_church_channel(): void
    {
        [, $stream] = $this->radioStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Radio Evening Show',
            'status' => EventStatus::Live,
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertDontSee('data-scripture-url')
            ->assertDontSee('live-scripture-overlay')
            ->assertDontSee('live-scripture-card');
    }

    public function test_sanctum_api_scripture_for_desktop_studio(): void
    {
        [$user, $stream] = $this->churchStream();
        $token = $user->createToken('soundmix-studio-desktop')->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/v1/streams/{$stream->uuid}/scripture", ['ref' => 'Psalm 23:1'])
            ->assertOk()
            ->assertJsonPath('scripture.ref', 'Psalms 23:1');

        $this->withToken($token)
            ->getJson("/api/v1/streams/{$stream->uuid}/scripture")
            ->assertOk()
            ->assertJsonPath('scripture.ref', 'Psalms 23:1');
    }

    public function test_church_event_with_no_active_cue_shows_no_scripture_overlay(): void
    {
        [, $stream] = $this->churchStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday Service',
            'status' => EventStatus::Live,
            'scripture_ref' => null,
            'scripture_text' => null,
            'scripture_updated_at' => null,
        ]);

        $this->assertFalse($event->isScriptureCueActive());

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('id="live-scripture-overlay"', false)
            ->assertSee('hidden', false)
            ->assertDontSee('live-scripture-overlay portal-reference-scripture is-visible', false)
            ->assertSee('id="accordion-item-scripture"', false);
    }

    public function test_church_event_with_active_cue_shows_overlay(): void
    {
        [, $stream] = $this->churchStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday Service',
            'status' => EventStatus::Live,
            'scripture_ref' => 'Philippians 4:6–7',
            'scripture_text' => 'Be careful for nothing; but in every thing by prayer and supplication…',
            'scripture_updated_at' => now(),
        ]);

        $this->assertTrue($event->isScriptureCueActive());

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('live-scripture-overlay portal-reference-scripture is-visible', false)
            ->assertSee('Philippians 4:6–7', false)
            ->assertSee('Be careful for nothing', false)
            ->assertDontSee('id="live-scripture-overlay" class="live-scripture-overlay portal-reference-scripture" hidden', false);
    }

    public function test_church_event_after_cue_cleared_removes_overlay(): void
    {
        [$user, $stream] = $this->churchStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday Service',
            'status' => EventStatus::Live,
            'scripture_ref' => 'Philippians 4:6–7',
            'scripture_text' => 'Be careful for nothing…',
            'scripture_updated_at' => now(),
        ]);

        $destroy = URL::temporarySignedRoute('studio.scripture.destroy', now()->addHour(), ['stream' => $stream]);
        $this->actingAs($user)
            ->deleteJson($destroy)
            ->assertOk()
            ->assertJsonPath('live_board', null)
            ->assertJsonPath('scripture', null);

        $event->refresh();
        $this->assertFalse($event->isScriptureCueActive());
        $this->assertNull($event->scripture_ref);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertDontSee('live-scripture-overlay portal-reference-scripture is-visible', false)
            ->assertDontSee('Philippians 4:6–7')
            ->assertSee('id="live-scripture-overlay"', false)
            ->assertSee('hidden', false);

        $this->getJson(route('scripture.show', $stream))
            ->assertOk()
            ->assertJsonPath('live_board', null)
            ->assertJsonPath('scripture', null);
    }

    public function test_non_church_event_with_scripture_data_shows_no_overlay(): void
    {
        [, $stream] = $this->radioStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Metro Sound FM Live',
            'status' => EventStatus::Live,
            'scripture_ref' => 'John 3:16',
            'scripture_text' => 'For God so loved the world…',
            'scripture_updated_at' => now(),
        ]);

        $this->assertFalse($event->isScriptureCueActive());

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertDontSee('live-scripture-overlay')
            ->assertDontSee('live-scripture-card')
            ->assertDontSee('data-scripture-url')
            ->assertDontSee('accordion-item-scripture')
            ->assertDontSee('Scripture Board')
            ->assertDontSee('John 3:16');
    }

    public function test_stale_scripture_record_does_not_render_if_not_active(): void
    {
        [, $stream] = $this->churchStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday Service',
            'status' => EventStatus::Live,
            'scripture_ref' => 'Romans 8:28',
            'scripture_text' => 'And we know that all things work together for good to them that love God…',
            'scripture_updated_at' => now()->subMinutes(45), // 45m ago > 30m TTL
        ]);

        $this->assertFalse($event->isScriptureCueActive());
        $this->assertNull($event->liveBoardMode());

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertDontSee('live-scripture-overlay portal-reference-scripture is-visible', false)
            ->assertDontSee('Romans 8:28')
            ->assertSee('id="live-scripture-overlay"', false)
            ->assertSee('hidden', false);

        $this->getJson(route('scripture.show', $stream))
            ->assertOk()
            ->assertJsonPath('live_board', null)
            ->assertJsonPath('scripture', null);
    }

    public function test_refresh_after_clear_does_not_restore_stale_overlay(): void
    {
        [$user, $stream] = $this->churchStream();
        $event = Event::query()->create([
            'organization_id' => $stream->organization_id,
            'stream_id' => $stream->id,
            'title' => 'Sunday Service',
            'status' => EventStatus::Live,
            'scripture_ref' => 'Philippians 4:6–7',
            'scripture_text' => 'Be careful for nothing…',
            'scripture_updated_at' => now(),
        ]);

        // First verification: overlay is active
        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Philippians 4:6–7', false);

        // Broadcaster clears cue
        $destroy = URL::temporarySignedRoute('studio.scripture.destroy', now()->addHour(), ['stream' => $stream]);
        $this->actingAs($user)->deleteJson($destroy)->assertOk();

        // Fresh page load (simulating browser reload / new visitor)
        $this->get(route('events.show', $event->fresh()))
            ->assertOk()
            ->assertDontSee('live-scripture-overlay portal-reference-scripture is-visible', false)
            ->assertDontSee('Philippians 4:6–7')
            ->assertSee('id="live-scripture-overlay"', false)
            ->assertSee('hidden', false);
    }

    /** @return array{0: User, 1: Stream} */
    private function churchStream(): array
    {
        return $this->streamWithType(CreatorType::Church);
    }

    /** @return array{0: User, 1: Stream} */
    private function radioStream(): array
    {
        return $this->streamWithType(CreatorType::Radio);
    }

    /** @return array{0: User, 1: Stream} */
    private function streamWithType(CreatorType $type): array
    {
        $user = User::factory()->create();
        $org = Organization::query()->create([
            'name' => 'Channel',
            'slug' => 'channel-'.uniqid(),
            'creator_type' => $type,
        ]);
        $org->users()->attach($user->id, ['role' => OrgRole::Owner->value]);
        $stream = Stream::query()->create([
            'organization_id' => $org->id,
            'uuid' => fake()->uuid(),
            'title' => 'Main',
        ]);

        return [$user, $stream];
    }
}
