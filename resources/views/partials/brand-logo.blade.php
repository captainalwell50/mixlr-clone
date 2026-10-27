@php
    $compact = $compact ?? false;
    $onDark = $onDark ?? false;
    $label = config('app.name', 'Sound Mix Live');
@endphp
<a href="{{ url('/') }}" class="mkt-logo{{ $onDark ? ' mkt-logo-ondark' : '' }}{{ $compact ? ' mkt-logo-compact' : '' }} inline-flex items-center gap-2 text-decoration-none group" aria-label="{{ $label }} home">
    <img
        class="mkt-logo-mark-img shrink-0"
        src="/brand/soundmix-mark.png?v=20260723d"
        alt=""
        width="34"
        height="34"
        decoding="async"
        aria-hidden="true"
    >
    <span class="mkt-logo-word">
        <span class="mkt-logo-primary">Sound Mix</span>
        <span class="mkt-logo-dot" aria-hidden="true"></span>
        <span class="mkt-logo-secondary">Live</span>
    </span>
</a>
