@extends('layouts.app')

@section('title', 'Discover · '.config('app.name', 'Sound Mix Live'))
@section('main_class', 'console mx-auto w-full max-w-7xl px-4 py-8 sm:px-6 lg:px-8')

@section('content')
<div class="discover-page site-page">
    <!-- Editorial Page Intro -->
    <div class="mb-8">
        <div class="flex items-center gap-2 mb-1.5">
            <span class="inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-[var(--app-accent)]">
                <span class="h-1.5 w-1.5 rounded-full bg-[var(--app-accent)]"></span>
                SoundMix Broadcast Network
            </span>
        </div>
        <div class="flex flex-col md:flex-row md:items-end justify-between gap-4">
            <div>
                <h1 class="text-3xl font-extrabold tracking-tight text-[var(--app-text)] sm:text-4xl">
                    Discover
                </h1>
                <p class="mt-2 text-sm text-[var(--app-text-secondary)] max-w-xl">
                    Live broadcasts, podcasts and recordings worth listening to across independent radio, live music, talk, comedy and faith.
                </p>
            </div>
            <!-- Search Form -->
            <form method="GET" action="{{ route('discover') }}" class="w-full md:w-80" role="search">
                <div class="relative">
                    <span class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none text-[var(--app-text-muted)]">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                        </svg>
                    </span>
                    <input
                        type="search"
                        name="q"
                        value="{{ $q }}"
                        placeholder="Search events, channels..."
                        aria-label="Search events or channels"
                        class="w-full pl-9 pr-3 py-2 text-xs rounded-lg border border-[var(--app-input-border)] bg-[var(--app-input-bg)] text-[var(--app-text)] placeholder-[var(--app-text-muted)] focus:outline-none focus:border-[var(--app-accent)]"
                    >
                </div>
            </form>
        </div>
    </div>

    <!-- SECTION 1: LIVE NOW -->
    <section class="mb-12 sm:mb-14">
        <div class="flex items-center justify-between mb-4">
            <div class="flex items-center gap-2.5">
                <span class="relative flex h-3 w-3">
                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                    <span class="relative inline-flex rounded-full h-3 w-3 bg-red-500"></span>
                </span>
                <h2 class="text-lg font-bold text-[var(--app-text)] tracking-tight">Live Now</h2>
                <span class="text-xs font-medium text-[var(--app-text-secondary)]">· {{ $live->count() }} {{ \Illuminate\Support\Str::plural('broadcast', $live->count()) }} on air</span>
            </div>
            @if ($live->count() > 2)
                <button
                    type="button"
                    id="sm-header-expand-live"
                    class="sm:hidden text-xs font-semibold text-[var(--app-accent)] hover:underline"
                    aria-expanded="false"
                >
                    Show all ({{ $live->count() }})
                </button>
            @endif
        </div>

        @if ($live->isEmpty())
            <div class="sm-empty-state text-center text-sm text-[var(--app-text-secondary)]">
                <p>No one is live right now{{ $q ? ' matching that search' : '' }}.</p>
                <p class="text-xs mt-1 text-[var(--app-text-muted)]">Check scheduled broadcasts below or explore on-demand podcasts.</p>
            </div>
        @else
            <div id="live-now-section" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                @foreach ($live as $event)
                    @php
                        $art = $event->artworkUrl();
                        $accent = $event->organization->themeColor();
                        $type = $event->organization->creator_type;
                        $listeners = $event->show_listener_count ? $event->activeListenerCount() : null;
                        $isExtra = $loop->index >= 2;
                        $pubName = $event->organization->name ?? '';
                        $words = array_values(array_filter(preg_split('/\s+/', trim($pubName))));
                        $monogram = '';
                        if (count($words) >= 2) {
                            $monogram = mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
                        } elseif (!empty($words[0])) {
                            $monogram = mb_strtoupper(mb_substr($words[0], 0, 2));
                        }
                    @endphp
                    <a href="{{ route('events.show', $event) }}" class="media-card group flex flex-col mobile-full-card {{ $isExtra ? 'mobile-live-extra hidden sm:flex' : '' }}">
                        <div
                            class="relative aspect-[16/10] w-full {{ $art ? '' : 'sm-art-fallback' }} p-3.5 flex flex-col justify-between overflow-hidden bg-cover bg-center"
                            @if ($art) style="background-image: url('{{ $art }}')" @endif
                        >
                            @if ($art)
                                <div class="absolute inset-0 bg-gradient-to-t from-black/80 via-black/30 to-black/50 pointer-events-none"></div>
                            @else
                                <!-- Fallback Monogram & SoundMix Audio Emblem -->
                                <div class="absolute inset-0 flex items-center justify-center pointer-events-none">
                                    <div class="flex flex-col items-center justify-center gap-1.5 opacity-90">
                                        <div class="h-11 w-11 sm:h-12 sm:w-12 rounded-xl bg-emerald-500/10 border border-emerald-500/25 flex items-center justify-center shadow-sm">
                                            @if ($monogram)
                                                <span class="font-mono text-sm sm:text-base font-extrabold tracking-wider text-emerald-300">{{ $monogram }}</span>
                                            @else
                                                <svg class="h-5 w-5 text-emerald-400" fill="currentColor" viewBox="0 0 24 24">
                                                    <path d="M12 3v10.55c-.59-.34-1.27-.55-2-.55-2.21 0-4 1.79-4 4s1.79 4 4 4 4-1.79 4-4V7h4V3h-6z"/>
                                                </svg>
                                            @endif
                                        </div>
                                        <div class="flex items-center gap-1 text-emerald-500/35">
                                            <span class="w-0.5 h-1.5 rounded-full bg-current"></span>
                                            <span class="w-0.5 h-3 rounded-full bg-current"></span>
                                            <span class="w-0.5 h-4.5 rounded-full bg-current"></span>
                                            <span class="w-0.5 h-3 rounded-full bg-current"></span>
                                            <span class="w-0.5 h-1.5 rounded-full bg-current"></span>
                                        </div>
                                    </div>
                                </div>
                            @endif

                            <div class="relative z-10 flex items-center justify-between">
                                <span class="badge-live">
                                    <span class="h-1.5 w-1.5 rounded-full bg-white animate-pulse-live"></span>
                                    LIVE
                                </span>
                                @if ($listeners !== null)
                                    <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-white/90 bg-black/50 backdrop-blur-sm px-2.5 py-0.5 rounded-full shrink-0">
                                        <svg class="h-3 w-3" fill="currentColor" viewBox="0 0 20 20">
                                            <path d="M10 9a3 3 0 100-6 3 3 0 000 6zm-7 9a7 7 0 1114 0H3z"/>
                                        </svg>
                                        {{ number_format($listeners) }}
                                    </span>
                                @endif
                            </div>

                            <div class="relative z-10 flex items-center justify-between text-white/90">
                                <span class="text-[10px] font-bold uppercase tracking-wider bg-black/50 backdrop-blur-sm px-2 py-0.5 rounded text-white/90">
                                    {{ $type?->label() ?? 'Live Audio' }}
                                </span>
                                <span class="h-7 w-7 rounded-full bg-white/20 backdrop-blur-sm flex items-center justify-center text-white group-hover:bg-white group-hover:text-black transition">
                                    <svg class="h-3.5 w-3.5 fill-current ml-0.5" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                                </span>
                            </div>
                        </div>

                        <div class="p-3.5 flex-1 flex flex-col justify-between min-w-0 max-w-full">
                            <div class="min-w-0 max-w-full">
                                <h3 class="text-sm font-bold text-[var(--app-text)] group-hover:text-[var(--app-accent)] transition card-title-wrap">
                                    {{ $event->title }}
                                </h3>
                                <p class="text-xs text-[var(--app-text-secondary)] mt-1 truncate-safe">{{ $event->organization->name }}</p>
                            </div>
                            <div class="mt-3 pt-2.5 border-t border-[var(--app-border)] flex items-center justify-between text-[11px] text-[var(--app-text-secondary)] min-w-0 max-w-full">
                                <span class="truncate-safe mr-2">
                                    {{ $event->organization->city ?: ($event->organization->country_code ?: 'Online') }}
                                </span>
                                @if ($event->isScriptureCueActive())
                                    <span class="font-mono text-emerald-600 dark:text-emerald-400 font-semibold shrink-0">
                                        <span class="sm:hidden">Scripture</span>
                                        <span class="hidden sm:inline">Scripture Cues Active</span>
                                    </span>
                                @elseif ($event->chat_enabled)
                                    <span class="font-mono text-orange-600 dark:text-orange-400 font-semibold shrink-0">Live Chat</span>
                                @endif
                            </div>
                        </div>
                    </a>
                @endforeach
            </div>
            @if ($live->count() > 2)
                <div class="sm:hidden mt-3.5">
                    <button
                        type="button"
                        id="sm-reveal-live-btn"
                        aria-expanded="false"
                        aria-controls="live-now-section"
                        class="w-full py-2.5 px-4 rounded-xl border border-[var(--app-border)] bg-[var(--app-surface)] text-xs font-semibold text-[var(--app-text)] hover:border-[var(--app-accent)] hover:text-[var(--app-accent)] flex items-center justify-center gap-1.5 transition shadow-sm"
                    >
                        <span id="sm-reveal-live-text">Show all on-air broadcasts ({{ $live->count() }})</span>
                        <svg id="sm-reveal-live-icon" class="h-3.5 w-3.5 transition-transform" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>
                </div>
            @endif
        @endif
    </section>

    <!-- SECTION 2: UPCOMING BROADCASTS -->
    @if ($upcoming->isNotEmpty())
        <section class="mb-14">
            <div class="flex items-center justify-between mb-4">
                <div>
                    <h2 class="text-lg font-bold text-[var(--app-text)] tracking-tight">Upcoming Broadcasts</h2>
                    <p class="text-xs text-[var(--app-text-secondary)]">Scheduled live audio events</p>
                </div>
                <span class="text-xs font-medium text-[var(--app-text-secondary)]">
                    Local Time ({{ config('app.timezone', 'UTC') }})
                </span>
            </div>

            <div class="flex sm:grid overflow-x-auto sm:overflow-x-visible pb-2 sm:pb-0 gap-3 sm:gap-4 -mx-4 px-4 sm:mx-0 sm:px-0 sm:grid-cols-2 lg:grid-cols-4 snap-x sm:snap-none" style="-webkit-overflow-scrolling: touch;">
                @foreach ($upcoming as $event)
                    <a href="{{ route('events.show', $event) }}" class="media-card p-3 sm:p-3.5 flex flex-col justify-between group hover:border-[var(--app-border-strong)] transition w-[270px] sm:w-auto shrink-0 snap-start">
                        <div>
                            <div class="flex items-center justify-between text-xs mb-2">
                                <span class="badge-upcoming font-mono">
                                    {{ $event->scheduled_at ? \App\Support\LocalTime::format($event->scheduled_at, 'M j · H:i') : 'TBA' }}
                                </span>
                                @if ($event->organization->creator_type)
                                    <span class="text-[11px] font-bold uppercase tracking-wider text-[var(--app-accent)]">
                                        {{ $event->organization->creator_type->label() }}
                                    </span>
                                @endif
                            </div>
                            <h3 class="text-sm font-bold text-[var(--app-text)] group-hover:text-[var(--app-accent)] transition card-title-wrap">
                                {{ $event->title }}
                            </h3>
                            <p class="text-xs text-[var(--app-text-secondary)] mt-1 truncate">{{ $event->organization->name }}</p>
                        </div>
                        <div class="mt-3 pt-2 sm:mt-4 sm:pt-2.5 border-t border-[var(--app-border)] flex items-center justify-between text-xs">
                            <span class="text-[var(--app-text-secondary)]">{{ $event->organization->city ?: 'Scheduled' }}</span>
                            <span class="text-[11px] font-semibold text-[var(--app-accent)] group-hover:underline">
                                View Event &rarr;
                            </span>
                        </div>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <!-- SECTION 3: FEATURED SHOWS / PODCASTS -->
    @if ($featuredShows->isNotEmpty())
        <section class="mb-14">
            <div class="flex items-center justify-between mb-4">
                <div>
                    <h2 class="text-lg font-bold text-[var(--app-text)] tracking-tight">Featured Podcasts &amp; Shows</h2>
                    <p class="text-xs text-[var(--app-text-secondary)]">Original audio programming from publisher channels</p>
                </div>
                <a href="{{ route('archive.index') }}" class="text-xs font-semibold text-[var(--app-accent)] hover:underline">Explore all shows</a>
            </div>

            <div class="media-rail sm:grid sm:grid-cols-2 lg:grid-cols-4 gap-4">
                @foreach ($featuredShows as $show)
                    @php
                        $art = $show->artworkUrl();
                        $accent = $show->themeColor();
                        $eps = (int) $show->podcasts_count;
                        $pubName = $show->name ?? '';
                        $words = array_values(array_filter(preg_split('/\s+/', trim($pubName))));
                        $monogram = '';
                        if (count($words) >= 2) {
                            $monogram = mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
                        } elseif (!empty($words[0])) {
                            $monogram = mb_strtoupper(mb_substr($words[0], 0, 2));
                        }
                    @endphp
                    <a href="{{ route('archive.channel', $show) }}" class="media-card group flex flex-col rail-card-snap sm:w-auto">
                        <div
                            class="relative aspect-square w-full sm-art-fallback p-3.5 sm:p-4 flex flex-col justify-between text-white overflow-hidden bg-cover bg-center"
                            @if ($art) style="background-image: url('{{ $art }}')" @endif
                        >
                            @if ($art)
                                <div class="absolute inset-0 bg-gradient-to-t from-black/80 via-black/30 to-black/40 pointer-events-none"></div>
                            @else
                                <!-- Fallback Monogram & SoundMix Audio Emblem -->
                                <div class="absolute inset-0 flex items-center justify-center pointer-events-none">
                                    <div class="flex flex-col items-center justify-center gap-2">
                                        <div class="h-12 w-12 sm:h-14 sm:w-14 rounded-2xl bg-emerald-500/10 border border-emerald-500/25 flex items-center justify-center shadow-sm">
                                            @if ($monogram)
                                                <span class="font-mono text-base sm:text-lg font-extrabold tracking-wider text-emerald-300">{{ $monogram }}</span>
                                            @else
                                                <svg class="h-6 w-6 text-emerald-400" fill="currentColor" viewBox="0 0 24 24">
                                                    <path d="M12 3v10.55c-.59-.34-1.27-.55-2-.55-2.21 0-4 1.79-4 4s1.79 4 4 4 4-1.79 4-4V7h4V3h-6z"/>
                                                </svg>
                                            @endif
                                        </div>
                                        <div class="flex items-center gap-1 text-emerald-500/40">
                                            <span class="w-0.5 h-2 rounded-full bg-current"></span>
                                            <span class="w-0.5 h-3.5 rounded-full bg-current"></span>
                                            <span class="w-0.5 h-5 rounded-full bg-current"></span>
                                            <span class="w-0.5 h-3.5 rounded-full bg-current"></span>
                                            <span class="w-0.5 h-2 rounded-full bg-current"></span>
                                        </div>
                                    </div>
                                </div>
                            @endif
                            <div class="relative z-10 flex justify-between items-start">
                                <span class="text-[10px] font-bold tracking-widest uppercase bg-black/50 backdrop-blur-sm px-2 py-0.5 rounded">
                                    {{ $show->creator_type?->label() ?? 'CHANNEL' }}
                                </span>
                                <span class="text-[11px] font-semibold text-white/90 bg-black/40 backdrop-blur-sm px-2 py-0.5 rounded">
                                    {{ $eps }} {{ \Illuminate\Support\Str::plural('ep', $eps) }}
                                </span>
                            </div>
                            <div class="relative z-10 min-w-0 max-w-full">
                                <div class="text-[11px] font-semibold text-white/80 uppercase tracking-wider truncate-safe">{{ $show->name }}</div>
                                <div class="text-base font-extrabold leading-snug mt-0.5 group-hover:underline card-title-wrap">
                                    {{ $show->tagline ?: $show->name }}
                                </div>
                            </div>
                        </div>
                        <div class="p-3 min-w-0 max-w-full">
                            <h3 class="text-xs font-bold text-[var(--app-text)] truncate-safe">{{ $show->name }}</h3>
                            <p class="text-[11px] text-[var(--app-text-secondary)] mt-0.5 truncate-safe">
                                {{ $show->tagline ?: ($show->city ?: 'Publisher channel') }}
                            </p>
                        </div>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <!-- SECTION 4: RECENT RECORDINGS -->
    @if ($recentRecordings->isNotEmpty())
        <section>
            <div class="flex items-center justify-between mb-4">
                <div>
                    <h2 class="text-lg font-bold text-[var(--app-text)] tracking-tight">Recent Recordings</h2>
                    <p class="text-xs text-[var(--app-text-secondary)]">Catch up on past live streams in high fidelity</p>
                </div>
                <a href="{{ route('archive.index') }}" class="text-xs font-semibold text-[var(--app-accent)] hover:underline">All recordings</a>
            </div>

            <div class="space-y-2.5">
                @foreach ($recentRecordings as $recording)
                    @php
                        $recTitle = $recording->displayTitle();
                        $channel = $recording->stream?->organization;
                        $art = $recording->event?->artworkUrl() ?? $channel?->artworkUrl();
                        $duration = $recording->durationLabel();
                        $dateLabel = $recording->occurredAt() ? $recording->occurredAt()->diffForHumans() : $recording->created_at->diffForHumans();
                        $pubName = $channel?->name ?? '';
                        $words = array_values(array_filter(preg_split('/\s+/', trim($pubName))));
                        $recMonogram = '';
                        if (count($words) >= 2) {
                            $recMonogram = mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
                        } elseif (!empty($words[0])) {
                            $recMonogram = mb_strtoupper(mb_substr($words[0], 0, 2));
                        }
                    @endphp
                    <div class="sm-media-row p-3 sm:p-4 flex items-center justify-between gap-4">
                        <div class="flex items-center gap-3.5 min-w-0">
                            <div
                                class="h-12 w-12 sm:h-14 sm:w-14 rounded-lg sm-art-fallback shrink-0 flex items-center justify-center text-white bg-cover bg-center overflow-hidden relative"
                                @if ($art) style="background-image: url('{{ $art }}')" @endif
                            >
                                @unless ($art)
                                    @if ($recMonogram)
                                        <span class="font-mono text-xs sm:text-sm font-bold text-emerald-300">{{ $recMonogram }}</span>
                                    @else
                                        <svg class="h-5 w-5 text-emerald-400 opacity-90" fill="currentColor" viewBox="0 0 24 24">
                                            <path d="M12 3v10.55c-.59-.34-1.27-.55-2-.55-2.21 0-4 1.79-4 4s1.79 4 4 4 4-1.79 4-4V7h4V3h-6z"/>
                                        </svg>
                                    @endif
                                @endunless
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-sm font-bold text-[var(--app-text)] truncate">
                                    {{ $recTitle }}
                                </h3>
                                <p class="text-xs text-[var(--app-text-secondary)] truncate">{{ $channel?->name ?? 'Channel Broadcast' }}</p>
                                <div class="flex items-center gap-2 text-[11px] text-[var(--app-text-secondary)] mt-1 font-mono">
                                    <span>{{ $dateLabel }}</span>
                                    <span>·</span>
                                    <span>{{ $duration }}</span>
                                </div>
                            </div>
                        </div>
                        <a href="{{ route('archive.play', $recording) }}" class="sm-action-primary shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold hover:opacity-90 transition">
                            <svg class="h-3.5 w-3.5 fill-current" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                            <span>Play</span>
                        </a>
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</div>

@if ($live->count() > 2)
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const revealBtn = document.getElementById('sm-reveal-live-btn');
            const headerBtn = document.getElementById('sm-header-expand-live');
            const extraCards = document.querySelectorAll('.mobile-live-extra');
            const label = document.getElementById('sm-reveal-live-text');
            const icon = document.getElementById('sm-reveal-live-icon');
            let expanded = false;

            function toggleLive() {
                expanded = !expanded;
                extraCards.forEach(card => {
                    if (expanded) {
                        card.classList.remove('hidden');
                    } else {
                        card.classList.add('hidden');
                    }
                });
                if (revealBtn) revealBtn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
                if (headerBtn) {
                    headerBtn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
                    headerBtn.textContent = expanded ? 'Show fewer' : 'Show all ({{ $live->count() }})';
                }
                if (label) {
                    label.textContent = expanded ? 'Show fewer broadcasts' : 'Show all on-air broadcasts ({{ $live->count() }})';
                }
                if (icon) {
                    icon.style.transform = expanded ? 'rotate(180deg)' : 'rotate(0deg)';
                }
            }

            if (revealBtn) revealBtn.addEventListener('click', toggleLive);
            if (headerBtn) headerBtn.addEventListener('click', toggleLive);
        });
    </script>
@endif
@endsection