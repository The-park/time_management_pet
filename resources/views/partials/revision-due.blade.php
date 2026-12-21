{{--
    "Due for revision today" card (repetitive-feature.md §4.0/§4.4).

    Include with:
        @include('partials.revision-due', [
            'queue'         => $queue,         // Collection<RevisionTopic>, already sorted + capped
            'deferredCount' => $deferredCount, // overflow auto-deferred to tomorrow
            'dailyCap'      => $dailyCap,
        ])

    Reviews happen inline: one form per topic with three submit buttons
    (rating is the submit button's value). needs_relearn topics also get the
    one-click Re-learn action (Rule 3).
--}}
@php
    $queue = $queue ?? collect();
    $deferredCount = $deferredCount ?? 0;
    $dailyCap = $dailyCap ?? config('revision.daily_cap', 5);
@endphp
<section class="chrono-panel rounded-2xl p-6 md:p-8" data-revision-due-card>
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300">
            📚 Due for revision
            <span class="ml-1 rounded-full bg-[var(--chrono-orange)]/15 border border-[var(--chrono-orange)]/40 px-2 py-0.5 text-xs text-[var(--chrono-orange)]">{{ $queue->count() }}</span>
        </h2>
        <a href="{{ route('revisions.index') }}" class="text-xs text-slate-400 hover:text-slate-200">Deck browser →</a>
    </div>

    @if ($queue->isEmpty())
        <p class="text-sm text-slate-500">
            Nothing due today. Capture study blocks with the
            <span class="text-slate-300">📚 Revision</span> button and they'll show up here on schedule.
        </p>
    @else
        <ul class="space-y-2.5">
            @foreach ($queue as $topic)
                @php
                    $ladder = is_array($topic->ladder) ? $topic->ladder : [3, 7, 30];
                    $totalSteps = count($ladder);
                    $currentStep = min((int) $topic->step_index + 1, $totalSteps);
                    $isRelearn = $topic->status === \App\Models\RevisionTopic::STATUS_NEEDS_RELEARN;
                @endphp
                <li class="rounded-xl border border-slate-800/60 bg-slate-900/40 p-3">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <a href="{{ route('revisions.show', $topic) }}"
                                   class="text-sm text-slate-100 hover:text-[var(--chrono-orange)] break-words">{{ $topic->title }}</a>
                                @if ($topic->deck)
                                    <span class="inline-flex items-center rounded-full border border-cyan-500/30 bg-cyan-500/10 px-2 py-0.5 text-[0.65rem] text-cyan-200">{{ $topic->deck }}</span>
                                @endif
                                @if ((int) $topic->overdue_days > 0)
                                    <span class="inline-flex items-center rounded-full border border-rose-500/40 bg-rose-500/10 px-2 py-0.5 text-[0.65rem] text-rose-300">
                                        overdue {{ $topic->overdue_days }}d
                                    </span>
                                @endif
                                @if ($isRelearn)
                                    <span class="inline-flex items-center rounded-full border border-amber-500/40 bg-amber-500/10 px-2 py-0.5 text-[0.65rem] text-amber-300">
                                        needs re-learn
                                    </span>
                                @endif
                            </div>
                            <p class="mt-1 text-[0.65rem] uppercase tracking-wider text-slate-500">
                                step {{ $currentStep }}/{{ $totalSteps }}
                                @if ($isRelearn)
                                    · missed 30+ days — rate it below or hit Re-learn for a fresh start
                                @endif
                            </p>
                        </div>

                        <div class="flex shrink-0 flex-wrap items-center gap-1.5">
                            <form method="POST" action="{{ route('revisions.review', $topic) }}" class="inline-flex gap-1.5">
                                @csrf
                                <button type="submit" name="rating" value="got_it"
                                        title="Recalled confidently — advance a step"
                                        class="rounded-md border border-emerald-500/40 hover:border-emerald-400 hover:bg-emerald-500/10 px-2 py-1 text-xs text-emerald-300 transition-colors">
                                    ✅ Got it
                                </button>
                                <button type="submit" name="rating" value="fuzzy"
                                        title="Recalled with effort — back tomorrow"
                                        class="rounded-md border border-amber-500/40 hover:border-amber-400 hover:bg-amber-500/10 px-2 py-1 text-xs text-amber-300 transition-colors">
                                    🌀 Fuzzy
                                </button>
                                <button type="submit" name="rating" value="forgot"
                                        title="Blank or wrong — step back"
                                        class="rounded-md border border-rose-500/40 hover:border-rose-400 hover:bg-rose-500/10 px-2 py-1 text-xs text-rose-300 transition-colors">
                                    ❌ Forgot
                                </button>
                            </form>
                            @if ($isRelearn)
                                <form method="POST" action="{{ route('revisions.relearn', $topic) }}" class="inline-flex">
                                    @csrf
                                    <button type="submit"
                                            title="Reset to step 1 (history kept)"
                                            class="rounded-md border border-slate-600 hover:border-[var(--chrono-blue)]/60 hover:text-[var(--chrono-blue)] px-2 py-1 text-xs text-slate-300 transition-colors">
                                        ↺ Re-learn
                                    </button>
                                </form>
                            @endif
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>

        @if ($deferredCount > 0)
            <p class="mt-3 text-[0.7rem] text-slate-500">
                {{ $deferredCount }} more {{ Str::plural('topic', $deferredCount) }}
                {{ $deferredCount === 1 ? 'was' : 'were' }} auto-deferred to tomorrow
                (daily cap {{ $dailyCap }} — small steps beat swamps).
            </p>
        @endif
    @endif
</section>