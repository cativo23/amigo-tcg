@php
    $username = request()->route('username');
    $siteName = config('brand.name'); // the brand, not APP_NAME: the cookie and cache prefixes derive from that
    $pageTitle = isset($title) && $title !== '' ? "{$title} · {$siteName}" : $siteName;
    $pageDescription = $description ?? 'A Pokémon TCG collection, catalogued card by card with live market value.';
    $isActive = fn (string ...$routes) => request()->routeIs(...$routes) ? 'page' : null;
    $registrationOpen = app(\App\Settings\RegistrationSettings::class)->open;
    // Every screen that resolves a $targetUser already computes this via
    // ResolvesPublicCollection::isOwnerViewing() and passes it through
    // layoutData — that ID-based check is the single source of truth for
    // "is this the collector's own page", so the layout must never
    // re-derive its own (username-string) version of the same rule.
    // Screens with no target user (the '/' home page) never pass it, so
    // it defaults closed.
    $isOwner = $isOwner ?? false;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        {{-- Sets data-theme from localStorage before anything else renders,
             so there's no flash of the wrong theme. Absent (never toggled)
             means the prefers-color-scheme block in app.css decides. --}}
        <script>
            (function () {
                var t = localStorage.getItem('amigo-tcg-theme');
                if (t) document.documentElement.setAttribute('data-theme', t);
            })();
        </script>

        <title>{{ $pageTitle }}</title>
        <meta name="description" content="{{ $pageDescription }}">
        <link rel="canonical" href="{{ $canonical ?? url()->current() }}">

        <meta property="og:type" content="website">
        <meta property="og:site_name" content="{{ $siteName }}">
        <meta property="og:title" content="{{ $pageTitle }}">
        <meta property="og:description" content="{{ $pageDescription }}">
        <meta property="og:url" content="{{ $canonical ?? url()->current() }}">
        @isset($ogImage)
            <meta property="og:image" content="{{ $ogImage }}">
            <meta name="twitter:card" content="summary_large_image">
        @else
            <meta name="twitter:card" content="summary">
        @endisset

        {{-- Brand mark as favicon: the Vault Line — a rising sparkline running off
             the ink square's edge into a signal-green node, echoing the app's own
             daily value-tracking chart. --}}
        <link rel="icon" href="data:image/svg+xml,{{ rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect x="1" y="1" width="30" height="30" rx="7" fill="#141412"/><path d="M2 22 L14 24 L26 10" fill="none" stroke="#f2efe6" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/><circle cx="26" cy="10" r="3" fill="#37d17f"/></svg>') }}">

        <link rel="preconnect" href="https://assets.tcgdex.net">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="antialiased" @include('partials.signed-out-mark')>
        <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:z-70 focus:m-2 focus:px-3 focus:py-2" style="background: var(--signal); color: var(--ink)">Skip to content</a>

        <header class="nw-topbar sticky top-0 z-50" x-data="{ mobileNavOpen: false }">
            <div class="nw-wrap flex items-center justify-between gap-4" style="height: 52px">
                <a href="{{ $username ? route('gallery.index', ['username' => $username]) : url('/') }}" class="nw-brand">
                    <svg class="nw-mark" viewBox="0 0 64 32" aria-hidden="true">
                        <polyline points="4,22 16,27 28,15 40,19 52,7" fill="none" stroke="#f2efe6" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/>
                        <circle cx="52" cy="7" r="4.5" fill="#37d17f"/>
                    </svg>
                    {{ config('brand.name') }}
                </a>

                @if ($username)
                    {{-- Desktop only — .nw-nav's own min-width:0/overflow-x:auto
                         lets IT shrink under pressure, but .nw-brand and the
                         button group on the other side don't, so a long right-side
                         label (e.g. "Manage collection") squeezed this to 0 width
                         on real phones instead of just scrolling. Moved below into
                         a hamburger panel rather than fighting for the same row. --}}
                    <div class="hidden sm:block">
                        <nav class="nw-nav" aria-label="Gallery">
                            <a href="{{ route('gallery.index', ['username' => $username]) }}" @if ($isActive('gallery.index', 'gallery.card')) aria-current="page" @endif>Collection</a>
                            <a href="{{ route('gallery.sets', ['username' => $username]) }}" @if ($isActive('gallery.sets', 'gallery.show')) aria-current="page" @endif>Sets</a>
                            <a href="{{ route('gallery.activity', ['username' => $username]) }}" @if ($isActive('gallery.activity')) aria-current="page" @endif>Activity</a>
                        </nav>
                    </div>
                @endif

                <div class="flex items-center gap-2">
                    {{-- Kept out of the hamburger deliberately — a viewer
                         toggling dark/light shouldn't need a menu open to do it. --}}
                    <x-theme-toggle />

                    @if ($isOwner)
                        {{-- Only the collector looking at their OWN page gets this —
                             @auth alone used to show it to any logged-in visitor,
                             linking to THEIR admin area while browsing someone
                             else's collection. "Manage collection" instead of the
                             old "Admin" label: this is "manage my own cards," not
                             a backend/technical destination. $isOwner comes from
                             the component's layoutData, not a re-derived check
                             here — see the @php block above.

                             Desktop-only row placement — the label's own text width
                             plus the brand and hamburger left this row wider than a
                             phone screen with nothing left able to shrink, which blew
                             out the whole page (same min-width:auto trap as .nw-nav
                             above) and pushed the hamburger itself off-screen. Below
                             sm it lives in the mobile nav panel instead. --}}
                        <a href="{{ route('admin.collection.index') }}" class="nw-nav-ghost hidden sm:inline-flex">{{ __('Manage collection') }}</a>
                    @endif

                    @guest
                        <a href="{{ route('login') }}" class="nw-nav-ghost" wire:navigate>{{ __('Log in') }}</a>
                        @if ($registrationOpen)
                            <a href="{{ route('register') }}" class="nw-nav-ghost" wire:navigate>{{ __('Sign up') }}</a>
                        @endif
                    @endguest

                    @if ($username)
                        <button
                            type="button"
                            class="nw-hamburger sm:hidden"
                            @click="mobileNavOpen = ! mobileNavOpen"
                            :aria-expanded="mobileNavOpen.toString()"
                            aria-label="Toggle navigation menu"
                            aria-controls="mobile-gallery-nav"
                        >
                            <svg x-show="! mobileNavOpen" class="h-5 w-5" stroke="currentColor" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                            </svg>
                            <svg x-show="mobileNavOpen" x-cloak class="h-5 w-5" stroke="currentColor" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    @endif
                </div>
            </div>

            @if ($username)
                <nav
                    id="mobile-gallery-nav"
                    x-show="mobileNavOpen"
                    x-cloak
                    x-transition:enter="transition ease-out duration-200"
                    x-transition:enter-start="opacity-0 -translate-y-2"
                    x-transition:enter-end="opacity-100 translate-y-0"
                    x-transition:leave="transition ease-in duration-150"
                    x-transition:leave-start="opacity-100 translate-y-0"
                    x-transition:leave-end="opacity-0 -translate-y-2"
                    class="nw-nav-mobile sm:hidden"
                    aria-label="Gallery"
                >
                    <a href="{{ route('gallery.index', ['username' => $username]) }}" @if ($isActive('gallery.index', 'gallery.card')) aria-current="page" @endif @click="mobileNavOpen = false">Collection</a>
                    <a href="{{ route('gallery.sets', ['username' => $username]) }}" @if ($isActive('gallery.sets', 'gallery.show')) aria-current="page" @endif @click="mobileNavOpen = false">Sets</a>
                    <a href="{{ route('gallery.activity', ['username' => $username]) }}" @if ($isActive('gallery.activity')) aria-current="page" @endif @click="mobileNavOpen = false">Activity</a>
                    @if ($isOwner)
                        <a href="{{ route('admin.collection.index') }}" @click="mobileNavOpen = false">{{ __('Manage collection') }}</a>
                    @endif
                </nav>
            @endif
        </header>

        <div class="nw-main">
            <main id="main" class="nw-grow">
                {{ $slot }}
            </main>

            <footer class="nw-footer">
                <div class="nw-wrap flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <div class="fbrand">{{ config('brand.name') }}</div>
                        Card data, artwork and prices via <a href="https://tcgdex.dev" rel="noopener">tcgdex.dev</a>, refreshed daily.
                        Prices are market references, not appraisals.
                    </div>
                    <div class="sm:text-right sm:max-w-xs">
                        A personal collection archive. Not affiliated with Nintendo, Creatures, GAME FREAK or The Pokémon Company.
                        <div class="mt-2"><a href="{{ route('privacy') }}" wire:navigate>Privacy</a> · <a href="{{ route('terms') }}" wire:navigate>Terms</a></div>
                    </div>
                </div>
            </footer>
        </div>
    </body>
</html>
