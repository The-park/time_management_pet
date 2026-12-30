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
        <title>@hasSection('page_title')@yield('page_title') · @endif{{ config('app.name', 'DayBook') }}</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="app-shell guest-shell">
        {{-- Night-mode toggle, pinned top-right on auth screens. --}}
        <div class="fixed right-4 top-4 z-50">
            <button type="button" data-theme-toggle class="theme-toggle" aria-label="Switch theme">
                <svg class="theme-icon-moon h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z"/></svg>
                <svg class="theme-icon-sun h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z"/></svg>
            </button>
        </div>
        {{-- Clean, accessible authentication layout. --}}
        <div class="guest-main">
            <a href="/" class="guest-brand">
                <span class="app-brand-icon" aria-hidden="true">D</span>
                <span>DayBook</span>
            </a>
            <div class="guest-card">
                @yield('content')
            </div>
        </div>

        {{-- Session-flash toast pickup. Mirrors the same mechanism in
             layouts/app.blade.php so a controller can simply
             ->with('toast', '…') and have it surface on the auth pages too.
             Used by the logout flow ("You've been logged out…"). --}}
        @if (session('status') || session('toast'))
            @php($toastMessage = session('toast') ?? match (session('status')) {
                'verification-link-sent' => 'A new verification link has been sent.',
                'profile-information-updated' => 'Profile updated.',
                'password-updated' => 'Password updated.',
                default => null,
            })
            @if ($toastMessage)
                <div data-toast-from-server data-toast-message="{{ $toastMessage }}" class="hidden"></div>
            @endif
        @endif

        <div id="toast_stack" aria-live="polite" aria-atomic="false"
            class="fixed inset-x-0 bottom-6 z-50 pointer-events-none flex flex-col items-center gap-2 px-4"></div>

        <script>
            // Minimal toast renderer — kept inline so guest pages don't
            // depend on the layout's larger script bundle. Same DOM contract
            // as layouts/app's renderer so the toast styling stays identical.
            (() => {
                const stack = document.getElementById('toast_stack');
                if (!stack) return;
                const TONES = {
                    info:    'border-slate-700 bg-slate-900/95 text-slate-100',
                    success: 'border-emerald-500/40 bg-emerald-900/40 text-emerald-100',
                    warn:    'border-amber-500/40 bg-amber-900/40 text-amber-100',
                    error:   'border-rose-500/40 bg-rose-900/40 text-rose-100',
                };
                const showToast = (message, { tone = 'info', duration = 4200 } = {}) => {
                    if (!message) return;
                    const t = document.createElement('div');
                    t.className =
                        'chrono-toast pointer-events-auto rounded-xl border px-4 py-2 text-sm shadow-2xl backdrop-blur-sm max-w-sm ' +
                        (TONES[tone] || TONES.info);
                    t.textContent = message;
                    stack.appendChild(t);
                    setTimeout(() => {
                        t.classList.add('is-leaving');
                        t.addEventListener('animationend', () => t.remove(), { once: true });
                    }, duration);
                };
                window.showToast = showToast;
                document.querySelectorAll('[data-toast-from-server]').forEach((el) => {
                    const msg = el.dataset.toastMessage;
                    if (msg) showToast(msg, { tone: 'info', duration: 5000 });
                });
            })();
        </script>
    </body>
</html>
