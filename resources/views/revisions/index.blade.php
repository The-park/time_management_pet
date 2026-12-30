@extends('layouts.app')

@section('page_title', 'Revision Ladder')

@section('content')
    <div class="mb-6">
        <h1 class="font-display text-3xl tracking-[0.3em] uppercase">Revision Ladder</h1>
        <p class="mt-2 max-w-2xl text-sm text-slate-400">
            Spaced-repetition review for everything you study. Topics are captured from your
            daily logs with the <span class="text-slate-200">📚 Revision</span> button — pick a
            schedule at capture time (Light 1→3→7d, Standard 3→7→30d, Deep 3→7→30→90d, or fully
            custom per topic). Miss a day? Nothing is lost; the topic simply stays due.
        </p>
    </div>

    <div class="mb-6">
        @include('partials.revision-due', [
            'queue' => $queue,
            'deferredCount' => $deferredCount,
            'dailyCap' => $dailyCap,
        ])
    </div>

    {{-- Snooze: "I'm busy" — push every due date forward (spec §4.3). --}}
    <section class="chrono-panel rounded-2xl p-6 md:p-8 mb-6">
        <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-2">Busy week?</h2>
        <p class="text-xs text-slate-500 mb-4">
            Push every active topic's due date forward. Ladder positions and streaks are untouched —
            this only shifts the calendar.
        </p>
        <form method="POST" action="{{ route('revisions.snooze') }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <div>
                <label for="snooze_days" class="block text-[0.65rem] uppercase tracking-wider text-slate-500 mb-1.5">Days</label>
                <select id="snooze_days" name="days"
                        class="rounded-md border border-slate-700 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-200 focus:border-[var(--chrono-orange)]/60 focus:outline-none">
                    @foreach ([1, 2, 3, 5, 7, 10, 14, 21, 30] as $optionDays)
                        <option value="{{ $optionDays }}" {{ $optionDays === 7 ? 'selected' : '' }}>{{ $optionDays }} day{{ $optionDays === 1 ? '' : 's' }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="snooze_deck" class="block text-[0.65rem] uppercase tracking-wider text-slate-500 mb-1.5">Deck</label>
                <select id="snooze_deck" name="deck"
                        class="rounded-md border border-slate-700 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-200 focus:border-[var(--chrono-orange)]/60 focus:outline-none">
                    <option value="">All decks</option>
                    @foreach ($decks as $deck)
                        <option value="{{ $deck }}">{{ $deck }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit"
                    class="rounded-md border border-slate-700 hover:border-[var(--chrono-orange)]/60 hover:text-[var(--chrono-orange)] px-3 py-1.5 text-xs text-slate-200 transition-colors">
                Snooze
            </button>
        </form>
    </section>

    {{-- Deck browser: every topic with its schedule state and lifecycle actions. --}}
    <section class="chrono-panel rounded-2xl p-6 md:p-8">
        <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-4">All topics</h2>

        @if ($topics->isEmpty())
            <p class="text-sm text-slate-500">
                Nothing captured yet. Log a study block on the dashboard or a history day,
                then hit <span class="text-slate-200">📚 Revision</span> to file it into a deck.
            </p>
        @else
            @foreach ($topics->groupBy(fn ($topic) => $topic->deck ?? 'Unfiled') as $deckName => $deckTopics)
                <div class="mb-6 last:mb-0">
                    <h3 class="mb-2 flex items-center gap-2 text-xs uppercase tracking-[0.2em] text-slate-400">
                        {{ $deckName }}
                        <span class="rounded-full bg-slate-800/80 px-2 py-0.5 text-[0.65rem] text-slate-400">{{ $deckTopics->count() }}</span>
                    </h3>

                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase tracking-wider text-slate-500">
                                    <th class="py-2 pr-4">Topic</th>
                                    <th class="py-2 pr-4">Status</th>
                                    <th class="py-2 pr-4">Step</th>
                                    <th class="py-2 pr-4">Next due</th>
                                    <th class="py-2 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-800/60">
                                @foreach ($deckTopics as $topic)
                                    @php
                                        $ladder = is_array($topic->ladder) ? $topic->ladder : [3, 7, 30];
                                        $totalSteps = count($ladder);
                                        $currentStep = min((int) $topic->step_index + 1, $totalSteps);

                                        [$badgeClass, $badgeText] = match ($topic->status) {
                                            'graduated' => ['border-cyan-500/40 bg-cyan-500/10 text-cyan-200', '🎓 Graduated'],
                                            'paused' => ['border-slate-600 bg-slate-700/20 text-slate-300', 'Paused'],
                                            'needs_relearn' => ['border-amber-500/40 bg-amber-500/10 text-amber-300', 'Needs re-learn'],
                                            default => ['border-emerald-500/40 bg-emerald-500/10 text-emerald-300', 'Active'],
                                        };
                                    @endphp
                                    <tr class="align-top">
                                        <td class="py-3 pr-4">
                                            <a href="{{ route('revisions.show', $topic) }}"
                                               class="text-slate-100 hover:text-[var(--chrono-orange)] break-words">{{ $topic->title }}</a>
                                        </td>
                                        <td class="py-3 pr-4">
                                            <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-[0.65rem] uppercase tracking-wider {{ $badgeClass }}">{{ $badgeText }}</span>
                                        </td>
                                        <td class="py-3 pr-4 font-digital text-slate-300">
                                            {{ $currentStep }}/{{ $totalSteps }}
                                            <div class="mt-0.5 text-[0.6rem] text-slate-500">{{ implode(' → ', $ladder) }}d</div>
                                        </td>
                                        <td class="py-3 pr-4 text-slate-300">
                                            @if ($topic->status === 'graduated')
                                                <span class="text-slate-500">mastered {{ $topic->graduated_at?->format('M j, Y') }}</span>
                                            @elseif ($topic->status === 'paused')
                                                <span class="text-slate-500">until {{ $topic->paused_until?->format('M j, Y') ?? '—' }}</span>
                                            @else
                                                {{ $topic->next_due_date?->format('M j, Y') ?? '—' }}
                                                @if ((int) $topic->overdue_days > 0)
                                                    <span class="ml-1 text-[0.65rem] text-rose-300">(+{{ $topic->overdue_days }}d overdue)</span>
                                                @endif
                                            @endif
                                        </td>
                                        <td class="py-3">
                                            <div class="flex flex-wrap items-center justify-end gap-1.5">
                                                @if ($topic->status === 'active')
                                                    <form method="POST" action="{{ route('revisions.pause', $topic) }}" class="inline-flex items-center gap-1">
                                                        @csrf
                                                        <input type="date" name="until" required
                                                               min="{{ $today->toDateString() }}"
                                                               aria-label="Pause until date"
                                                               class="rounded-md border border-slate-700 bg-slate-950/60 px-1.5 py-1 text-[0.7rem] text-slate-300 focus:outline-none">
                                                        <button type="submit" title="Pause this topic until the chosen date"
                                                                class="rounded-md border border-slate-700 hover:border-amber-400/60 hover:text-amber-300 px-2 py-1 text-xs text-slate-300 transition-colors">
                                                            Pause
                                                        </button>
                                                    </form>
                                                @elseif ($topic->status === 'paused')
                                                    <form method="POST" action="{{ route('revisions.resume', $topic) }}" class="inline-flex">
                                                        @csrf
                                                        <button type="submit"
                                                                class="rounded-md border border-slate-700 hover:border-emerald-400/60 hover:text-emerald-300 px-2 py-1 text-xs text-slate-300 transition-colors">
                                                            Resume
                                                        </button>
                                                    </form>
                                                @endif

                                                @if ($topic->status === 'needs_relearn')
                                                    <form method="POST" action="{{ route('revisions.relearn', $topic) }}" class="inline-flex">
                                                        @csrf
                                                        <button type="submit" title="Reset to step 1 (history kept)"
                                                                class="rounded-md border border-slate-700 hover:border-[var(--chrono-blue)]/60 hover:text-[var(--chrono-blue)] px-2 py-1 text-xs text-slate-300 transition-colors">
                                                            ↺ Re-learn
                                                        </button>
                                                    </form>
                                                @endif

                                                <form method="POST" action="{{ route('revisions.destroy', $topic) }}" class="inline-flex"
                                                      data-hold-confirm="Remove {{ addslashes($topic->title) }}? Its review history is deleted with it."
                                                      onsubmit="return this.dataset.holdConfirmed === '1' || confirm('Remove {{ addslashes($topic->title) }}? Its review history is deleted with it.');">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" title="Delete this topic — press and hold"
                                                            class="rounded-md border border-rose-500/30 hover:border-rose-400 hover:bg-rose-500/10 px-2 py-1 text-xs text-rose-300 transition-colors">
                                                        Delete
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach
        @endif
    </section>
@endsection