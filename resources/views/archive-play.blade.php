@extends('layouts.stream')

@section('title', $recording->displayTitle().' · Podcasts')

@section('vite')
    @vite(['resources/js/archive-player.js'])
@endsection

@php
    $organization = $stream->organization;
    $theme = $organization->themeColor();
    $artwork = $organization->artworkUrl();
    $background = $listenBackgroundUrl ?: ($artwork ?: asset('images/listen-stage-bg.jpg'));
    $moreRecordings = $stream->recordings()
        ->publicArchive()
        ->where('recordings.id', '!=', $recording->id)
        ->orderedForArchive()
        ->limit(4)
        ->get();
@endphp

@section('content')
    <div class="stage stage-cinema portal archive-play-page" style="--stage-accent: {{ $theme }}; --stage-art: url('{{ $background }}');">
        <div class="stage-atmosphere has-art is-fullscreen" aria-hidden="true"></div>

        <div class="stage-shell portal-reference-shell">
            <header class="portal-reference-nav" aria-label="Listen navigation">
                <a href="{{ url('/') }}" class="portal-reference-wordmark" aria-label="{{ config('app.name', 'SoundMix') }} home">
                    @include('partials.brand-mark-svg', ['class' => 'portal-reference-logo-mark text-emerald-400'])
                    <span class="mkt-logo-word">Sound<span class="text-emerald-400">Mix</span></span>
                </a>

                <nav class="portal-reference-nav-center" aria-label="Primary">
                    <a href="{{ route('archive.index') }}" class="is-active">Podcasts</a>
                    <a href="{{ route('discover') }}">Explore</a>
                    <a href="{{ url('/library') }}">My Library</a>
                </nav>

                <div class="portal-reference-nav-actions">
                    <a href="{{ route('discover') }}" class="portal-reference-icon-btn" aria-label="Search">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m20 20-3.2-3.2"></path></svg>
                    </a>
                    <a href="{{ auth()->check() ? url('/account') : route('login') }}" class="portal-reference-profile-btn" aria-label="{{ auth()->check() ? 'Account' : 'Log in' }}">
                        @auth
                            <span>{{ strtoupper(substr(auth()->user()->name ?? 'U', 0, 1)) }}</span>
                        @else
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="8" r="4"></circle><path d="M4.5 21a7.5 7.5 0 0 1 15 0"></path></svg>
                        @endauth
                    </a>
                </div>
            </header>

            <div class="portal-layout archive-play-layout max-w-4xl mx-auto px-4 pt-24 sm:pt-28 pb-20">
                <div class="portal-below archive-play-main">
                    <div class="archive-play-header">
                        <div class="archive-play-meta flex flex-wrap items-center gap-2.5 mb-3">
                            <span class="badge badge-published font-mono-numeric">Podcast</span>
                            <span class="archive-play-date text-xs text-slate-400 font-mono-numeric">
                                {{ \App\Support\LocalTime::format($recording->occurredAt(), 'M j, Y · g:i A') }}
                            </span>
                        </div>

                        <h1 class="portal-title archive-play-title text-2xl sm:text-4xl font-bold tracking-tight text-white mb-3 stage-rise-delay">
                            {{ $recording->displayTitle() }}
                        </h1>

                        <div class="archive-play-channel-row flex flex-wrap items-center gap-2.5 sm:gap-3 mb-6">
                            <a href="{{ $organization->channelUrl() }}" class="archive-play-channel-link flex items-center gap-2 group min-w-0 max-w-full">
                                @if ($artwork)
                                    <img src="{{ $artwork }}" alt="" class="w-7 h-7 rounded-full object-cover border border-emerald-500/30 flex-shrink-0">
                                @else
                                    <span class="w-7 h-7 rounded-full bg-emerald-500/20 text-emerald-400 font-bold text-xs flex items-center justify-center border border-emerald-500/30 flex-shrink-0">
                                        {{ strtoupper(substr($organization->name, 0, 1)) }}
                                    </span>
                                @endif
                                <span class="archive-play-channel-name text-sm font-semibold text-slate-200 group-hover:text-emerald-400 transition-colors">
                                    {{ $organization->name }}
                                </span>
                            </a>
                            <span class="text-slate-500 font-mono-numeric" aria-hidden="true">·</span>
                            <span class="archive-play-duration text-xs text-slate-400 font-mono-numeric flex-shrink-0">
                                {{ $recording->durationLabel() }}
                            </span>
                        </div>
                    </div>

                    <div class="stage-player stage-rise-delay-2 archive-player surface-card rounded-2xl p-4 sm:p-8 border border-white/10 shadow-2xl backdrop-blur-xl">
                        <div id="stage-wave" class="stage-wave mb-4" aria-hidden="true"></div>

                        <div class="archive-scrub flex items-center gap-3 mb-6" aria-label="Playback progress">
                            <span id="archive-time-current" class="archive-time text-xs font-mono-numeric text-slate-400 min-w-[3rem] text-right">0:00</span>
                            <div class="flex-1 relative flex items-center">
                                <input
                                    id="archive-seek"
                                    class="archive-seek w-full h-1.5 rounded-full appearance-none cursor-pointer bg-white/15 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
                                    type="range"
                                    min="0"
                                    max="0"
                                    value="0"
                                    step="0.1"
                                    aria-label="Seek in recording"
                                    disabled
                                >
                            </div>
                            <span id="archive-time-duration" class="archive-time text-xs font-mono-numeric text-slate-400 min-w-[3rem]">{{ $recording->durationLabel() !== '—' ? $recording->durationLabel() : '0:00' }}</span>
                        </div>

                        <div class="stage-transport archive-transport flex items-center justify-center gap-4 sm:gap-6">
                            <button type="button" id="btn-skip-back" class="stage-transport-btn p-2.5 rounded-full text-slate-300 hover:text-white hover:bg-white/10 transition-colors" aria-label="Back 15 seconds" title="−15s">
                                <svg viewBox="0 0 24 24" class="w-6 h-6 fill-current" aria-hidden="true"><path d="M11.99 5V1l-5 5 5 5V7c3.31 0 6 2.69 6 6s-2.69 6-6 6-6-2.69-6-6h-2c0 4.42 3.58 8 8 8s8-3.58 8-8-3.58-8-8-8zm-1.06 8.63 2.53 1.53-.75 1.3-3.19-1.92V8.89h1.5v4.74z"/></svg>
                            </button>

                            <div id="stage-play-shell" class="player-breath rounded-full p-1">
                                <button type="button" id="btn-play" class="stage-play w-14 h-14 sm:w-16 sm:h-16 rounded-full bg-emerald-500 hover:bg-emerald-400 text-zinc-950 font-bold flex items-center justify-center shadow-lg shadow-emerald-500/25 transition-all transform hover:scale-105 active:scale-95" aria-label="Play">
                                    <svg viewBox="0 0 24 24" class="w-7 h-7 fill-current ml-0.5" aria-hidden="true"><path d="M8 5.14v13.72a1 1 0 0 0 1.5.86l11-6.86a1 1 0 0 0 0-1.72l-11-6.86a1 1 0 0 0-1.5.86z"/></svg>
                                </button>
                            </div>

                            <button type="button" id="btn-skip-forward" class="stage-transport-btn p-2.5 rounded-full text-slate-300 hover:text-white hover:bg-white/10 transition-colors" aria-label="Forward 15 seconds" title="+15s">
                                <svg viewBox="0 0 24 24" class="w-6 h-6 fill-current" aria-hidden="true"><path d="M12 5V1l5 5-5 5V7c-3.31 0-6 2.69-6 6s2.69 6 6 6 6-2.69 6-6h2c0 4.42-3.58 8-8 8s-8-3.58-8-8 3.58-8 8-8zm1.09 8.63V8.89h-1.5v4.65l-3.19 1.92.75 1.3 2.94-1.78z"/></svg>
                            </button>

                            <button type="button" id="btn-playback-speed" class="archive-speed-btn px-2.5 py-1 rounded-lg bg-white/10 hover:bg-white/15 text-white font-mono-numeric text-xs font-semibold transition-colors border border-white/10" aria-label="Playback speed 1x">
                                1×
                            </button>
                        </div>

                        <div class="archive-volume flex items-center justify-center gap-2.5 mt-6 pt-4 border-t border-white/10 max-w-xs mx-auto" aria-label="Volume">
                            <button type="button" id="btn-volume" class="stage-transport-btn text-slate-400 hover:text-white p-1 rounded transition-colors" aria-label="Mute" title="Mute">
                                <svg class="icon-volume w-5 h-5 fill-current" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10v4h4l5 4V6L7 10H3zm13.5 2a3.5 3.5 0 0 0-1.8-3.1v6.2A3.5 3.5 0 0 0 16.5 12zM14 4.7v2.1a5.5 5.5 0 0 1 0 10.4v2.1a7.5 7.5 0 0 0 0-14.6z"/></svg>
                                <svg class="icon-muted hidden w-5 h-5 fill-current" viewBox="0 0 24 24" aria-hidden="true"><path d="M16.5 12a3.5 3.5 0 0 0-1.8-3.1v2.36l1.75 1.75c.03-.33.05-.67.05-1.01zm2.5 0c0 .94-.2 1.82-.54 2.64l1.51 1.51A8.8 8.8 0 0 0 21 12c0-3.53-2.04-6.55-5-7.97v2.21A5.5 5.5 0 0 1 19 12zM4.27 3 3 4.27 7.73 9H3v6h4l5 5v-6.73l4.25 4.25c-.67.52-1.42.93-2.25 1.18v2.14a8.94 8.94 0 0 0 3.69-1.81L19.73 21 21 19.73l-9-9L4.27 3zM12 4 9.91 6.09 12 8.18V4z"/></svg>
                            </button>
                            <input
                                id="archive-volume"
                                class="archive-volume-slider w-28 h-1.5 rounded-full appearance-none bg-white/15 cursor-pointer"
                                type="range"
                                min="0"
                                max="1"
                                step="0.01"
                                value="1"
                                aria-label="Volume level"
                            >
                        </div>

                        <audio id="stream-audio" class="sr-only" playsinline preload="auto"></audio>
                        <p id="stream-status" class="stage-status-line text-center text-xs text-slate-400 mt-3 font-mono-numeric">Press play to listen</p>
                    </div>

                    <div
                        id="archive-root"
                        data-src="{{ $fileUrl }}"
                        data-gallery-url="{{ $recording->event_id ? route('gallery.index', ['stream' => $stream, 'event_id' => $recording->event_id]) : route('gallery.index', $stream) }}"
                        @if ($recording->durationSeconds() !== null)
                            data-duration-seconds="{{ $recording->durationSeconds() }}"
                        @endif
                        class="hidden"
                    ></div>

                    @if ($moreRecordings->isNotEmpty())
                        <div class="archive-more-section surface-card rounded-2xl p-6 sm:p-7 border border-white/10 mt-8 shadow-xl">
                            <div class="flex items-center justify-between mb-4">
                                <h2 class="text-sm sm:text-base font-bold text-white">More podcasts from {{ $organization->name }}</h2>
                                <a href="{{ $organization->channelUrl() }}" class="text-xs font-semibold text-emerald-400 hover:text-emerald-300">Channel archive &rarr;</a>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                @foreach ($moreRecordings as $rec)
                                    <a href="{{ route('archive.play', $rec) }}" class="flex items-center gap-3 p-3 rounded-xl bg-white/5 hover:bg-white/10 border border-white/5 hover:border-white/10 transition-all group">
                                        <div class="w-9 h-9 rounded-lg bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 border border-emerald-500/30">
                                            <svg viewBox="0 0 24 24" class="w-4 h-4 fill-current ml-0.5" aria-hidden="true"><path d="M8 5.14v13.72a1 1 0 0 0 1.5.86l11-6.86a1 1 0 0 0 0-1.72l-11-6.86a1 1 0 0 0-1.5.86z"/></svg>
                                        </div>
                                        <div class="min-w-0 flex-1">
                                            <h3 class="text-xs sm:text-sm font-semibold text-white truncate group-hover:text-emerald-400 transition-colors">{{ $rec->displayTitle() }}</h3>
                                            <p class="text-[11px] text-slate-400 font-mono-numeric">{{ $rec->durationLabel() }} · {{ \App\Support\LocalTime::format($rec->occurredAt(), 'M j, Y') }}</p>
                                        </div>
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>

                @if (!empty($galleryImages) && $galleryImages->isNotEmpty())
                    <aside class="archive-play-gallery mt-8 stage-rise-delay-2" aria-label="Live gallery">
                        <section class="portal-card portal-gallery archive-gallery-card surface-card rounded-2xl p-6 border border-white/10" aria-label="Service gallery">
                            <div class="portal-section-head portal-section-head--side mb-4">
                                <h2 class="text-sm sm:text-base font-bold text-white">Event photos</h2>
                                <p class="text-xs text-slate-400">Photos & video reels · tap to open</p>
                            </div>
                            <div class="portal-gallery-grid" id="gallery-grid">
                                @include('partials.gallery-items', [
                                    'galleryImages' => $galleryImages,
                                    'emptyMessage' => 'No photos or video reels yet from this service.',
                                ])
                            </div>
                        </section>
                    </aside>
                @endif
            </div>
        </div>
    </div>
@endsection

@section('whatsapp_widget')
    <x-whatsapp-support
        context="listener"
        :organisation="$organization->name"
        :eventTitle="$recording->displayTitle()"
        pageLabel="Podcast: {{ $recording->displayTitle() }}"
    />
@endsection
