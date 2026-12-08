<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#10b981">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="apple-touch-icon" href="/icons/icon-192.png">
    <title>@yield('title', config('app.name', 'Sound Mix Live'))</title>
    @include('partials.theme-head')
    @vite(['resources/css/app.css', 'resources/js/pwa.js'])
    @yield('vite')
</head>
<body class="app-shell min-h-screen bg-[var(--app-bg)] font-sans text-[var(--app-text)] antialiased selection:bg-emerald-500 selection:text-white flex flex-col justify-between">
    <div>
        <!-- TOP NAVIGATION BAR -->
        <nav class="app-nav sticky top-0 z-40 border-b border-[var(--app-border)] bg-[var(--surface-glass)] backdrop-blur-md transition-colors">
            <div class="mx-auto flex max-w-7xl items-center justify-between gap-4 px-4 py-2.5 sm:py-3 sm:px-6 lg:px-8">
                <!-- Brand Logo -->
                <div class="flex items-center gap-6">
                    @include('partials.brand-logo', ['compact' => true, 'onDark' => false])

                    <!-- Desktop Primary Navigation -->
                    <div class="hidden md:flex items-center gap-1 text-sm font-medium">
                        <a href="{{ route('discover') }}" class="px-3 py-1.5 rounded-lg transition {{ request()->routeIs('discover') ? 'text-emerald-600 dark:text-emerald-400 font-semibold bg-emerald-500/10' : 'text-slate-600 hover:text-slate-900 dark:text-zinc-400 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-zinc-800/60' }}">
                            Discover
                        </a>
                        <a href="{{ route('archive.index') }}" class="px-3 py-1.5 rounded-lg transition {{ request()->routeIs('archive.*') ? 'text-emerald-600 dark:text-emerald-400 font-semibold bg-emerald-500/10' : 'text-slate-600 hover:text-slate-900 dark:text-zinc-400 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-zinc-800/60' }}">
                            Podcasts
                        </a>
                        <a href="{{ route('digital-library.home') }}" class="px-3 py-1.5 rounded-lg transition {{ request()->routeIs('digital-library.*') ? 'text-emerald-600 dark:text-emerald-400 font-semibold bg-emerald-500/10' : 'text-slate-600 hover:text-slate-900 dark:text-zinc-400 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-zinc-800/60' }}">
                            Digital Library
                        </a>
                        <a href="{{ route('how-it-works') }}" class="px-3 py-1.5 rounded-lg transition text-slate-600 hover:text-slate-900 dark:text-zinc-400 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-zinc-800/60">
                            How it works
                        </a>
                    </div>
                </div>

                <!-- Central Search Bar (Desktop) -->
                <div class="hidden lg:flex flex-1 max-w-sm mx-4 {{ request()->routeIs('discover') ? '!hidden' : '' }}">
                    <form action="{{ route('discover') }}" method="GET" class="w-full relative" role="search">
                        <label for="consumer-search-input" class="sr-only">Search</label>
                        <div class="relative w-full">
                            <span class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none text-slate-400 dark:text-zinc-500">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                                </svg>
                            </span>
                            <input
                                id="consumer-search-input"
                                type="search"
                                name="q"
                                value="{{ request('q') }}"
                                placeholder="Search live audio, podcasts..."
                                class="w-full pl-9 pr-3 py-1.5 text-xs rounded-lg border border-slate-200 dark:border-zinc-800 bg-white/90 dark:bg-zinc-900/90 text-slate-900 dark:text-zinc-100 placeholder-slate-400 dark:placeholder-zinc-500 transition focus:outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20"
                            >
                        </div>
                    </form>
                </div>

                <!-- Right Actions: My Library, Auth, Mobile Toggle -->
                <div class="flex items-center gap-2 sm:gap-3">
                    <a href="{{ route('my-library') }}" class="hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-medium text-slate-600 hover:text-slate-900 dark:text-zinc-400 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-zinc-800/60 transition" title="My Library">
                        <svg class="h-4 w-4 text-slate-400 dark:text-zinc-500" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.042A8.967 8.967 0 0 0 6 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 0 1 6 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 0 1 6-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0 0 18 18a8.967 8.967 0 0 0-6 2.292m0-14.25v14.25" />
                        </svg>
                        <span>My Library</span>
                    </a>

                    @auth
                        <!-- Authenticated User Menu Dropdown -->
                        <details class="relative">
                            <summary class="list-none cursor-pointer flex items-center gap-2 rounded-lg border border-[var(--app-border)] bg-[var(--surface-card)] px-2.5 py-1.5 transition hover:bg-[var(--app-hover)] focus:outline-none focus:ring-2 focus:ring-[var(--app-accent)]">
                                <div class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-emerald-500/10 text-[var(--app-accent)] font-bold text-xs ring-1 ring-emerald-500/30">
                                    {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
                                </div>
                                <span class="hidden md:inline-block max-w-[120px] truncate text-xs font-semibold text-[var(--app-text)]">
                                    {{ auth()->user()->name }}
                                </span>
                                <svg class="h-3.5 w-3.5 text-[var(--app-text-muted)]" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                </svg>
                            </summary>

                            <div class="absolute right-0 mt-2 w-64 origin-top-right rounded-xl border border-[var(--app-border-strong)] bg-[var(--surface-elevated)] p-1.5 shadow-xl ring-1 ring-black/5 z-50">
                                <div class="px-3 py-2 border-b border-[var(--app-border)] mb-1">
                                    <div class="text-xs font-semibold text-[var(--app-text)] truncate">{{ auth()->user()->name }}</div>
                                    <div class="text-[11px] text-[var(--app-text-muted)] truncate">{{ auth()->user()->email }}</div>
                                </div>

                                <div class="space-y-0.5 text-xs">
                                    @if(auth()->user()->is_admin)
                                        <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-2 px-3 py-2 rounded-lg text-[var(--app-accent)] font-semibold hover:bg-[var(--app-hover)]">
                                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" />
                                            </svg>
                                            Admin Console
                                        </a>
                                    @elseif(auth()->user()->organizations()->exists())
                                        <a href="{{ route('creator.home') }}" class="flex items-center gap-2 px-3 py-2 rounded-lg text-[var(--app-text)] hover:bg-[var(--app-hover)] font-medium">
                                            <svg class="h-4 w-4 text-[var(--app-text-muted)]" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 12 8.954-8.955c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25" />
                                            </svg>
                                            Creator Home
                                        </a>
                                        <a href="{{ route('admin.events.index') }}" class="flex items-center gap-2 px-3 py-2 rounded-lg text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                                            Events
                                        </a>
                                        <a href="{{ route('admin.streams.index') }}" class="flex items-center gap-2 px-3 py-2 rounded-lg text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                                            Streams
                                        </a>
                                        @php
                                            $libraryOrganization = auth()->user()->organizations()->wherePivotIn('role', ['owner', 'admin'])->first();
                                        @endphp
                                        @if ($libraryOrganization)
                                            <a href="{{ route('digital-library.sell.show', $libraryOrganization) }}" class="flex items-center gap-2 px-3 py-2 rounded-lg text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                                                Digital Library Manager
                                            </a>
                                        @endif
                                        @if ($showUpgradeCta ?? false)
                                            <a href="{{ route('billing.plans') }}" class="flex items-center gap-2 px-3 py-2 rounded-lg text-emerald-600 dark:text-emerald-400 font-semibold hover:bg-[var(--app-hover)]">
                                                Upgrade Plan
                                            </a>
                                        @endif
                                    @else
                                        <a href="{{ route('onboarding.show') }}" class="flex items-center gap-2 px-3 py-2 rounded-lg text-[var(--app-accent)] font-semibold hover:bg-[var(--app-hover)]">
                                            Set up channel
                                        </a>
                                    @endif

                                    @if (auth()->user()->affiliateAccount?->canRefer())
                                        <a href="{{ route('affiliate.dashboard') }}" class="flex items-center gap-2 px-3 py-2 rounded-lg text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                                            Partner Dashboard
                                        </a>
                                    @endif

                                    <div class="my-1 border-t border-[var(--app-border)]"></div>

                                    <a href="{{ route('my-library') }}" class="flex items-center gap-2 px-3 py-2 rounded-lg text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                                        My Library
                                    </a>
                                    <a href="{{ route('account.edit') }}" class="flex items-center gap-2 px-3 py-2 rounded-lg text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                                        Account Settings
                                    </a>

                                    <div class="my-1 border-t border-[var(--app-border)]"></div>

                                    <form method="POST" action="{{ route('logout') }}" class="block">
                                        @csrf
                                        <button type="submit" class="w-full text-left flex items-center gap-2 px-3 py-2 rounded-lg text-red-600 dark:text-red-400 hover:bg-red-500/10 font-medium">
                                            Log out
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </details>
                    @else
                        <div class="hidden sm:flex items-center gap-2">
                            <a href="{{ route('login') }}" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-700 hover:text-slate-900 dark:text-zinc-300 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-zinc-800/60 transition">
                                Log in
                            </a>
                            @if (config('app.registration_enabled') && Route::has('register'))
                                <a href="{{ route('register') }}" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-white bg-emerald-600 hover:bg-emerald-500 dark:bg-emerald-500 dark:hover:bg-emerald-400 shadow-sm transition">
                                    Register
                                </a>
                            @endif
                        </div>
                    @endauth

                    @if (\App\Support\WhatsAppSupport::isEnabled())
                        <a href="{{ \App\Support\WhatsAppSupport::url('public', trim($__env->yieldContent('title', '')) ?: null) }}" class="md:hidden inline-flex items-center min-h-9 px-2.5 text-sm font-semibold text-[#0f172a]" target="_blank" rel="noopener noreferrer">Help</a>
                    @endif

                    <!-- Mobile Drawer Toggle Button -->
                    <button
                        type="button"
                        id="app-mobile-menu-toggle"
                        onclick="toggleAppDrawer()"
                        class="md:hidden inline-flex items-center justify-center p-2 rounded-lg text-[var(--app-text-secondary)] hover:text-[var(--app-text)] hover:bg-[var(--app-hover)] focus:outline-none focus:ring-2 focus:ring-[var(--app-accent)]"
                        aria-label="Open mobile navigation"
                        aria-expanded="false"
                    >
                        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
                        </svg>
                    </button>
                </div>
            </div>
        </nav>

        <!-- Breadcrumbs bar if provided -->
        @hasSection('breadcrumbs')
            <div class="border-b border-[var(--app-border)] bg-[var(--surface-card)]">
                <div class="mx-auto max-w-7xl px-4 py-2 text-xs text-[var(--app-text-muted)] flex items-center gap-2">
                    @yield('breadcrumbs')
                </div>
            </div>
        @endif

        <!-- Mobile Drawer Backdrop & Drawer Menu -->
        <div id="app-drawer-backdrop" class="fixed inset-0 z-50 bg-black/60 backdrop-blur-sm hidden opacity-0 transition-opacity duration-200 md:hidden" onclick="closeAppDrawer()"></div>

        <div id="app-mobile-drawer" class="fixed top-0 right-0 bottom-0 z-50 w-full max-w-xs bg-[var(--surface-card)] border-l border-[var(--app-border)] shadow-2xl transform translate-x-full transition-transform duration-200 ease-out flex flex-col md:hidden">
            <div class="flex items-center justify-between p-4 border-b border-[var(--app-border)]">
                <div class="font-display font-bold text-base text-[var(--app-text)]">
                    Sound Mix <span class="text-[var(--app-accent)]">Live</span>
                </div>
                <button
                    type="button"
                    class="p-2 rounded-lg text-[var(--app-text-muted)] hover:text-[var(--app-text)] hover:bg-[var(--app-hover)]"
                    aria-label="Close navigation"
                    onclick="closeAppDrawer()"
                >
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <div class="flex-1 overflow-y-auto px-4 py-4 space-y-4">
                @unless (request()->routeIs('discover'))
                <form action="{{ route('discover') }}" method="GET" class="w-full relative" role="search">
                    <input
                        type="search"
                        name="q"
                        value="{{ request('q') }}"
                        placeholder="Search audio, podcasts..."
                        class="w-full pl-3 pr-3 py-2 text-xs rounded-lg border border-[var(--app-input-border)] bg-[var(--app-input-bg)] text-[var(--app-text)] placeholder-[var(--app-text-muted)] focus:outline-none focus:border-[var(--app-accent)]"
                    >
                </form>
                @endunless

                <!-- Navigation Links -->
                <div class="space-y-1">
                    <a href="{{ route('discover') }}" class="flex items-center px-3 py-2 rounded-lg text-sm font-medium {{ request()->routeIs('discover') ? 'bg-emerald-500/10 text-[var(--app-accent)] font-semibold' : 'text-[var(--app-text)] hover:bg-[var(--app-hover)]' }}">
                        Discover Live
                    </a>
                    <a href="{{ route('archive.index') }}" class="flex items-center px-3 py-2 rounded-lg text-sm font-medium {{ request()->routeIs('archive.*') ? 'bg-emerald-500/10 text-[var(--app-accent)] font-semibold' : 'text-[var(--app-text)] hover:bg-[var(--app-hover)]' }}">
                        Podcasts
                    </a>
                    <a href="{{ route('digital-library.home') }}" class="flex items-center px-3 py-2 rounded-lg text-sm font-medium {{ request()->routeIs('digital-library.*') ? 'bg-emerald-500/10 text-[var(--app-accent)] font-semibold' : 'text-[var(--app-text)] hover:bg-[var(--app-hover)]' }}">
                        Digital Library
                    </a>
                    <a href="{{ route('my-library') }}" class="flex items-center px-3 py-2 rounded-lg text-sm font-medium {{ request()->routeIs('my-library') ? 'bg-emerald-500/10 text-[var(--app-accent)] font-semibold' : 'text-[var(--app-text)] hover:bg-[var(--app-hover)]' }}">
                        My Library
                    </a>
                    <a href="{{ route('how-it-works') }}" class="flex items-center px-3 py-2 rounded-lg text-sm font-medium text-[var(--app-text)] hover:bg-[var(--app-hover)]">
                        How it works
                    </a>
                    <a href="{{ route('downloads') }}" class="flex items-center px-3 py-2 rounded-lg text-sm font-medium text-[var(--app-text)] hover:bg-[var(--app-hover)]">
                        Download Apps
                    </a>
                </div>

                <!-- Account / Console Zone -->
                <div class="pt-4 border-t border-[var(--app-border)] space-y-1">
                    @auth
                        <div class="px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-[var(--app-text-muted)]">
                            Console &amp; Account
                        </div>
                        @if(auth()->user()->is_admin)
                            <a href="{{ route('admin.dashboard') }}" class="flex items-center px-3 py-2 rounded-lg text-sm font-semibold text-[var(--app-accent)] hover:bg-[var(--app-hover)]">
                                Admin Console
                            </a>
                        @elseif(auth()->user()->organizations()->exists())
                            <a href="{{ route('creator.home') }}" class="flex items-center px-3 py-2 rounded-lg text-sm font-semibold text-[var(--app-text)] hover:bg-[var(--app-hover)]">
                                Creator Home
                            </a>
                            <a href="{{ route('admin.events.index') }}" class="flex items-center px-3 py-2 rounded-lg text-sm text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                                Events
                            </a>
                            <a href="{{ route('admin.streams.index') }}" class="flex items-center px-3 py-2 rounded-lg text-sm text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                                Streams
                            </a>
                            @php
                                $libraryOrgMob = auth()->user()->organizations()->wherePivotIn('role', ['owner', 'admin'])->first();
                            @endphp
                            @if ($libraryOrgMob)
                                <a href="{{ route('digital-library.sell.show', $libraryOrgMob) }}" class="flex items-center px-3 py-2 rounded-lg text-sm text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                                    Digital Library
                                </a>
                            @endif
                            @if ($showUpgradeCta ?? false)
                                <a href="{{ route('billing.plans') }}" class="flex items-center px-3 py-2 rounded-lg text-sm text-emerald-600 dark:text-emerald-400 font-semibold hover:bg-[var(--app-hover)]">
                                    Upgrade
                                </a>
                            @endif
                        @else
                            <a href="{{ route('onboarding.show') }}" class="flex items-center px-3 py-2 rounded-lg text-sm font-semibold text-[var(--app-accent)] hover:bg-[var(--app-hover)]">
                                Set up channel
                            </a>
                        @endif

                        @if (auth()->user()->affiliateAccount?->canRefer())
                            <a href="{{ route('affiliate.dashboard') }}" class="flex items-center px-3 py-2 rounded-lg text-sm text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                                Partner Dashboard
                            </a>
                        @endif

                        <a href="{{ route('account.edit') }}" class="flex items-center px-3 py-2 rounded-lg text-sm text-[var(--app-text-secondary)] hover:bg-[var(--app-hover)]">
                            Account Settings
                        </a>

                        <form method="POST" action="{{ route('logout') }}" class="pt-2">
                            @csrf
                            <button type="submit" class="w-full text-left flex items-center px-3 py-2 rounded-lg text-sm text-red-600 dark:text-red-400 hover:bg-red-500/10 font-medium">
                                Log out
                            </button>
                        </form>
                    @else
                        <a href="{{ route('login') }}" class="btn-secondary w-full justify-center mb-2">
                            Log in
                        </a>
                        @if (config('app.registration_enabled') && Route::has('register'))
                            <a href="{{ route('register') }}" class="btn-primary w-full justify-center">
                                Register
                            </a>
                        @endif
                    @endauth
                </div>
            </div>
        </div>

        <script>
            function toggleAppDrawer() {
                var backdrop = document.getElementById('app-drawer-backdrop');
                var drawer = document.getElementById('app-mobile-drawer');
                if (!drawer || !backdrop) return;
                var isOpen = !drawer.classList.contains('translate-x-full');
                if (isOpen) {
                    closeAppDrawer();
                } else {
                    backdrop.classList.remove('hidden');
                    setTimeout(function() {
                        backdrop.classList.remove('opacity-0');
                        drawer.classList.remove('translate-x-full');
                    }, 10);
                    document.body.style.overflow = 'hidden';
                }
            }
            function closeAppDrawer() {
                var backdrop = document.getElementById('app-drawer-backdrop');
                var drawer = document.getElementById('app-mobile-drawer');
                if (!drawer || !backdrop) return;
                backdrop.classList.add('opacity-0');
                drawer.classList.add('translate-x-full');
                setTimeout(function() {
                    backdrop.classList.add('hidden');
                    document.body.style.overflow = '';
                }, 200);
            }
        </script>

        <!-- MAIN CONTENT CONTAINER -->
        <main class="@yield('main_class', 'console mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 py-8')">
            @if (session('status'))
                <div class="mb-6 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">
                    {{ session('status') }}
                </div>
            @endif

            @if ($errors->any())
                <div class="mb-6 rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-800 dark:text-red-200">
                    <ul class="list-inside list-disc space-y-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @yield('content')
        </main>
    </div>

    @unless (View::hasSection('no_footer'))
        <!-- Consumer Experience Footer -->
        <footer class="mt-20 border-t border-[var(--app-border)] bg-[var(--app-surface)] text-[var(--app-text-muted)] text-xs py-10 transition-colors">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 flex flex-col md:flex-row items-center justify-between gap-6">
                <div class="flex items-center gap-3">
                    <img src="/brand/soundmix-mark.png?v=20260723d" alt="" width="24" height="24" class="opacity-80">
                    <span class="font-semibold text-[var(--app-text)]">Sound Mix Live</span>
                    <span class="text-[var(--app-border-strong)]">|</span>
                    <span class="text-[var(--app-text-secondary)]">Broadcast & Audio Experience Platform</span>
                </div>
                <div class="flex flex-wrap items-center gap-6">
                    <a href="{{ route('discover') }}" class="text-[var(--app-text-secondary)] hover:text-[var(--app-text)] transition">Discover</a>
                    <a href="{{ route('archive.index') }}" class="text-[var(--app-text-secondary)] hover:text-[var(--app-text)] transition">Podcasts</a>
                    <a href="{{ route('digital-library.home') }}" class="text-[var(--app-text-secondary)] hover:text-[var(--app-text)] transition">Digital Library</a>
                    <a href="{{ route('how-it-works') }}" class="text-[var(--app-text-secondary)] hover:text-[var(--app-text)] transition">How it works</a>
                    <a href="{{ route('downloads') }}" class="text-[var(--app-text-secondary)] hover:text-[var(--app-text)] transition">Mobile Apps</a>
                </div>
                <div>
                    <span class="text-[var(--app-text-secondary)]">&copy; {{ date('Y') }} SoundMix Live</span>
                </div>
            </div>
        </footer>
    @endunless

    <!-- Mini-player Persistent Dock Zone -->
    <div id="persistent-audio-dock" class="fixed bottom-0 left-0 right-0 z-30 pointer-events-none empty:hidden">
        {{-- Mini player attaches here if active --}}
    </div>

    @hasSection('whatsapp_widget')
        @yield('whatsapp_widget')
    @else
        @php
            $isAffiliate = request()->routeIs('affiliate.*') || request()->is('affiliate*');
            $waContext = $isAffiliate ? 'affiliate' : (auth()->check() ? 'authenticated' : 'public');
            $waPageTitle = trim($__env->yieldContent('title', ''));
        @endphp
        <x-whatsapp-support :context="$waContext" :pageLabel="$waPageTitle ?: null" />
    @endif
</body>
</html>
