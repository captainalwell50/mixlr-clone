@extends('layouts.app')

@section('title', 'My Library · '.config('app.name', 'Sound Mix Live'))
@section('main_class', 'w-full')

@section('content')
<div class="my-library site-page">
    <!-- My Library Header -->
    <div class="mb-8">
        <div class="flex items-center gap-2 mb-1.5">
            <span class="inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-[var(--app-accent)]">
                <span class="h-1.5 w-1.5 rounded-full bg-[var(--app-accent)]"></span>
                Personal Listening Hub
            </span>
        </div>
        <h1 class="text-3xl font-extrabold tracking-tight text-[var(--app-text)] sm:text-4xl">
            My Library
        </h1>
        <p class="mt-2 text-sm text-[var(--app-text-muted)] max-w-xl">
            Your personal library for purchased series, audio masterclasses, and continuing education.
        </p>

        <!-- Sub-Navigation Tabs -->
        <div class="mt-6 flex items-center gap-2 border-b border-[var(--app-border)] pb-2 overflow-x-auto no-scrollbar">
            <span class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-emerald-500/10 text-[var(--app-accent)]">
                Overview
            </span>
            <span class="px-3 py-1.5 rounded-lg text-xs font-medium text-[var(--app-text-secondary)]">
                Purchased Series ({{ $entitlements->count() }})
            </span>
        </div>
    </div>

    @if ($entitlements->isEmpty())
        <!-- MEANINGFUL MEDIA-ORIENTED EMPTY STATE -->
        <section class="my-12 py-12 px-6 rounded-2xl border border-[var(--app-border)] bg-[var(--app-surface)] text-center max-w-2xl mx-auto shadow-sm">
            <div class="mx-auto h-16 w-16 rounded-full bg-[var(--app-accent-soft)] flex items-center justify-center text-[var(--app-accent)] mb-5">
                <svg class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.042A8.967 8.967 0 0 0 6 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 0 1 6 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 0 1 6-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0 0 18 18a8.967 8.967 0 0 0-6 2.292m0-14.25v14.25" />
                </svg>
            </div>
            <h2 class="text-xl font-bold text-[var(--app-text)] tracking-tight">
                Your library is still quiet.
            </h2>
            <p class="mt-2 text-sm text-[var(--app-text-muted)] max-w-md mx-auto leading-relaxed">
                Explore SoundMix to find live broadcasts, discover original podcasts, and save recordings you want to return to.
            </p>

            <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
                <a
                    href="{{ route('discover') }}"
                    style="background-color: var(--app-accent) !important; color: #ffffff !important;"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-xs font-semibold shadow-sm hover:opacity-90 transition"
                >
                    <svg class="h-4 w-4 fill-current" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                    <span>Discover Live Broadcasts</span>
                </a>
                <a
                    href="{{ route('archive.index') }}"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-xs font-semibold bg-[var(--app-surface-muted)] text-[var(--app-text)] border border-[var(--app-border)] hover:bg-[var(--app-hover)] transition"
                >
                    <span>Browse Podcasts</span>
                </a>
                <a
                    href="{{ route('digital-library.home') }}"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-xs font-semibold bg-[var(--app-surface-muted)] text-[var(--app-text)] border border-[var(--app-border)] hover:bg-[var(--app-hover)] transition"
                >
                    <span>Explore Digital Library</span>
                </a>
            </div>
        </section>
    @else
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @foreach ($entitlements as $entitlement)
                @php
                    $series = $entitlement->series;
                    $continue = $progress->first(fn ($row) => $row->item && (int) $row->item->series_id === (int) $series->id);
                    $cover = $series->cover_path;
                    $teacherName = $series->teacher?->display_name ?? 'Instructor';
                    $itemsCount = $series->items->count();
                @endphp
                <div class="media-card p-4 flex flex-col sm:flex-row gap-4 mobile-full-card">
                    <div
                        class="h-24 w-24 rounded-lg art-gradient-music shrink-0 p-3 flex flex-col justify-between text-white shadow-sm bg-cover bg-center"
                        @if ($cover) style="background-image: url('{{ $cover }}')" @endif
                    >
                        <span class="text-[9px] font-bold tracking-widest uppercase bg-black/50 backdrop-blur-sm px-1.5 py-0.5 rounded w-max">
                            {{ $itemsCount }} {{ \Illuminate\Support\Str::plural('LESSON', $itemsCount) }}
                        </span>
                    </div>
                    <div class="flex-1 flex flex-col justify-between min-w-0 max-w-full">
                        <div>
                            <span class="text-xs text-[var(--app-text-muted)]">{{ $teacherName }}</span>
                            <h3 class="text-base font-bold text-[var(--app-text)] mt-0.5 card-title-wrap">
                                <a href="{{ \App\Support\DigitalLibraryUrl::buyer('/digital-library/series/'.$series->slug) }}" class="hover:text-[var(--app-accent)] transition">
                                    {{ $series->title }}
                                </a>
                            </h3>
                            @if ($continue)
                                <p class="text-xs text-[var(--app-accent)] mt-2 font-medium">
                                    Continue: {{ $continue->item->title }} ({{ $continue->position_seconds }}s)
                                </p>
                            @endif
                        </div>
                        <div class="mt-3 pt-2.5 border-t border-[var(--app-border)] flex items-center justify-between">
                            <span class="text-xs text-[var(--app-text-muted)]">Active Entitlement</span>
                            <a
                                href="{{ \App\Support\DigitalLibraryUrl::buyer('/digital-library/series/'.$series->slug) }}"
                                class="text-xs font-semibold text-[var(--app-accent)] hover:underline"
                            >
                                Open Series &rarr;
                            </a>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
@endsection
