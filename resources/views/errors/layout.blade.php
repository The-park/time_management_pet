{{-- Shared layout for every error page (403/404/419/500/503). Self-contained
     (no @extends) so it renders even when the app's own layout/session/auth
     context blew up — error pages should NEVER fail to render.

     Built on the shared design system (body.app-shell + guest-main/guest-card,
     same as layouts/guest) so an error hit during sign-in no longer teleports
     the user to the retired legacy dark retro-CRT screen. The old browser-
     history "back" button was removed on purpose: on an error page it
     bounces users straight back into a stale/broken form (e.g. the login
     screen of an expired session), which is exactly the confusion this
     layout exists to prevent. --}}
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <script>
            // Night-mode boot: identical to layouts/guest — apply the saved
            // (or system) theme before the first paint so error pages never
            // flash and honour the user's theme choice.
            (() => { try { const m = localStorage.getItem('chrono.theme.v1') || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); if (m === 'dark') document.documentElement.setAttribute('data-theme', 'dark'); } catch {} })();
        </script>
        <title>@yield('title') · {{ config('app.name', 'DayBook') }}</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="app-shell guest-shell">
        {{-- Night-mode toggle, pinned top-right (same as the auth screens). --}}
        <div class="fixed right-4 top-4 z-50">
            <button type="button" data-theme-toggle class="theme-toggle" aria-label="Switch theme">
                <svg class="theme-icon-moon h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z"/></svg>
                <svg class="theme-icon-sun h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z"/></svg>
            </button>
        </div>

        <div class="guest-main">
            <a href="{{ url('/') }}" class="guest-brand">
                <span class="app-brand-icon" aria-hidden="true">D</span>
                <span>DayBook</span>
            </a>
            <div class="guest-card">
                <div class="text-[0.68rem] font-semibold uppercase tracking-[0.25em]" style="color: var(--app-muted);">
                    Error @yield('code')
                </div>
                <h1 class="mt-2 text-2xl font-bold tracking-tight @yield('heading_class', 'text-rose-300')">
                    @yield('heading')
                </h1>
                <p class="mt-3 text-sm leading-relaxed" style="color: var(--app-muted);">
                    @yield('description')
                </p>

                @hasSection('details')
                    <div class="mt-4 rounded-lg border px-4 py-3 text-xs font-mono break-all"
                        style="border-color: var(--app-line); background: #f8fafc; color: var(--app-muted);">
                        @yield('details')
                    </div>
                @endif

                <div class="mt-6 flex flex-wrap gap-3">
                    @auth
                        <a href="{{ url('/') }}"
                            class="rounded-lg px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:opacity-90"
                            style="background: var(--app-accent);">
                            Return to Dashboard
                        </a>
                        <a href="{{ route('history.index') }}"
                            class="rounded-lg border px-5 py-2.5 text-sm font-semibold transition-colors hover:opacity-80"
                            style="border-color: var(--app-line); color: var(--app-ink);">
                            View history
                        </a>
                    @else
                        <a href="{{ url('/') }}"
                            class="rounded-lg px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:opacity-90"
                            style="background: var(--app-accent);">
                            Return home
                        </a>
                        @if (Route::has('login'))
                            <a href="{{ route('login') }}"
                                class="rounded-lg border px-5 py-2.5 text-sm font-semibold transition-colors hover:opacity-80"
                                style="border-color: var(--app-line); color: var(--app-ink);">
                                Log in
                            </a>
                        @endif
                    @endauth
                </div>
            </div>
        </div>
    </body>
</html>
