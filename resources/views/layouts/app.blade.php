<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <script>
            // Night-mode boot: apply the saved (or system) theme before the
            // first paint so there is no flash. Owned by resources/js/theme.js.
            (() => { try { const m = localStorage.getItem('chrono.theme.v1') || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); if (m === 'dark') document.documentElement.setAttribute('data-theme', 'dark'); } catch {} })();
        </script>
        <title>@hasSection('page_title')@yield('page_title') · @endif{{ config('app.name', 'DayBook') }}</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
        <script>
            window.ChronoAuth = {
                isAuthenticated: @json(auth()->check()),
                userId: @json(auth()->id()),
                loginUrl: @json(route('login')),
                registerUrl: @json(route('register')),
                sessionLifetimeMs: @json(max(1, (int) config('session.lifetime', 120)) * 60 * 1000),
            };
        </script>
        @auth
            @php
                // Use the same serializer/revision/tombstone contract as the
                // HTTP snapshot endpoint. Live countdowns never leave the
                // browser; pending local mutations are replayed below.
                $serverSnapshot = app(\App\Services\TimeBlockSyncService::class)
                    ->snapshot(auth()->user());
                $serverBlocks = $serverSnapshot['blocks'];
                $serverRevision = $serverSnapshot['revision'];
                $serverDeletions = $serverSnapshot['deletions'];
            @endphp
            <script>
                // Hydrate the local cache before page-specific scripts run.
                // Server records are the baseline; live timers and durable
                // pending mutations are then replayed over that baseline.
                (() => {
                    const KEY = 'chrono.timeBlocks.v1';
                    const SYNC_KEY = 'chrono.timeBlocksSync.v2';
                    const server = @json($serverBlocks);
                    const serverRevision = @json((int) $serverRevision);
                    const serverDeletions = @json($serverDeletions);
                    const USER_ID = @json((string) auth()->id());
                    const USER_CREATED_AT = @json(auth()->user()?->created_at?->toIso8601String());
                    const OWNER_KEY = 'chrono.localOwner.v1';
                    window.ChronoBlockSyncKey = SYNC_KEY;
                    const USER_SCOPED_EXACT_KEYS = [
                        KEY,
                        SYNC_KEY,
                        'chrono.predict.v1',
                        'chrono.predictFeedback.v1',
                        'chrono.customCountdown.v1',
                        'chrono.hourlyPrompt.v1',
                        'chrono.hourlyPromptFocus.v1',
                        'chrono.longrangePanelOpen.v1',
                    ];
                    const USER_SCOPED_PREFIXES = [
                        'chrono.todayGoal.',
                        'chrono.todayGoals.v2.',
                    ];

                    const removeUserScopedLocalData = () => {
                        for (const key of USER_SCOPED_EXACT_KEYS) {
                            try { localStorage.removeItem(key); } catch {}
                        }
                        try {
                            for (let i = localStorage.length - 1; i >= 0; i--) {
                                const key = localStorage.key(i);
                                if (!key) continue;
                                if (USER_SCOPED_PREFIXES.some(prefix => key.startsWith(prefix))) {
                                    localStorage.removeItem(key);
                                }
                            }
                        } catch {}
                    };
                    window.ChronoClearUserLocalData = removeUserScopedLocalData;
                    const hasUserScopedLocalData = () => {
                        try {
                            if (USER_SCOPED_EXACT_KEYS.some(key => localStorage.getItem(key) !== null)) return true;
                            for (let i = 0; i < localStorage.length; i++) {
                                const key = localStorage.key(i);
                                if (key && USER_SCOPED_PREFIXES.some(prefix => key.startsWith(prefix))) return true;
                            }
                        } catch {}
                        return false;
                    };
                    const isNewAccount = (() => {
                        if (!USER_CREATED_AT) return false;
                        const created = new Date(USER_CREATED_AT);
                        if (Number.isNaN(created.getTime())) return false;
                        return Date.now() - created.getTime() < 7 * 24 * 60 * 60 * 1000;
                    })();

                    try {
                        const owner = localStorage.getItem(OWNER_KEY);
                        if (owner && owner !== USER_ID) {
                            removeUserScopedLocalData();
                        } else if (!owner && isNewAccount && server.length === 0 && hasUserScopedLocalData()) {
                            removeUserScopedLocalData();
                        }
                        localStorage.setItem(OWNER_KEY, USER_ID);
                    } catch {}

                    window.ChronoBlocksHydrated = false;
                    window.ChronoHydrationError = null;
                    let local = [];
                    let syncState = { revision: serverRevision, pending: [] };
                    let readable = true;
                    try {
                        const raw = localStorage.getItem(KEY);
                        local = raw ? (JSON.parse(raw) || []) : [];
                        if (!Array.isArray(local)) local = [];
                        const rawSync = localStorage.getItem(SYNC_KEY);
                        if (rawSync) {
                            const parsedSync = JSON.parse(rawSync);
                            if (parsedSync && Number.isInteger(parsedSync.revision) && Array.isArray(parsedSync.pending)) {
                                syncState = parsedSync;
                            }
                        }
                    } catch {
                        readable = false;
                    }

                    syncState.pending = (syncState.pending || []).filter((op) =>
                        op && ((op.type === 'delete' && typeof op.id === 'string')
                            || (op.type === 'upsert' && op.block?.status === 'completed' && typeof op.block?.id === 'string'))
                    );
                    if (syncState.pending.length === 0) syncState.revision = serverRevision;
                    if (!Number.isInteger(syncState.revision) || syncState.revision < 0) syncState.revision = 0;

                    const deleted = new Set(serverDeletions);
                    window.ChronoServerBlockIds = new Set(server.map((block) => block.id));
                    window.ChronoServerDeletionIds = deleted;
                    const byId = new Map();
                    for (const block of server) byId.set(block.id, block);
                    for (const id of deleted) byId.delete(id);
                    for (const block of local) {
                        if (!block || typeof block.id !== 'string') continue;
                        const live = block.status === 'active' || block.status === 'paused';
                        if (live) byId.set(block.id, block);
                        else if (!byId.has(block.id) && !deleted.has(block.id)) byId.set(block.id, block);
                    }
                    for (const op of syncState.pending) {
                        if (op.type === 'delete') byId.delete(op.id);
                        else byId.set(op.block.id, op.block);
                    }
                    const merged = [...byId.values()];

                    try {
                        if (!readable) throw new Error('Local storage is unreadable');
                        if (merged.length === 0) localStorage.removeItem(KEY);
                        else localStorage.setItem(KEY, JSON.stringify(merged));
                        localStorage.setItem(SYNC_KEY, JSON.stringify(syncState));

                        const verifiedBlocks = JSON.parse(localStorage.getItem(KEY) || '[]');
                        const verifiedSync = JSON.parse(localStorage.getItem(SYNC_KEY) || 'null');
                        if (JSON.stringify(verifiedBlocks) !== JSON.stringify(merged)
                            || !verifiedSync || verifiedSync.revision !== syncState.revision) {
                            throw new Error('Local storage verification failed');
                        }
                        window.ChronoBlocksHydrated = true;
                    } catch {
                        window.ChronoHydrationError = 'Browser storage is unavailable. Changes cannot be saved safely.';
                    }
                })();
            </script>
            <script>
                (() => {
                    const SESSION_END_KEY = 'chrono.sessionEnded.v1';
                    const IDLE_TIMEOUT_MS = Math.max(
                        60 * 1000,
                        Number(window.ChronoAuth?.sessionLifetimeMs) || 120 * 60 * 1000,
                    );
                    let endingSession = false;
                    let lastActivityAt = Date.now();
                    let idleTimer = null;

                    const broadcastSessionEnd = () => {
                        try {
                            localStorage.setItem(SESSION_END_KEY, JSON.stringify({
                                userId: String(window.ChronoAuth?.userId || ''),
                                at: Date.now(),
                            }));
                        } catch {}
                    };

                    const endExpiredSession = ({ broadcast = true } = {}) => {
                        if (endingSession) return;
                        endingSession = true;
                        if (idleTimer) clearTimeout(idleTimer);
                        if (window.ChronoAuth) window.ChronoAuth.isAuthenticated = false;
                        window.ChronoBlocksHydrated = false;
                        if (broadcast) broadcastSessionEnd();
                        window.ChronoClearUserLocalData?.();
                        window.dispatchEvent(new CustomEvent('chrono:auth:expired'));
                        window.location.reload();
                    };
                    window.ChronoAuthSessionExpired = endExpiredSession;

                    const scheduleIdleLogout = () => {
                        if (endingSession) return;
                        if (idleTimer) clearTimeout(idleTimer);
                        const remaining = Math.max(0, IDLE_TIMEOUT_MS - (Date.now() - lastActivityAt));
                        idleTimer = setTimeout(() => endExpiredSession(), remaining);
                    };
                    const markActivity = () => {
                        if (endingSession) return;
                        lastActivityAt = Date.now();
                        scheduleIdleLogout();
                    };

                    for (const eventName of ['pointerdown', 'keydown', 'input', 'change', 'touchstart']) {
                        document.addEventListener(eventName, markActivity, { passive: true });
                    }
                    window.addEventListener('focus', () => {
                        if (Date.now() - lastActivityAt >= IDLE_TIMEOUT_MS) endExpiredSession();
                        else scheduleIdleLogout();
                    });
                    document.addEventListener('visibilitychange', () => {
                        if (!document.hidden && Date.now() - lastActivityAt >= IDLE_TIMEOUT_MS) endExpiredSession();
                    });
                    window.addEventListener('storage', (event) => {
                        if (event.key !== SESSION_END_KEY || !event.newValue) return;
                        try {
                            const ended = JSON.parse(event.newValue);
                            if (String(ended.userId || '') === String(window.ChronoAuth?.userId || '')) {
                                endExpiredSession({ broadcast: false });
                            }
                        } catch {}
                    });
                    document.addEventListener('submit', (event) => {
                        if (event.target.matches('[data-chrono-logout]')) {
                            broadcastSessionEnd();
                            window.ChronoClearUserLocalData?.();
                        }
                    });
                    scheduleIdleLogout();
                })();
            </script>
        @endauth
        @guest
            @if (session('clear_local_data'))
                <script>
                    (() => {
                        const exact = [
                            'chrono.timeBlocks.v1', 'chrono.timeBlocksSync.v2', 'chrono.localOwner.v1',
                            'chrono.predict.v1', 'chrono.predictFeedback.v1', 'chrono.customCountdown.v1',
                            'chrono.hourlyPrompt.v1', 'chrono.hourlyPromptFocus.v1', 'chrono.longrangePanelOpen.v1',
                        ];
                        const prefixes = ['chrono.todayGoal.', 'chrono.todayGoals.v2.'];
                        try {
                            for (const key of exact) localStorage.removeItem(key);
                            for (let i = localStorage.length - 1; i >= 0; i--) {
                                const key = localStorage.key(i);
                                if (key && prefixes.some((prefix) => key.startsWith(prefix))) {
                                    localStorage.removeItem(key);
                                }
                            }
                        } catch {}
                    })();
                </script>
            @endif
        @endguest
    </head>
    @php($isLanding = auth()->guest() && request()->routeIs('dashboard'))
    <body class="{{ $isLanding ? 'landing-shell' : 'app-shell' }}">
        <div class="min-h-screen relative">
            @if ($isLanding)
                <header class="landing-nav">
                    <div class="landing-nav-inner">
                        <a href="{{ route('dashboard') }}" class="landing-brand" aria-label="DayBook home">
                            <span class="landing-brand-icon" aria-hidden="true">D</span>
                            <span>DayBook</span>
                        </a>
                        <nav class="landing-nav-links" aria-label="Main navigation">
                            <button type="button" data-theme-toggle class="theme-toggle" aria-label="Switch theme">
                                <svg class="theme-icon-moon h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z"/></svg>
                                <svg class="theme-icon-sun h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z"/></svg>
                            </button>
                            <a href="#product">Product</a>
                            <a href="#how-it-works">How it works</a>
                            <a href="{{ route('contact.show') }}">Contact</a>
                            <a href="{{ route('login') }}">Sign in</a>
                            <a href="{{ route('register') }}" class="landing-nav-cta">Register <span aria-hidden="true">→</span></a>
                        </nav>
                    </div>
                </header>
            @else
            <header class="sticky top-0 z-40 app-header backdrop-blur-xl">
                <div class="app-nav-inner flex flex-wrap items-center justify-between">
                    <div class="flex items-center gap-3">
                        <div class="app-brand-icon" aria-hidden="true">D</div>
                        <a href="{{ route('dashboard') }}" class="app-brand">DayBook</a>
                    </div>
                    <nav class="app-nav-links flex flex-wrap items-center justify-end">
                        <button type="button" data-theme-toggle class="theme-toggle" aria-label="Switch theme">
                            <svg class="theme-icon-moon h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z"/></svg>
                            <svg class="theme-icon-sun h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z"/></svg>
                        </button>
                        <a href="{{ route('dashboard') }}" class="hover:text-[var(--chrono-blue)]">Dashboard</a>
                        @auth
                            <a href="{{ route('goals.index') }}" class="hover:text-[var(--chrono-blue)]">Goals</a>
                            <a href="{{ route('tasks.index') }}" class="hover:text-[var(--chrono-blue)]">Tasks</a>
                            <a href="{{ route('revisions.index') }}" class="hover:text-[var(--chrono-blue)]">Revisions</a>
                            <a href="{{ route('labels.index') }}" class="hover:text-[var(--chrono-blue)]">Labels</a>
                            <a href="{{ route('history.index') }}" class="hover:text-[var(--chrono-blue)]">History</a>
                            <a href="{{ route('settings.show') }}" class="hover:text-[var(--chrono-blue)]">Settings</a>
                            <a href="{{ route('contact.show') }}" class="hover:text-[var(--chrono-blue)]">Contact</a>
                            <form method="POST" action="{{ route('logout') }}" data-chrono-logout>
                                @csrf
                                <button type="submit" class="hover:text-[var(--chrono-red)]">Log out</button>
                            </form>
                        @else
                            <a href="{{ route('contact.show') }}" class="hover:text-[var(--chrono-blue)]">Contact</a>
                            <a href="{{ route('login') }}" class="hover:text-[var(--chrono-blue)]">Sign in</a>
                            <a href="{{ route('register') }}"
                                class="app-nav-cta">Create account</a>
                        @endauth
                    </nav>
                </div>
            </header>
            @endif

            <main class="{{ $isLanding ? 'landing-main' : 'app-main' }}">
                @auth
                    @if (! auth()->user()->hasVerifiedEmail())
                        <div class="mb-6 rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                            <div class="text-sm text-amber-100">
                                <span class="font-semibold">Email not verified.</span>
                                We sent a verification link to <span class="text-amber-50">{{ auth()->user()->email }}</span>.
                                @if (session('status') === 'verification-link-sent')
                                    <span class="text-emerald-200">A new link was just sent — check your inbox.</span>
                                @endif
                            </div>
                            <form method="POST" action="{{ route('verification.send') }}" class="shrink-0">
                                @csrf
                                <button type="submit"
                                    class="rounded-lg border border-amber-400/60 bg-amber-500/20 hover:bg-amber-500/30 text-amber-100 text-xs font-semibold uppercase tracking-[0.2em] px-3 py-1.5">
                                    Resend link
                                </button>
                            </form>
                        </div>
                    @endif
                @endauth
                @if (session('status') || session('toast'))
                    @php($toastMessage = session('toast') ?? match (session('status')) {
                        'profile-updated' => 'Profile saved.',
                        'profile-updated-email-changed' => 'Profile saved — verification link sent to your new email.',
                        'password-updated' => 'Password updated.',
                        'settings-updated' => 'Settings saved.',
                        default => null,
                    })
                    @if ($toastMessage)
                        <div data-toast-from-server data-toast-message="{{ $toastMessage }}" class="hidden"></div>
                    @endif
                @endif
                @yield('content')
            </main>

            <footer class="{{ $isLanding ? 'landing-footer' : 'app-footer' }}">
                <div class="mx-auto max-w-6xl px-6 py-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 text-xs text-slate-500">
                    <div class="flex items-center gap-2">
                        <span class="font-display tracking-[0.2em] text-slate-300">DayBook</span>
                        <span class="text-slate-700">·</span>
                        <span>© {{ date('Y') }}</span>
                    </div>
                    <div class="flex items-center gap-4">
                        <a href="{{ route('dashboard') }}" class="hover:text-slate-200">Dashboard</a>
                        @auth
                            <a href="{{ route('goals.index') }}" class="hover:text-slate-200">Goals</a>
                            <a href="{{ route('tasks.index') }}" class="hover:text-slate-200">Tasks</a>
                            <a href="{{ route('history.index') }}" class="hover:text-slate-200">History</a>
                            <a href="{{ route('settings.show') }}" class="hover:text-slate-200">Settings</a>
                        @else
                            <a href="{{ route('login') }}" class="hover:text-slate-200">Sign in</a>
                        @endauth
                        <a href="{{ route('contact.show') }}" class="hover:text-slate-200">Contact</a>
                    </div>
                </div>
            </footer>
        </div>

        <div id="toast_stack"
            class="pointer-events-none fixed bottom-6 right-6 z-[60] flex flex-col items-end gap-2"
            aria-live="polite" aria-atomic="false"></div>

        <div id="login_required_modal" role="dialog" aria-modal="true" aria-labelledby="login_required_title" aria-hidden="true"
            class="fixed inset-0 z-50 hidden items-center justify-center bg-black/70 backdrop-blur-sm p-4">
            <div class="w-full max-w-md rounded-2xl border border-slate-700/60 bg-[var(--chrono-bg)] p-6 shadow-2xl">
                <h3 id="login_required_title" class="font-display text-base uppercase tracking-[0.2em] text-slate-100">
                    Sign in to continue
                </h3>
                <p class="mt-3 text-sm text-slate-300">
                    Create an account or sign in to <span class="text-slate-100" data-login-prompt-action>do this</span>.
                </p>
                <p class="mt-1 text-xs text-slate-500">
                    Without an account only the <strong>Custom countdown</strong> works — everything else needs your profile.
                </p>
                <div class="mt-5 flex flex-wrap justify-end gap-2">
                    <button type="button" data-login-prompt-cancel
                        class="rounded-lg border border-slate-600 hover:border-slate-400 px-4 py-2 text-sm text-slate-200">
                        Maybe later
                    </button>
                    <a href="{{ route('register') }}"
                        class="rounded-lg border border-[var(--chrono-blue)] hover:bg-[var(--chrono-blue)]/10 px-4 py-2 text-sm font-semibold text-[var(--chrono-blue)]">
                        Create account
                    </a>
                    <a href="{{ route('login') }}"
                        class="rounded-lg bg-[var(--chrono-blue)] hover:opacity-90 px-4 py-2 text-sm font-semibold text-slate-950">
                        Sign in
                    </a>
                </div>
            </div>
        </div>

        <script>
            (() => {
                const modal = document.getElementById('login_required_modal');
                if (!modal) return;
                const actionEl = modal.querySelector('[data-login-prompt-action]');
                const cancelBtn = modal.querySelector('[data-login-prompt-cancel]');

                const open = (action) => {
                    if (actionEl && action) actionEl.textContent = action;
                    modal.classList.remove('hidden');
                    modal.classList.add('flex');
                    modal.setAttribute('aria-hidden', 'false');
                    document.addEventListener('keydown', onKey);
                };
                const close = () => {
                    modal.classList.remove('flex');
                    modal.classList.add('hidden');
                    modal.setAttribute('aria-hidden', 'true');
                    document.removeEventListener('keydown', onKey);
                };
                const onKey = (e) => { if (e.key === 'Escape') { e.preventDefault(); close(); } };

                modal.addEventListener('click', (e) => { if (e.target === modal) close(); });
                cancelBtn?.addEventListener('click', close);

                window.showLoginRequired = open;
                window.hideLoginRequired = close;
                window.ChronoAuthRequire = (action = 'do this') => {
                    if (window.ChronoAuth?.isAuthenticated) return true;
                    open(action);
                    return false;
                };
            })();
        </script>

        <script>
            (() => {
                const stack = document.getElementById('toast_stack');
                if (!stack) return;

                const TONES = {
                    info: 'border-slate-700 bg-slate-900/95 text-slate-100',
                    success: 'border-emerald-500/40 bg-emerald-900/40 text-emerald-100',
                    warn: 'border-amber-500/40 bg-amber-900/40 text-amber-100',
                    error: 'border-rose-500/40 bg-rose-900/40 text-rose-100',
                };

                const showToast = (message, { tone = 'success', duration = 3200 } = {}) => {
                    if (!message) return;
                    const toast = document.createElement('div');
                    toast.className =
                        'chrono-toast pointer-events-auto rounded-xl border px-4 py-2 text-sm shadow-2xl backdrop-blur-sm max-w-sm ' +
                        (TONES[tone] || TONES.info);
                    toast.textContent = message;
                    stack.appendChild(toast);
                    setTimeout(() => {
                        toast.classList.add('is-leaving');
                        toast.addEventListener('animationend', () => toast.remove(), { once: true });
                    }, duration);
                };

                window.showToast = showToast;

                // Replay any server-rendered flash messages as toasts.
                document.querySelectorAll('[data-toast-from-server]').forEach((el) => {
                    const msg = el.dataset.toastMessage;
                    if (msg) showToast(msg, { tone: 'success' });
                });
            })();
        </script>

        @livewireScripts
        @stack('scripts')

        @include('partials.flying-quote')
    </body>
</html>
