@extends('layouts.app')

@section('title', 'Podcasts & Audio Shows · '.config('app.name', 'Sound Mix Live'))
@section('main_class', 'console mx-auto w-full max-w-7xl px-4 py-8 sm:px-6 lg:px-8')

@section('content')
<div class="archive-page site-page">
    <!-- Podcasts Header -->
    <div class="mb-8">
        <div class="flex items-center gap-2 mb-1.5">
            <span class="inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-[var(--app-accent)]">
                <span class="h-1.5 w-1.5 rounded-full bg-[var(--app-accent)]"></span>
                Audio Directory
            </span>
        </div>
        <div class="flex flex-col md:flex-row md:items-end justify-between gap-4">
            <div>
                <h1 class="text-3xl font-extrabold tracking-tight text-[var(--app-text)] sm:text-4xl">
                    Podcasts &amp; Audio Shows
                </h1>
                <p class="mt-2 text-sm text-[var(--app-text-secondary)] max-w-xl">
                    Explore publisher channels, catch up on on-demand episodes, and stream original audio series across comedy, tech, culture and talk.
                </p>
            </div>

            <!-- Search Form -->
            <form method="GET" action="{{ route('archive.index') }}" class="w-full md:w-80" role="search">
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
                        placeholder="Search shows, hosts, or episodes..."
                        aria-label="Search shows, hosts, or episodes"
                        class="w-full pl-9 pr-3 py-2 text-xs rounded-lg border border-[var(--app-input-border)] bg-[var(--app-input-bg)] text-[var(--app-text)] placeholder-[var(--app-text-muted)] focus:outline-none focus:border-[var(--app-accent)]"
                    >
                </div>
            </form>
        </div>
    </div>

    <!-- FEATURED SHOWS CAROUSEL / GRID -->
    <section class="mb-12 sm:mb-14">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-lg font-bold text-[var(--app-text)] tracking-tight">Featured Shows</h2>
            <span class="text-xs text-[var(--app-text-secondary)]">Curated series</span>
        </div>

        @if ($channels->isEmpty())
            <div class="sm-empty-state text-center text-sm text-[var(--app-text-secondary)]">
                <p>No publisher channels found{{ $q ? ' matching that search' : '' }}.</p>
            </div>
        @else
            <div class="media-rail sm:grid sm:grid-cols-2 lg:grid-cols-4 gap-4">
                @foreach ($channels as $channel)
                    @php
                        $art = $channel->artworkUrl();
                        $accent = $channel->themeColor();
                        $eps = (int) $channel->podcasts_count;
                        $type = $channel->creator_type;
                        $pubName = $channel->name ?? '';
                        $words = array_values(array_filter(preg_split('/\s+/', trim($pubName))));
                        $monogram = '';
                        if (count($words) >= 2) {
                            $monogram = mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
                        } elseif (!empty($words[0])) {
                            $monogram = mb_strtoupper(mb_substr($words[0], 0, 2));
                        }
                    @endphp
                    <a href="{{ route('archive.channel', $channel) }}" class="media-card group flex flex-col rail-card-snap sm:w-auto">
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
                                <span class="text-[10px] font-bold tracking-widest uppercase bg-black/50 backdrop-blur-sm px-2 py-0.5 rounded w-max">
                                    {{ $eps }} {{ \Illuminate\Support\Str::plural('EPISODE', $eps) }}
                                </span>
                            </div>
                            <div class="relative z-10 min-w-0 max-w-full">
                                <div class="text-[11px] font-semibold text-white/80 uppercase tracking-wider truncate-safe">
                                    {{ $type?->label() ?? 'PUBLISHER' }}
                                </div>
                                <div class="text-base font-extrabold leading-snug mt-0.5 group-hover:underline card-title-wrap">
                                    {{ $channel->name }}
                                </div>
                            </div>
                        </div>
                        <div class="p-3 min-w-0 max-w-full">
                            <h3 class="text-xs font-bold text-[var(--app-text)] truncate-safe">{{ $channel->name }}</h3>
                            <p class="text-[11px] text-[var(--app-text-secondary)] mt-0.5 truncate-safe">
                                {{ $channel->tagline ?: ($channel->city ?: 'Explore channel audio') }}
                            </p>
                        </div>
                    </a>
                @endforeach
            </div>
        @endif
    </section>

    <!-- LATEST EPISODES LIST -->
    <section class="mb-14">
        <div class="flex items-center justify-between mb-4">
            <div>
                <h2 class="text-lg font-bold text-[var(--app-text)] tracking-tight">Latest Episodes</h2>
                <p class="text-xs text-[var(--app-text-secondary)]">Recently released podcast episodes ready to play</p>
            </div>
        </div>

        @if ($latestEpisodes->isEmpty())
            <div class="sm-empty-state text-center text-sm text-[var(--app-text-secondary)]">
                <p>No podcast episodes found{{ $q ? ' matching that search' : '' }}.</p>
            </div>
        @else
            <div class="space-y-3">
                @foreach ($latestEpisodes as $episode)
                    @php
                        $epTitle = $episode->displayTitle();
                        $channel = $episode->stream?->organization;
                        $art = $episode->event?->artworkUrl() ?? $channel?->artworkUrl();
                        $desc = $episode->event?->description ?? $channel?->tagline;
                        $duration = $episode->durationLabel();
                        $occurred = $episode->occurredAt();
                        $dateLabel = $occurred ? $occurred->format('M j, Y') : $episode->created_at->format('M j, Y');
                        $pubName = $channel?->name ?? '';
                        $words = array_values(array_filter(preg_split('/\s+/', trim($pubName))));
                        $epMonogram = '';
                        if (count($words) >= 2) {
                            $epMonogram = mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
                        } elseif (!empty($words[0])) {
                            $epMonogram = mb_strtoupper(mb_substr($words[0], 0, 2));
                        }
                    @endphp
                    <div class="sm-media-row p-3.5 sm:p-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 sm:gap-4 mobile-full-card">
                        <div class="flex items-start gap-3.5 min-w-0 max-w-full">
                            <div
                                class="h-12 w-12 sm:h-14 sm:w-14 rounded-lg sm-art-fallback shrink-0 flex items-center justify-center text-white bg-cover bg-center overflow-hidden relative"
                                @if ($art) style="background-image: url('{{ $art }}')" @endif
                            >
                                @unless ($art)
                                    @if ($epMonogram)
                                        <span class="font-mono text-xs sm:text-sm font-bold text-emerald-300">{{ $epMonogram }}</span>
                                    @else
                                        <svg class="h-6 w-6 sm:h-7 sm:w-7 opacity-90 text-emerald-400" fill="currentColor" viewBox="0 0 24 24">
                                            <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 14H9V8h2v8zm4 0h-2V8h2v8z"/>
                                        </svg>
                                    @endif
                                @endunless
                            </div>
                            <div class="min-w-0 max-w-full">
                                <div class="flex items-center gap-1.5 text-xs truncate-safe">
                                    <span class="font-semibold text-[var(--app-accent)]">
                                        {{ $channel?->name ?? 'Channel' }}
                                    </span>
                                    <span class="text-[var(--app-text-muted)]">·</span>
                                    <span class="text-[var(--app-text-secondary)]">
                                        Recording
                                    </span>
                                </div>
                                <h3 class="text-sm font-bold text-[var(--app-text)] mt-0.5 card-title-wrap">
                                    {{ $epTitle }}
                                </h3>
                                @if ($desc)
                                    <p class="text-xs text-[var(--app-text-secondary)] mt-1 card-desc-clamp-2">
                                        {{ $desc }}
                                    </p>
                                @endif
                                <div class="flex items-center gap-2 text-[11px] text-[var(--app-text-secondary)] mt-2 font-mono truncate-safe">
                                    <span>{{ $dateLabel }}</span>
                                    <span>·</span>
                                    <span>{{ $duration }}</span>
                                    <span class="hidden sm:inline">·</span>
                                    <span class="hidden sm:inline text-emerald-600 dark:text-emerald-400 font-semibold">
                                        Audio
                                    </span>
                                </div>
                            </div>
                        </div>
                        <div class="w-full sm:w-auto pt-1 sm:pt-0 shrink-0">
                            <a
                                href="{{ route('archive.play', $episode) }}"
                                class="sm-action-primary w-full sm:w-auto inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-lg text-xs font-semibold hover:opacity-90 transition"
                            >
                                <svg class="h-3.5 w-3.5 fill-current" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                                <span>Play Episode</span>
                            </a>
                        </div>
                    </div>
                @endforeach

                <div class="mt-4">
                    {{ $latestEpisodes->links() }}
                </div>
            </div>
        @endif
    </section>
</div>
@endsection