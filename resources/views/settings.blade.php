@extends('layouts.app')

@section('page_title', 'Settings')

@section('content')
    @php
        $user = $user ?? auth()->user();
        $timezone = $user?->timezone ?? 'UTC';
        $endTimeValue = old('end_of_day_time', $user?->end_of_day_time
            ? substr($user->end_of_day_time, 0, 5) : '22:00');
        $wakeTimeValue = old('wake_up_time', $user?->wake_up_time
            ? substr($user->wake_up_time, 0, 5) : '07:00');
        $endTimeDisplay = \Carbon\Carbon::createFromFormat('H:i', $endTimeValue)->format('g:i A');
        $wakeTimeDisplay = \Carbon\Carbon::createFromFormat('H:i', $wakeTimeValue)->format('g:i A');
        $selectedTz = old('timezone', $timezone);
        $gap = old('gap_threshold_minutes', $user?->gap_threshold_minutes ?? 30);
    @endphp

    <div class="relative overflow-hidden rounded-2xl border border-slate-800/60 bg-[radial-gradient(circle_at_top,_rgba(0,224,255,0.15),_transparent_45%)] p-8 mb-8">
        <div class="absolute -right-24 -top-24 h-56 w-56 rounded-full bg-[radial-gradient(circle,_rgba(255,107,26,0.35),_transparent_70%)] blur-2xl"></div>
        <div class="relative">
            <h1 class="font-display text-3xl tracking-[0.3em] uppercase">Settings</h1>
            <p class="text-slate-300 text-sm mt-2">Daily schedule and detection preferences.</p>
        </div>
    </div>

    {{-- Quick-jump shortcuts (moved out of the header to keep the top nav tight). --}}
    <section class="mb-6 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <a href="{{ route('profile.show') }}"
           class="group flex items-center justify-between rounded-xl border border-slate-800/60 bg-slate-900/40 hover:border-[var(--chrono-blue)]/60 hover:bg-slate-900/60 transition-colors px-4 py-3">
            <div class="flex items-center gap-3">
                <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-[var(--chrono-blue)]/15 text-[var(--chrono-blue)]">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" class="h-5 w-5">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                              d="M15.75 7.5a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.5 20.25a7.5 7.5 0 0115 0"/>
                    </svg>
                </span>
                <div>
                    <p class="text-sm font-semibold text-slate-100">Profile</p>
                    <p class="text-xs text-slate-400">Name, email, password</p>
                </div>
            </div>
            <span class="text-slate-500 group-hover:text-[var(--chrono-blue)] transition-colors">→</span>
        </a>

        <a href="{{ route('rules.index') }}"
           class="group flex items-center justify-between rounded-xl border border-slate-800/60 bg-slate-900/40 hover:border-emerald-400/60 hover:bg-slate-900/60 transition-colors px-4 py-3">
            <div class="flex items-center gap-3">
                <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-emerald-500/15 text-emerald-300">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" class="h-5 w-5">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                              d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                </span>
                <div>
                    <p class="text-sm font-semibold text-slate-100">Rules</p>
                    <p class="text-xs text-slate-400">Habits you want to keep</p>
                </div>
            </div>
            <span class="text-slate-500 group-hover:text-emerald-300 transition-colors">→</span>
        </a>

        <a href="{{ route('quotes.index') }}"
           class="group flex items-center justify-between rounded-xl border border-slate-800/60 bg-slate-900/40 hover:border-amber-400/60 hover:bg-slate-900/60 transition-colors px-4 py-3">
            <div class="flex items-center gap-3">
                <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-amber-500/15 text-amber-300">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" class="h-5 w-5">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                              d="M7.5 8.25h6m-6 3.75h4.5m-4.5 3.75h6M3.75 6.75c0-1.243 1.007-2.25 2.25-2.25h12c1.243 0 2.25 1.007 2.25 2.25v10.5c0 1.243-1.007 2.25-2.25 2.25h-3.75l-3.75 3v-3h-4.5a2.25 2.25 0 01-2.25-2.25V6.75z"/>
                    </svg>
                </span>
                <div>
                    <p class="text-sm font-semibold text-slate-100">Quotes</p>
                    <p class="text-xs text-slate-400">Your motivational lines</p>
                </div>
            </div>
            <span class="text-slate-500 group-hover:text-amber-300 transition-colors">→</span>
        </a>
    </section>

    <div class="space-y-6">
        <form method="POST" action="{{ route('settings.update') }}" class="space-y-6">
            @csrf
            @method('PUT')

            {{-- ─── Schedule ────────────────────────────────────────────── --}}
            <section class="chrono-panel rounded-2xl p-6 md:p-8">
                <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-1">Schedule</h2>
                <p class="text-xs text-slate-500 mb-5">Defines your active waking window and when "today" ends for the dashboard countdown.</p>

                <div class="space-y-4">
                    <div>
                        <label class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1" for="timezone">Timezone</label>
                        @include('partials.timezone-select', [
                            'selected'   => $selectedTz,
                            'autodetect' => false,
                            'extraClass' => 'w-full rounded-md bg-slate-900 border border-slate-700 px-3 py-2 text-slate-100',
                        ])
                        @error('timezone')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1" for="end_of_day_time_display">End of day</label>
                            <input id="end_of_day_time_display" type="text" inputmode="numeric" placeholder="10:00 PM"
                                value="{{ $endTimeDisplay }}" required
                                data-time12
                                data-time12-hidden-id="end_of_day_time"
                                data-time12-error-id="end_of_day_time_error"
                                data-time12-label="End of day"
                                data-time12-min="18:00"
                                data-time12-max="23:59"
                                data-time12-example="10:00 PM"
                                data-time12-group="settings_form"
                                class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
                            <input id="end_of_day_time" name="end_of_day_time" type="hidden" value="{{ $endTimeValue }}">
                            <p id="end_of_day_time_error" class="mt-1 text-xs text-rose-400 hidden" aria-live="polite"></p>
                            @error('end_of_day_time')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                        </div>

                        <div>
                            <label class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1" for="wake_up_time_display">Wake-up</label>
                            <input id="wake_up_time_display" type="text" inputmode="numeric" placeholder="7:00 AM"
                                value="{{ $wakeTimeDisplay }}" required
                                data-time12
                                data-time12-hidden-id="wake_up_time"
                                data-time12-error-id="wake_up_time_error"
                                data-time12-label="Wake-up"
                                data-time12-min="04:00"
                                data-time12-max="11:00"
                                data-time12-example="7:00 AM"
                                data-time12-group="settings_form"
                                class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
                            <input id="wake_up_time" name="wake_up_time" type="hidden" value="{{ $wakeTimeValue }}">
                            <p id="wake_up_time_error" class="mt-1 text-xs text-rose-400 hidden" aria-live="polite"></p>
                            @error('wake_up_time')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <p class="text-xs text-slate-500">
                        End of day must fall between <strong>6:00 PM and 11:59 PM</strong>. Wake-up must fall between <strong>4:00 AM and 11:00 AM</strong>. 12-hour format with AM/PM only — flexible casing and spacing are accepted (<span class="text-slate-300">10pm</span>, <span class="text-slate-300">7 a.m.</span>, <span class="text-slate-300">10:30 PM</span>).
                    </p>
                </div>
            </section>

            {{-- ─── Motivation ──────────────────────────────────────────── --}}
            @php
                $flyingEnabled = (bool) old('flying_quotes_enabled', $user?->flying_quotes_enabled ?? true);
                $lastLogTimerEnabled = (bool) old('last_log_timer_enabled', $user?->last_log_timer_enabled ?? true);
                $currentSource = old('quote_source', $user?->quoteSource() ?? 'mixed');
            @endphp
            <section class="chrono-panel rounded-2xl p-6 md:p-8" data-motivation-panel>
                <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-1">Motivation</h2>
                <p class="text-xs text-slate-500 mb-5">Floating quote bubbles that drift up the screen with rotating quotes from anime, movies, and elsewhere.</p>

                <label class="inline-flex items-start gap-2.5 cursor-pointer">
                    <input type="checkbox" name="flying_quotes_enabled" value="1"
                        @checked($flyingEnabled)
                        data-flying-quotes-toggle
                        class="mt-1 h-4 w-4 rounded border-slate-600 bg-slate-950 text-emerald-500 focus:ring-emerald-500/40">
                    <span class="text-sm text-slate-200">
                        Show motivational quotes
                        <span class="block text-xs text-slate-500 mt-0.5">
                            A small quote bubble floats from the bottom of the screen to the top every few seconds.
                        </span>
                    </span>
                </label>
                @error('flying_quotes_enabled')<p class="mt-2 text-xs text-rose-400">{{ $message }}</p>@enderror

                <label class="mt-4 inline-flex items-start gap-2.5 cursor-pointer">
                    <input type="checkbox" name="last_log_timer_enabled" value="1"
                        @checked($lastLogTimerEnabled)
                        class="mt-1 h-4 w-4 rounded border-slate-600 bg-slate-950 text-[var(--chrono-blue)] focus:ring-[var(--chrono-blue)]/40">
                    <span class="text-sm text-slate-200">
                        Show time since last log
                        <span class="block text-xs text-slate-500 mt-0.5">
                            Shows how long it has been since your latest completed time block, even when motivational quotes are off.
                        </span>
                    </span>
                </label>
                @error('last_log_timer_enabled')<p class="mt-2 text-xs text-rose-400">{{ $message }}</p>@enderror

                {{-- Source preference: only meaningful when the bubble is
                     on. Hidden via [hidden] (server-side, no JS flash) and
                     also tracked via JS so the user sees it appear/disappear
                     as they tick the checkbox. The Quotes management page
                     (/quotes) is the place to actually add personal quotes. --}}
                <div class="mt-5 pt-5 border-t border-slate-800/60" data-quote-source-wrapper @if(! $flyingEnabled) hidden @endif>
                    <p class="text-xs uppercase tracking-[0.2em] text-slate-400 mb-1">Which pool to draw from</p>
                    <p class="text-[0.7rem] text-slate-500 mb-3">
                        Curate where the bubble's quotes come from.
                        <a href="{{ route('quotes.index') }}" class="text-amber-300 hover:underline">Manage your own quotes →</a>
                    </p>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                        @foreach ([
                            'admin' => ['Curated', "Use only the app's built-in quote pool."],
                            'mine'  => ['My quotes only', 'Only quotes you\'ve added yourself.'],
                            'mixed' => ['Mixed', 'Both pools combined.'],
                        ] as $value => $meta)
                            <label class="flex items-start gap-2.5 cursor-pointer rounded-lg border border-slate-700 hover:border-amber-400/60 bg-slate-900/40 p-3 transition-colors {{ $currentSource === $value ? 'border-amber-400/70 bg-amber-500/5' : '' }}">
                                <input type="radio" name="quote_source" value="{{ $value }}" @checked($currentSource === $value)
                                    class="mt-0.5 h-4 w-4 border-slate-600 bg-slate-950 text-amber-400 focus:ring-amber-400/40">
                                <span class="text-sm text-slate-100">
                                    {{ $meta[0] }}
                                    <span class="block text-xs text-slate-400 mt-0.5">{{ $meta[1] }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                    @error('quote_source')<p class="mt-2 text-xs text-rose-400">{{ $message }}</p>@enderror
                </div>
            </section>

            {{-- ─── Detection ───────────────────────────────────────────── --}}
            <section class="chrono-panel rounded-2xl p-6 md:p-8">
                <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-1">Gap detection</h2>
                <p class="text-xs text-slate-500 mb-5">How long an unaccounted gap between time blocks should be before it counts as "unlogged" rather than a normal break.</p>

                <div>
                    <label class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1" for="gap_threshold_minutes">Gap threshold (minutes)</label>
                    <div class="flex items-center gap-3">
                        <input id="gap_threshold_minutes" name="gap_threshold_minutes" type="number" min="15" max="240" step="5"
                            value="{{ $gap }}" required
                            class="w-32 rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
                        <span class="text-xs text-slate-500">15 – 240 minutes</span>
                    </div>
                    @error('gap_threshold_minutes')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                </div>
            </section>

            <div>
                <button id="settings_save_button" type="submit" data-time12-gate="settings_form"
                    class="rounded-lg bg-[var(--chrono-blue)] text-slate-950 font-semibold px-4 py-2 disabled:opacity-50 disabled:cursor-not-allowed">
                    Save settings
                </button>
            </div>
        </form>

        @push('scripts')
            <script>
                // Toggle the quote-source radio block in/out as the user
                // ticks the "Show motivational quotes" checkbox. Server
                // still accepts/ignores quote_source regardless — this is
                // pure UX so the picker doesn't shout at a disabled feature.
                (() => {
                    const toggle = document.querySelector('[data-flying-quotes-toggle]');
                    const wrapper = document.querySelector('[data-quote-source-wrapper]');
                    if (!toggle || !wrapper) return;
                    const refresh = () => {
                        if (toggle.checked) {
                            wrapper.removeAttribute('hidden');
                        } else {
                            wrapper.setAttribute('hidden', '');
                        }
                    };
                    toggle.addEventListener('change', refresh);
                    refresh();
                })();
            </script>
        @endpush

        {{-- ─── Email backup ─────────────────────────────────────────────
             Only rendered when (a) admin has flipped backup_email_enabled
             on the user record, AND (b) the feature is fully deployed —
             columns exist, routes are registered. The second check
             (passed in from SettingsController as $backupFeatureReady)
             guards against a 500 RouteNotFoundException during partial
             deploys (new view uploaded, route cache not refreshed). --}}

        {{-- Partial-deploy edge case: admin already enabled the feature
             for this user, but the routes or columns aren't ready yet on
             this server. Show a quiet notice instead of silently hiding
             everything — otherwise the user thinks admin is lying. --}}
        @if (! ($backupFeatureReady ?? false) && $user && ! empty($user->backup_email_enabled))
            <section class="rounded-2xl border border-amber-500/30 bg-amber-500/5 p-6 md:p-8">
                <h2 class="font-display text-sm uppercase tracking-[0.3em] text-amber-200 mb-1">Email backup</h2>
                <p class="text-xs text-amber-100/80">
                    Your admin has granted you email-backup access, but the feature is still being set up on the server.
                    Please check back in a few minutes.
                </p>
            </section>
        @endif

        @if (($backupFeatureReady ?? false) && $user->backup_email_enabled)
            @php
                $defaultEmail = old('email', $user->backup_email_address ?: $user->email);
                $today = \Carbon\CarbonImmutable::now($user->timezone ?: 'UTC')->toDateString();
                $signupDate = \Carbon\CarbonImmutable::parse($user->created_at ?? now())->toDateString();
            @endphp
            <section class="chrono-panel rounded-2xl p-6 md:p-8">
                <div class="flex flex-wrap items-baseline justify-between gap-2 mb-4">
                    <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300">Email backup</h2>
                    <span class="text-[0.65rem] uppercase tracking-[0.2em] text-slate-500">
                        @if (($user->backup_count ?? 0) > 0)
                            Sent {{ (int) $user->backup_count }} time{{ ((int) $user->backup_count) === 1 ? '' : 's' }}
                            @if ($user->backup_last_sent_at)
                                · last {{ $user->backup_last_sent_at->diffForHumans() }}
                            @endif
                        @else
                            No backups yet
                        @endif
                    </span>
                </div>
                <p class="text-xs text-slate-400 mb-5">
                    Email yourself a JSON snapshot of your time blocks and goals. Pick a date range,
                    or grab everything since you signed up ({{ $signupDate }}).
                </p>

                {{-- ── Manual send form ── --}}
                <form method="POST" action="{{ route('backup.send') }}" class="space-y-4">
                    @csrf

                    <div>
                        <label class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1" for="backup_email">Send to email</label>
                        <input id="backup_email" name="email" type="email" required maxlength="254"
                            value="{{ $defaultEmail }}"
                            class="w-full md:w-96 rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
                        <p class="mt-1 text-[0.65rem] text-slate-500">
                            Any email works — doesn't have to match your account address ({{ $user->email }}).
                        </p>
                        @error('email')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                    </div>

                    <div class="space-y-2">
                        <span class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1">What to include</span>
                        <label class="flex items-start gap-2.5 cursor-pointer rounded-lg border border-slate-700 hover:border-slate-500 bg-slate-900/40 p-3" data-backup-mode-label="complete">
                            <input type="radio" name="mode" value="complete" @checked(old('mode', 'complete') === 'complete')
                                class="mt-0.5 h-4 w-4 border-slate-600 bg-slate-950 text-[var(--chrono-blue)] focus:ring-[var(--chrono-blue)]/40">
                            <span class="text-sm text-slate-100">
                                Complete data
                                <span class="block text-xs text-slate-400 mt-0.5">From {{ $signupDate }} to today.</span>
                            </span>
                        </label>
                        <label class="flex items-start gap-2.5 cursor-pointer rounded-lg border border-slate-700 hover:border-slate-500 bg-slate-900/40 p-3" data-backup-mode-label="range">
                            <input type="radio" name="mode" value="range" @checked(old('mode') === 'range')
                                class="mt-0.5 h-4 w-4 border-slate-600 bg-slate-950 text-[var(--chrono-blue)] focus:ring-[var(--chrono-blue)]/40">
                            <span class="text-sm text-slate-100 flex-1">
                                Date range
                                <span class="block text-xs text-slate-400 mt-0.5">Pick start and end dates.</span>
                                <div class="mt-3 grid grid-cols-2 gap-3 max-w-md" data-backup-range-fields aria-hidden="true">
                                    <div>
                                        <label class="block text-[0.6rem] uppercase tracking-[0.2em] text-slate-500 mb-1" for="backup_from">From</label>
                                        <input id="backup_from" name="from" type="date"
                                            min="{{ $signupDate }}" max="{{ $today }}"
                                            value="{{ old('from') }}" style="color-scheme: dark"
                                            class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
                                        @error('from')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                                    </div>
                                    <div>
                                        <label class="block text-[0.6rem] uppercase tracking-[0.2em] text-slate-500 mb-1" for="backup_to">To</label>
                                        <input id="backup_to" name="to" type="date"
                                            min="{{ $signupDate }}" max="{{ $today }}"
                                            value="{{ old('to') }}" style="color-scheme: dark"
                                            class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
                                        @error('to')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                                    </div>
                                </div>
                            </span>
                        </label>
                    </div>

                    <button type="submit"
                        class="rounded-lg bg-[var(--chrono-orange)] text-slate-950 font-semibold px-4 py-2 text-sm">
                        Email me my data
                    </button>
                </form>

                {{-- ── Auto-daily config (separate form) ── --}}
                <form method="POST" action="{{ route('backup.config') }}" class="mt-8 pt-6 border-t border-slate-800/60 space-y-3">
                    @csrf
                    @method('PUT')

                    <h3 class="font-display text-xs uppercase tracking-[0.3em] text-slate-400">Daily auto-backup</h3>
                    <p class="text-xs text-slate-500">
                        We'll email you on your first dashboard visit each day with everything from signup to yesterday.
                    </p>

                    <div>
                        <label class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1" for="backup_auto_email">Email address for auto-backup</label>
                        <input id="backup_auto_email" name="backup_email_address" type="email" maxlength="254"
                            value="{{ old('backup_email_address', $user->backup_email_address ?: '') }}"
                            placeholder="{{ $user->email }}"
                            class="w-full md:w-96 rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
                        <p class="mt-1 text-[0.65rem] text-slate-500">
                            Send to any inbox you like — a personal Gmail, a shared team address, or your account email. Required if auto-backup is on.
                        </p>
                        @error('backup_email_address')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                    </div>

                    <label class="inline-flex items-start gap-2.5 cursor-pointer">
                        <input type="checkbox" name="backup_auto_daily" value="1"
                            @checked(old('backup_auto_daily', $user->backup_auto_daily))
                            class="mt-1 h-4 w-4 rounded border-slate-600 bg-slate-950 text-emerald-500 focus:ring-emerald-500/40">
                        <span class="text-sm text-slate-200">
                            Send me a daily backup automatically
                            <span class="block text-xs text-slate-500 mt-0.5">
                                Idempotent — only fires once per day on the first time you open the dashboard.
                            </span>
                        </span>
                    </label>

                    <div class="pt-1">
                        <button type="submit"
                            class="rounded-lg border border-slate-600 hover:border-slate-400 text-slate-100 px-4 py-2 text-sm">
                            Save daily-backup settings
                        </button>
                    </div>
                </form>

                {{-- ── Restore entry point ──
                     Only reachable from this (backup-enabled) section, and
                     re-gated by the controller. Route::has guards against a
                     500 during partial deploys. --}}
                @if (Route::has('backup.restore'))
                    <div class="mt-8 pt-6 border-t border-slate-800/60">
                        <h3 class="font-display text-xs uppercase tracking-[0.3em] text-slate-400">Restore from a backup file</h3>
                        <p class="mt-1 text-xs text-slate-500">
                            Lost server data or switched devices? Upload a backup JSON you received by email —
                            only the missing days are restored, and existing data is never overwritten.
                        </p>
                        <a href="{{ route('backup.restore') }}"
                            class="mt-3 inline-block rounded-lg border border-slate-600 hover:border-[var(--chrono-blue)] text-slate-100 hover:text-[var(--chrono-blue)] px-4 py-2 text-sm">
                            Open restore page
                        </a>
                    </div>
                @endif
            </section>

            @push('scripts')
                <script>
                    // Tiny enhancement: the date-range inputs are disabled
                    // (and visually dimmed) unless the "Date range" radio is
                    // selected. Server still enforces the rule via
                    // required_if:mode,range, so this is pure UX polish.
                    (() => {
                        const radios = document.querySelectorAll('input[name="mode"]');
                        const fields = document.querySelector('[data-backup-range-fields]');
                        if (!fields || !radios.length) return;
                        const refresh = () => {
                            const isRange = document.querySelector('input[name="mode"]:checked')?.value === 'range';
                            fields.style.opacity = isRange ? '1' : '0.45';
                            fields.setAttribute('aria-hidden', isRange ? 'false' : 'true');
                            fields.querySelectorAll('input').forEach(i => { i.disabled = !isRange; });
                        };
                        radios.forEach(r => r.addEventListener('change', refresh));
                        refresh();
                    })();
                </script>
            @endpush
        @endif

        {{-- ─── Account ─────────────────────────────────────────────────── --}}
        <section class="chrono-panel rounded-2xl p-6 md:p-8">
            <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-1">Account</h2>
            <p class="text-xs text-slate-500 mb-4">
                Identity and password changes live on the
                <a class="text-[var(--chrono-blue)] hover:underline" href="{{ route('profile.show') }}">Profile page</a>.
            </p>
        </section>

        {{-- ─── Danger zone ─────────────────────────────────────────────── --}}
        <section class="rounded-2xl border border-rose-700/50 bg-rose-950/20 p-6 md:p-8">
            <h2 class="font-display text-sm uppercase tracking-[0.3em] text-rose-300 mb-1">Danger zone</h2>
            <p class="text-xs text-slate-400 mb-5">
                Permanently delete your account. Your name, email, and saved preferences are removed.
                Time blocks stored in your browser are not touched by this action — clear them from the
                History page's test-data tools if you also want a clean slate.
            </p>

            <details class="rounded-xl border border-rose-800/40 bg-rose-950/30 p-4">
                <summary class="cursor-pointer text-sm text-rose-300 hover:text-rose-200">
                    Delete my account
                </summary>
                <form method="POST" action="{{ route('account.destroy') }}" class="mt-4 space-y-3">
                    @csrf
                    @method('DELETE')

                    <p class="text-xs text-slate-300">
                        Confirm by entering your password and typing
                        <code class="text-rose-300">delete my account</code> below.
                    </p>

                    <div>
                        <label class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1" for="delete_password">Password</label>
                        <input id="delete_password" name="password" type="password" autocomplete="current-password" required
                            class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
                        @error('password')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1" for="delete_confirm">Type "delete my account"</label>
                        <input id="delete_confirm" name="confirm_text" type="text" required autocomplete="off"
                            class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
                        @error('confirm_text')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                    </div>

                    <div class="pt-1">
                        <button type="submit"
                            class="rounded-lg bg-rose-500 hover:bg-rose-400 text-white font-semibold px-4 py-2">
                            Delete account permanently
                        </button>
                    </div>
                </form>
            </details>
        </section>
    </div>
@endsection
