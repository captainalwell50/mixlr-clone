@extends('layouts.app')

@section('title', 'Digital Library · '.config('app.name', 'Sound Mix Live'))
@section('main_class', 'console mx-auto w-full max-w-7xl px-4 py-8 sm:px-6 lg:px-8')

@section('content')
<div class="digital-library-discover site-page">
    <!-- Digital Library Header -->
    <div class="mb-8">
        <div class="flex items-center gap-2 mb-1.5">
            <span class="inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-[var(--app-accent)]">
                <span class="h-1.5 w-1.5 rounded-full bg-[var(--app-accent)]"></span>
                Audio Masterclasses &amp; Series
            </span>
        </div>
        <div class="flex flex-col md:flex-row md:items-end justify-between gap-4">
            <div>
                <h1 class="text-3xl font-extrabold tracking-tight text-[var(--app-text)] sm:text-4xl">
                    Digital Library
                </h1>
                <p class="mt-2 text-sm text-[var(--app-text-muted)] max-w-xl">
                    Curated audio masterclasses, teachings, and comprehensive series from verified creators. High-fidelity learning on your own schedule.
                </p>
            </div>

            <!-- Search Form -->
            <form method="GET" action="{{ route('digital-library.search') }}" class="w-full md:w-80" role="search">
                <div class="relative">
                    <span class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none text-[var(--app-text-muted)]">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                        </svg>
                    </span>
                    <input
                        type="search"
                        name="q"
                        placeholder="Search series, teachers, topics..."
                        aria-label="Search series, teachers, topics"
                        class="w-full pl-9 pr-3 py-2 text-xs rounded-lg border border-[var(--app-input-border)] bg-[var(--app-input-bg)] text-[var(--app-text)] placeholder-[var(--app-text-muted)] focus:outline-none focus:border-[var(--app-accent)]"
                    >
                </div>
            </form>
        </div>
    </div>

    <!-- FEATURED CREATORS & TEACHERS -->
    <section class="mb-12 sm:mb-14">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-lg font-bold text-[var(--app-text)] tracking-tight">Verified Creators &amp; Educators</h2>
            <span class="text-xs text-[var(--app-text-muted)]">Expert instructors</span>
        </div>

        @if ($teachers->isEmpty())
            <div class="sm-empty-state text-center text-sm text-[var(--app-text-muted)]">
                <p>No featured creators yet.</p>
            </div>
        @else
            <div class="flex flex-col gap-2.5 sm:grid sm:grid-cols-2 lg:grid-cols-4 sm:gap-4 w-full">
                @foreach ($teachers as $teacher)
                    @php
                        $photo = $teacher->photo_path;
                        $initials = collect(explode(' ', $teacher->display_name))
                            ->filter()
                            ->map(fn($w) => strtoupper(substr($w, 0, 1)))
                            ->take(2)
                            ->join('');
                        $seriesCount = (int) ($teacher->series_count ?? $teacher->series()->count());
                    @endphp
                    <div class="media-card p-3 sm:p-4 flex flex-row sm:flex-col items-center justify-between sm:justify-center sm:text-center gap-3 w-full mobile-full-card">
                        <div class="flex flex-row sm:flex-col items-center gap-3 min-w-0 max-w-full">
                            <div
                                class="h-12 w-12 sm:h-16 sm:w-16 sm:mb-3 rounded-full sm-art-fallback flex items-center justify-center text-white font-bold text-base sm:text-lg shadow-md shrink-0 bg-cover bg-center"
                                @if ($photo) style="background-image: url('{{ $photo }}')" @endif
                            >
                                @unless ($photo)
                                    <span>{{ $initials ?: 'CR' }}</span>
                                @endunless
                            </div>
                            <div class="min-w-0 max-w-full sm:text-center">
                                <div class="flex items-center gap-1.5 sm:justify-center">
                                    <h3 class="text-sm font-bold text-[var(--app-text)] truncate-safe">
                                        {{ $teacher->display_name }}
                                    </h3>
                                    <svg class="h-4 w-4 text-[var(--app-accent)] shrink-0" fill="currentColor" viewBox="0 0 20 20" title="Verified Creator">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
                                    </svg>
                                </div>
                                <p class="text-xs text-[var(--app-text-muted)] mt-0.5 truncate-safe">
                                    {{ $teacher->ministry_name ?: ($teacher->ministry_location ?: 'Instructor') }}
                                </p>
                                <span class="text-[11px] font-mono text-[var(--app-accent)] mt-0.5 sm:mt-2 block truncate-safe">
                                    /{{ '@'.$teacher->public_handle }} · {{ $seriesCount }} {{ \Illuminate\Support\Str::plural('Series', $seriesCount) }}
                                </span>
                            </div>
                        </div>

                        <!-- Mobile Action Button -->
                        <div class="sm:hidden shrink-0">
                            <a
                                href="{{ url('/'.$teacher->public_handle) }}"
                                class="px-3 py-1.5 rounded-lg text-xs font-semibold text-[var(--app-text)] bg-[var(--app-surface-muted)] hover:bg-[var(--app-hover)] border border-[var(--app-border)] transition"
                            >
                                View
                            </a>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <!-- PUBLISHED MASTERCLASS SERIES CATALOG -->
    @php
        $allSeries = $featured->concat($releases)->unique('id');
    @endphp
    <section class="mb-14">
        <div class="flex items-center justify-between mb-4">
            <div>
                <h2 class="text-lg font-bold text-[var(--app-text)] tracking-tight">Published Audio Series</h2>
                <p class="text-xs text-[var(--app-text-muted)]">Modular, multi-part curriculum with episode breakdowns</p>
            </div>
        </div>

        @if ($allSeries->isEmpty())
            <div class="sm-empty-state text-center text-sm text-[var(--app-text-muted)]">
                <p>No published series available yet.</p>
            </div>
        @else
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach ($allSeries as $series)
                    @php
                        $cover = $series->cover_path;
                        $sessions = (int) ($series->items_count ?? $series->items()->count());
                        $teacherName = $series->teacher?->display_name ?? 'Featured Instructor';
                        $catName = $series->category?->name ?? 'Audio Craft';
                    @endphp
                    <div class="media-card p-3.5 sm:p-4 flex flex-col sm:flex-row gap-3.5 sm:gap-4 mobile-full-card">
                        <div class="flex items-start gap-3 sm:block shrink-0">
                            <div
                                class="h-20 w-20 sm:h-28 sm:w-28 rounded-lg sm-art-fallback shrink-0 p-2.5 sm:p-3 flex flex-col justify-between text-white shadow-sm bg-cover bg-center"
                                @if ($cover) style="background-image: url('{{ $cover }}')" @endif
                            >
                                <span class="text-[9px] font-bold tracking-widest uppercase bg-black/50 backdrop-blur-sm px-1.5 py-0.5 rounded w-max">
                                    {{ $sessions }} {{ \Illuminate\Support\Str::plural('SESSION', $sessions) }}
                                </span>
                                <div class="text-xs font-bold leading-tight card-title-wrap">
                                    {{ $series->title }}
                                </div>
                            </div>
                            <!-- Mobile title & category beside thumbnail -->
                            <div class="sm:hidden min-w-0 max-w-full flex-1">
                                <div class="flex items-center gap-1.5 text-xs truncate-safe">
                                    <span class="text-[10px] font-bold uppercase tracking-wider text-emerald-600 dark:text-emerald-400 bg-emerald-500/10 px-2 py-0.5 rounded">
                                        {{ $catName }}
                                    </span>
                                    <span class="text-[var(--app-text-muted)]">·</span>
                                    <span class="text-[var(--app-text-muted)] truncate-safe">{{ $teacherName }}</span>
                                </div>
                                <h3 class="text-sm font-bold text-[var(--app-text)] mt-1 card-title-wrap">
                                    {{ $series->title }}
                                </h3>
                            </div>
                        </div>

                        <div class="flex-1 flex flex-col justify-between min-w-0 max-w-full">
                            <div>
                                <div class="hidden sm:flex items-center gap-2 text-xs">
                                    <span class="text-[10px] font-bold uppercase tracking-wider text-emerald-600 dark:text-emerald-400 bg-emerald-500/10 px-2 py-0.5 rounded">
                                        {{ $catName }}
                                    </span>
                                    <span class="text-[var(--app-text-muted)]">·</span>
                                    <span class="text-[var(--app-text-muted)]">{{ $teacherName }}</span>
                                </div>
                                <h3 class="hidden sm:block text-sm font-bold text-[var(--app-text)] mt-1 card-title-wrap">
                                    {{ $series->title }}
                                </h3>
                                @if ($series->description)
                                    <p class="text-xs text-[var(--app-text-muted)] mt-1 card-desc-clamp-2">
                                        {{ $series->description }}
                                    </p>
                                @endif
                            </div>

                            <div class="mt-3 pt-2.5 border-t border-[var(--app-border)] flex items-center justify-between min-w-0 max-w-full">
                                <span class="text-[11px] font-mono text-[var(--app-text-muted)] shrink-0">
                                    {{ $sessions }} {{ \Illuminate\Support\Str::plural('lesson', $sessions) }}
                                </span>
                                <a
                                    href="{{ route('digital-library.series.public', $series->slug) }}"
                                    class="inline-flex items-center gap-1 text-xs font-semibold text-[var(--app-accent)] hover:underline ml-2"
                                >
                                    <span>Series Details &amp; Preview</span>
                                    <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5"/>
                                    </svg>
                                </a>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <!-- CATEGORIES -->
    @if ($categories->isNotEmpty())
        <section class="mb-14">
            <h2 class="text-sm font-semibold uppercase tracking-wider text-[var(--app-text-muted)] mb-3">
                Browse by Category
            </h2>
            <div class="flex flex-wrap gap-2">
                @foreach ($categories as $category)
                    <a
                        href="{{ route('digital-library.search', ['q' => $category->name]) }}"
                        class="pill-filter hover:text-[var(--app-text)]"
                    >
                        {{ $category->name }}
                    </a>
                @endforeach
            </div>
        </section>
    @endif
</div>
@endsection
