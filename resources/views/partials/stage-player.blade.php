<div class="stage-player stage-rise-delay-2">
    <div id="stage-wave" class="stage-wave" aria-hidden="true"></div>
    <div class="stage-transport">
        <button type="button" id="btn-volume" class="stage-transport-btn" aria-label="Mute" title="Volume">
            <svg class="icon-volume" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 5 6.5 9H3v6h3.5L11 19V5z"/><path d="M15.5 9a4 4 0 0 1 0 6"/><path d="M18 6.5a7.5 7.5 0 0 1 0 11"/></svg>
            <svg class="icon-muted hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 5 6.5 9H3v6h3.5L11 19V5z"/><path d="m16 10 5 5"/><path d="m21 10-5 5"/></svg>
        </button>
        <div id="stage-play-shell" class="player-breath rounded-full">
            <button type="button" id="btn-play" class="stage-play" aria-label="Play" @if(! empty($disabled)) disabled @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5.14v13.72a1 1 0 0 0 1.5.86l11-6.86a1 1 0 0 0 0-1.72l-11-6.86a1 1 0 0 0-1.5.86z"/></svg>
            </button>
        </div>
        <button type="button" id="btn-wave-toggle" class="stage-transport-btn is-on" aria-label="Toggle visualizer" aria-pressed="true" title="Visualizer">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M4 10h2v8H4v-8zm5-6h2v14H9V4zm5 3h2v11h-2V7zm5 4h2v7h-2v-7z"/></svg>
        </button>
    </div>
    <div class="stage-volume-dock hidden sm:flex items-center justify-center gap-2 max-w-[12rem] mx-auto mt-2.5 opacity-80 hover:opacity-100 transition-opacity" aria-label="Volume">
        <input
            id="stage-volume"
            class="archive-volume-slider"
            type="range"
            min="0"
            max="1"
            step="0.01"
            value="1"
            aria-label="Volume level"
        >
    </div>
    <audio id="stream-audio" class="sr-only" playsinline></audio>
    <p id="stream-status" class="stage-status-line">{{ $status ?? 'Connecting…' }}</p>
</div>
