@extends('layouts.app')

@section('page_title', 'Revision · '.$topic->title)

@section('content')
    @php
        $ladder = is_array($topic->ladder) ? $topic->ladder : [3, 7, 30];
        $totalSteps = count($ladder);
        $currentStep = min((int) $topic->step_index + 1, $totalSteps);
        $isGraduated = $topic->status === 'graduated';
        $isPaused = $topic->status === 'paused';
        $isRelearn = $topic->status === 'needs_relearn';

        [$badgeClass, $badgeText] = match ($topic->status) {
            'graduated' => ['border-cyan-500/40 bg-cyan-500/10 text-cyan-200', '🎓 Graduated'],
            'paused' => ['border-slate-600 bg-slate-700/20 text-slate-300', 'Paused'],
            'needs_relearn' => ['border-amber-500/40 bg-amber-500/10 text-amber-300', 'Needs re-learn'],
            default => ['border-emerald-500/40 bg-emerald-500/10 text-emerald-300', 'Active'],
        };
    @endphp

    <a href="{{ route('revisions.index') }}" class="text-xs uppercase tracking-[0.2em] text-slate-400 hover:text-slate-100">← Revision Ladder</a>

    <div class="mt-3 mb-6 rounded-2xl border border-slate-800/60 bg-[radial-gradient(circle_at_top,_rgba(0,224,255,0.12),_transparent_45%)] p-8">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <h1 class="font-display text-2xl tracking-[0.15em] uppercase break-words">{{ $topic->title }}</h1>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    @if ($topic->deck)
                        <span class="inline-flex items-center rounded-full border border-cyan-500/30 bg-cyan-500/10 px-2 py-0.5 text-[0.7rem] text-cyan-200">{{ $topic->deck }}</span>
                    @endif
                    <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-[0.65rem] uppercase tracking-wider {{ $badgeClass }}">{{ $badgeText }}</span>
                    @if ((int) $topic->overdue_days > 0 && ! $isPaused && ! $isGraduated)
                        <span class="inline-flex items-center rounded-full border border-rose-500/40 bg-rose-500/10 px-2 py-0.5 text-[0.65rem] text-rose-300">
                            overdue {{ $topic->overdue_days }}d
                        </span>
                    @endif
                </div>
            </div>
            <div class="text-right">
                <div class="text-xs uppercase tracking-[0.2em] text-slate-400">Ladder step</div>
                <div class="font-digital text-3xl text-slate-100">{{ $currentStep }}<span class="text-slate-500 text-lg">/{{ $totalSteps }}</span></div>
            </div>
        </div>

        <p class="mt-4 text-sm text-slate-400">
            @if ($isGraduated)
                Mastered on {{ $topic->graduated_at?->format('F j, Y') ?? '—' }}. Ladder complete — nothing left to schedule.
            @elseif ($isPaused)
                Paused until {{ $topic->paused_until?->format('F j, Y') ?? '—' }}. Resume it from the deck browser when you're ready.
            @else
                Next review: <span class="text-slate-200">{{ $topic->next_due_date?->format('F j, Y') ?? '—' }}</span>
                @if ($isRelearn)
                    · flagged after 30+ days missed — rate it below, or hit Re-learn for a clean step-1 restart.
                @endif
            @endif
        </p>
    </div>

    {{-- Active-recall session (spec §2.3): prompt first, notes hidden behind Reveal. --}}
    @if (! $isGraduated && ! $isPaused)
        <section class="chrono-panel rounded-2xl p-6 md:p-8 mb-6">
            <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-2">Recall session</h2>
            <p class="text-sm text-slate-300 mb-1">
                Before you look anything up: <span class="text-slate-100">what do you remember about this topic?</span>
            </p>
            <p class="text-xs text-slate-500 mb-4">
                Retrieval practice beats re-reading. Struggle for ~30 seconds, then rate yourself honestly.
            </p>

            @if ($topic->description)
                <details class="mb-5 rounded-xl border border-slate-800/60 bg-slate-900/40 p-3">
                    <summary class="cursor-pointer text-xs uppercase tracking-wider text-slate-400 hover:text-slate-200">
                        Reveal my notes
                    </summary>
                    <div class="mt-2 whitespace-pre-line text-sm text-slate-300">{{ $topic->description }}</div>
                </details>
            @endif

            <form method="POST" action="{{ route('revisions.review', $topic) }}" class="space-y-3">
                @csrf
                <div>
                    <label for="review_note" class="block text-[0.65rem] uppercase tracking-wider text-slate-500 mb-1.5">
                        Note (optional — what was hard? what clicked?)
                    </label>
                    <textarea id="review_note" name="note" rows="2" maxlength="2000"
                              class="w-full rounded-md border border-slate-700 bg-slate-950/60 px-2 py-1.5 text-sm text-slate-200 placeholder:text-slate-600 focus:border-[var(--chrono-orange)]/60 focus:outline-none"
                              placeholder="e.g. remember the 5 scanning phases, mixed up UDP/TCP flags"></textarea>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" name="rating" value="got_it"
                            class="rounded-md border border-emerald-500/40 hover:border-emerald-400 hover:bg-emerald-500/10 px-3 py-2 text-sm text-emerald-300 transition-colors">
                        ✅ Got it — advance a step
                    </button>
                    <button type="submit" name="rating" value="fuzzy"
                            class="rounded-md border border-amber-500/40 hover:border-amber-400 hover:bg-amber-500/10 px-3 py-2 text-sm text-amber-300 transition-colors">
                        🌀 Fuzzy — back tomorrow
                    </button>
                    <button type="submit" name="rating" value="forgot"
                            class="rounded-md border border-rose-500/40 hover:border-rose-400 hover:bg-rose-500/10 px-3 py-2 text-sm text-rose-300 transition-colors">
                        ❌ Forgot — step back
                    </button>
                </div>
            </form>
        </section>
    @endif

    {{-- Ladder management (spec §3): presets or custom day counts, per topic. --}}
    @if (! $isGraduated)
        <section class="chrono-panel rounded-2xl p-6 md:p-8 mb-6">
            <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-2">Ladder</h2>
            <p class="text-xs text-slate-500 mb-4">
                How often this topic comes back. Current schedule:
                <span class="text-slate-200">{{ implode(' → ', $ladder) }} days</span>.
                Changing the ladder keeps this topic's step (clamped to the new ladder's length)
                and reschedules the next review from today.
            </p>

            <div class="mb-4 flex flex-wrap gap-1.5">
                @foreach (config('revision.presets', ['light' => [1, 3, 7], 'standard' => [3, 7, 30], 'deep' => [3, 7, 30, 90]]) as $presetKey => $presetDays)
                    @php
                        $isCurrentLadder = array_values($presetDays) === array_values($ladder);
                    @endphp
                    <form method="POST" action="{{ route('revisions.ladder', $topic) }}">
                        @csrf
                        <input type="hidden" name="schedule" value="{{ $presetKey }}">
                        <button type="submit" title="Use the {{ $presetKey }} schedule"
                                class="rounded-md border px-3 py-1.5 text-xs transition-colors {{ $isCurrentLadder ? 'border-[var(--chrono-orange)]/60 bg-[var(--chrono-orange)]/15 text-[var(--chrono-orange)]' : 'border-slate-700 hover:border-[var(--chrono-orange)]/60 hover:text-[var(--chrono-orange)] text-slate-300' }}">
                            {{ ucfirst($presetKey) }} · {{ implode(' → ', $presetDays) }}d{{ $isCurrentLadder ? ' ✓' : '' }}
                        </button>
                    </form>
                @endforeach
            </div>

            <form method="POST" action="{{ route('revisions.ladder', $topic) }}" class="flex flex-wrap items-end gap-2">
                @csrf
                <div>
                    <label for="custom_ladder" class="block text-[0.65rem] uppercase tracking-wider text-slate-500 mb-1.5">
                        Custom ladder (days, ascending)
                    </label>
                    <input id="custom_ladder" type="text" name="schedule" required maxlength="60"
                           value="{{ implode(', ', $ladder) }}" placeholder="e.g. 1, 3, 7, 14, 30, 90"
                           class="rounded-md border border-slate-700 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-200 placeholder:text-slate-600 focus:border-[var(--chrono-orange)]/60 focus:outline-none">
                </div>
                <button type="submit"
                        class="rounded-md border border-slate-700 hover:border-[var(--chrono-orange)]/60 hover:text-[var(--chrono-orange)] px-3 py-1.5 text-xs text-slate-300 transition-colors">
                    Apply custom
                </button>
            </form>
        </section>
    @endif

    {{-- Lifecycle actions --}}
    <section class="chrono-panel rounded-2xl p-6 md:p-8 mb-6">
        <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-4">Manage</h2>
        <div class="flex flex-wrap items-center gap-2">
            @if ($topic->status === 'active')
                <form method="POST" action="{{ route('revisions.pause', $topic) }}" class="inline-flex items-center gap-1.5">
                    @csrf
                    <input type="date" name="until" required min="{{ $today->toDateString() }}"
                           aria-label="Pause until date"
                           class="rounded-md border border-slate-700 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-300 focus:outline-none">
                    <button type="submit"
                            class="rounded-md border border-slate-700 hover:border-amber-400/60 hover:text-amber-300 px-3 py-1.5 text-xs text-slate-300 transition-colors">
                        Pause until…
                    </button>
                </form>
            @elseif ($topic->status === 'paused')
                <form method="POST" action="{{ route('revisions.resume', $topic) }}" class="inline-flex">
                    @csrf
                    <button type="submit"
                            class="rounded-md border border-slate-700 hover:border-emerald-400/60 hover:text-emerald-300 px-3 py-1.5 text-xs text-slate-300 transition-colors">
                        Resume
                    </button>
                </form>
            @endif

            @if ($isRelearn)
                <form method="POST" action="{{ route('revisions.relearn', $topic) }}" class="inline-flex">
                    @csrf
                    <button type="submit"
                            class="rounded-md border border-slate-700 hover:border-[var(--chrono-blue)]/60 hover:text-[var(--chrono-blue)] px-3 py-1.5 text-xs text-slate-300 transition-colors">
                        ↺ Re-learn from step 1
                    </button>
                </form>
            @endif

            <form method="POST" action="{{ route('revisions.destroy', $topic) }}" class="inline-flex"
                  data-hold-confirm="Remove {{ addslashes($topic->title) }}? Its review history is deleted with it."
                  onsubmit="return this.dataset.holdConfirmed === '1' || confirm('Remove {{ addslashes($topic->title) }}? Its review history is deleted with it.');">
                @csrf
                @method('DELETE')
                <button type="submit"
                        class="hold-target rounded-md border border-rose-500/30 hover:border-rose-400 hover:bg-rose-500/10 px-3 py-1.5 text-xs text-rose-300 transition-colors">
                    Delete topic
                </button>
            </form>
        </div>
    </section>

    {{-- Immutable review history (spec §6): every rating, including system rows. --}}
    <section class="chrono-panel rounded-2xl p-6 md:p-8">
        <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-4">
            Review history
            <span class="ml-1 rounded-full bg-slate-800/80 px-2 py-0.5 text-xs text-slate-400">{{ $reviews->count() }}</span>
        </h2>

        @if ($reviews->isEmpty())
            <p class="text-sm text-slate-500">No reviews yet — the first one lands here after your next recall session.</p>
        @else
            <ul class="space-y-2">
                @foreach ($reviews as $review)
                    @php
                        [$ratingClass, $ratingLabel] = match ($review->rating) {
                            'got_it' => ['border-emerald-500/40 bg-emerald-500/10 text-emerald-300', '✅ Got it'],
                            'fuzzy' => ['border-amber-500/40 bg-amber-500/10 text-amber-300', '🌀 Fuzzy'],
                            'forgot' => ['border-rose-500/40 bg-rose-500/10 text-rose-300', '❌ Forgot'],
                            'system_downgrade' => ['border-orange-500/40 bg-orange-500/10 text-orange-300', '⬇ Stepped back (missed review)'],
                            'relearn' => ['border-[var(--chrono-blue)]/40 bg-[var(--chrono-blue)]/10 text-[var(--chrono-blue)]', '↺ Re-learn'],
                            default => ['border-slate-600 bg-slate-700/20 text-slate-300', $review->rating],
                        };
                    @endphp
                    <li class="rounded-xl border border-slate-800/60 bg-slate-900/40 p-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-[0.65rem] uppercase tracking-wider {{ $ratingClass }}">{{ $ratingLabel }}</span>
                            <span class="text-[0.7rem] text-slate-500">
                                step {{ $review->from_step + 1 }} → {{ $review->to_step + 1 }}
                                @if ($review->next_due)
                                    · next due {{ $review->next_due->format('M j, Y') }}
                                @elseif ($review->rating === 'got_it')
                                    · graduated 🎓
                                @endif
                            </span>
                            <span class="ml-auto text-[0.7rem] text-slate-500">{{ $review->reviewed_at?->format('M j, Y H:i') }}</span>
                        </div>
                        @if ($review->note)
                            <p class="mt-2 whitespace-pre-line text-sm text-slate-300">{{ $review->note }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection