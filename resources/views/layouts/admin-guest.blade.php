<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <script>
            // Night-mode boot: apply the saved (or system) theme before the
            // first paint so there is no flash. Owned by resources/js/theme.js.
            (() => { try { const m = localStorage.getItem('chrono.theme.v1') || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); if (m === 'dark') document.documentElement.setAttribute('data-theme', 'dark'); } catch {} })();
        </script>
        <title>{{ config('app.name', 'DayBook') }} · Admin</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="app-shell guest-shell admin-guest-shell">
        <div class="fixed right-4 top-4 z-50">
            <button type="button" data-theme-toggle class="theme-toggle" aria-label="Switch theme">
                <svg class="theme-icon-moon h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z"/></svg>
                <svg class="theme-icon-sun h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z"/></svg>
            </button>
        </div>
        <div class="guest-main">
            <div class="guest-brand">
                <span class="app-brand-icon" aria-hidden="true">D</span>
                <div>
                    <div>Admin Console</div>
                    <small>DayBook</small>
                </div>
            </div>

            <div class="guest-card">
                @yield('content')
            </div>

            <p class="guest-note">
                Restricted to authorised personnel. Activity is logged.
            </p>
        </div>
    </body>
</html>
