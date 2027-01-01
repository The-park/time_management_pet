@extends('layouts.app')

@section('page_title', 'Tasks')

@section('content')
    @php
        $todayLabel = $today->format('l, F j, Y');
        $pendingCount = $pendingDaily->count();
        $rolledCount = $pendingDaily->filter(fn ($t) => $t->isRolledOver())->count();
        // Yearly lists are uncapped (tracker T5/A10): progress is
        // completed ÷ total-of-whatever-the-user-listed.
        $yearlyTotal = $yearly->count();
        $yearlyDone = $yearly->where('status', 'completed')->count();
        $yearlyPct = $yearlyTotal > 0 ? (int) round(($yearlyDone / $yearlyTotal) * 100) : 0;
    @endphp

    {{-- Header — calm surface panel; no decorative accent washes (60–30–10). --}}
    <div class="chrono-panel rounded-2xl p-6 md:p-8 mb-6">
        <div class="flex flex-col md:flex-row md:items-end md:justify-between gap-4">
            <div>
                <h1 class="font-display text-3xl tracking-[0.3em] uppercase">Tasks</h1>
                <p class="text-slate-300 text-sm mt-2">{{ $todayLabel }}</p>
            </div>
            <div class="flex gap-3">
                <div class="rounded-xl border border-slate-800/60 bg-slate-900/40 px-4 py-3 text-center">
                    <div class="font-digital text-2xl text-slate-100">{{ $pendingCount }}</div>
                    <div class="text-[0.6rem] uppercase tracking-wider text-slate-500 mt-0.5">Daily open</div>
                </div>
                <div class="rounded-xl border border-slate-800/60 bg-slate-900/40 px-4 py-3 text-center">
                    <div class="font-digital text-2xl {{ $rolledCount > 0 ? 'text-amber-300' : 'text-slate-100' }}">{{ $rolledCount }}</div>
                    <div class="text-[0.6rem] uppercase tracking-wider text-slate-500 mt-0.5">Rolled over</div>
                </div>
                <div class="rounded-xl border border-slate-800/60 bg-slate-900/40 px-4 py-3 text-center">
                    <div class="font-digital text-2xl text-slate-100">{{ $yearlyDone }}/{{ $yearlyTotal }}</div>
                    <div class="text-[0.6rem] uppercase tracking-wider text-slate-500 mt-0.5">{{ $year }} done</div>
                </div>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-5 gap-6">
        {{-- ============ Daily column ============ --}}
        <div class="lg:col-span-3 space-y-6">
            {{-- Add daily task --}}
            <section class="chrono-panel rounded-2xl p-6 md:p-8">
                <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-4">Add a daily task</h2>
                <form method="POST" action="{{ route('tasks.store') }}" class="space-y-3" data-live-validate>
                    @csrf
                    <input type="hidden" name="kind" value="daily">
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                        <div class="md:col-span-2">
                            <label for="task_title" class="block text-[0.65rem] uppercase tracking-wider text-slate-500 mb-1.5">What needs doing?</label>
                            <input type="text" id="task_title" name="title" maxlength="500" required
                                placeholder="e.g. Finish CEH M05 lab"
                                class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100 placeholder-slate-500 focus:border-[var(--chrono-blue)] focus:outline-none">
                        </div>
                        <div>
                            <label for="task_due" class="block text-[0.65rem] uppercase tracking-wider text-slate-500 mb-1.5">Due (default: today)</label>
                            <input type="date" id="task_due" name="due_date"
                                class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100 focus:border-[var(--chrono-blue)] focus:outline-none"
                                style="color-scheme: dark">
                        </div>
                    </div>
                    <div>
                        <label for="task_desc" class="block text-[0.65rem] uppercase tracking-wider text-slate-500 mb-1.5">Details (optional)</label>
                        <textarea id="task_desc" name="description" rows="2" maxlength="2000"
                            placeholder="Anything worth remembering when this task resurfaces…"
                            class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100 placeholder-slate-500 leading-relaxed focus:border-[var(--chrono-blue)] focus:outline-none resize-none"></textarea>
                    </div>
                    @error('title')
                        <p class="text-xs text-rose-400" aria-live="polite">{{ $message }}</p>
                    @enderror
                    <div class="flex justify-end">
                        <button type="submit"
                            class="inline-flex items-center gap-2 rounded-md bg-[var(--chrono-orange)] hover:opacity-90 text-slate-950 font-semibold px-4 py-2 text-sm transition-colors">
                            Add task
                        </button>
                    </div>
                </form>
            </section>
            {{-- Pending daily queue --}}
            <section class="chrono-panel rounded-2xl p-6 md:p-8">
                <div class="flex items-baseline justify-between gap-3 mb-4">
                    <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300">To do</h2>
                    <span class="text-xs text-slate-500">{{ $pendingCount }} {{ Str::plural('task', $pendingCount) }} open</span>
                </div>

                @if ($pendingDaily->isEmpty())
                    <p class="chrono-empty rounded-xl border border-dashed px-4 py-6 text-center text-sm text-slate-500">Nothing pending — add your first task above, or enjoy the clear list. 🎉</p>
                @else
                    <ul class="space-y-2.5">
                        @foreach ($pendingDaily as $task)
                            @php
                                $isToday = $task->due_date && $task->due_date->isSameDay($today);
                                $isFuture = $task->due_date && $task->due_date->gt($today);
                                $overdueDays = $task->due_date && $task->due_date->lt($today)
                                    ? (int) $task->due_date->diffInDays($today)
                                    : 0;
                            @endphp
                            <li class="rounded-xl border p-3.5 flex items-start gap-3
                                {{ $isToday ? 'border-slate-700 bg-slate-900/40' : ($isFuture ? 'border-slate-800/60 bg-slate-950/40' : 'border-amber-500/30 bg-amber-500/5') }}">
                                <form method="POST" action="{{ route('tasks.complete', $task) }}" class="shrink-0 mt-0.5">
                                    @csrf
                                    <button type="submit"
                                        title="Mark done"
                                        aria-label="Mark '{{ $task->title }}' done"
                                        class="tap-expand h-5 w-5 rounded-md border border-slate-600 hover:border-emerald-400 hover:bg-emerald-500/20 transition-colors flex items-center justify-center text-transparent hover:text-emerald-300 text-xs">✓</button>
                                </form>
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm text-slate-100 break-words">{{ $task->title }}</p>
                                    @if ($task->description)
                                        <p class="text-xs text-slate-400 mt-1 break-words">{{ $task->description }}</p>
                                    @endif
                                    <div class="mt-1.5 flex flex-wrap items-center gap-2 text-[0.65rem]">
                                        @if ($task->isRolledOver() && $task->rolled_from)
                                            <span class="rounded-full border border-amber-500/40 bg-amber-500/10 px-2 py-0.5 text-amber-300"
                                                title="This task rolled forward {{ $task->rollover_count }} {{ Str::plural('time', $task->rollover_count) }} — original due date kept.">
                                                ↻ Rolled over from {{ $task->rolled_from->format('M j, Y') }}
                                            </span>
                                        @endif
                                        @if ($task->due_date)
                                            <span class="rounded-full border px-2 py-0.5
                                                {{ $isToday ? 'border-[var(--chrono-blue)]/40 bg-[var(--chrono-blue)]/10 text-[var(--chrono-blue)]' : ($isFuture ? 'border-slate-700 text-slate-400' : 'border-amber-500/40 text-amber-300') }}">
                                                {{ $isToday ? 'Due today' : ($isFuture ? 'Due '.$task->due_date->format('M j') : 'Overdue by '.$overdueDays.' '.Str::plural('day', $overdueDays)) }}
                                            </span>
                                        @endif
                                        @if ($task->rollover_count > 1)
                                            <span class="text-slate-500">{{ $task->rollover_count }}× rolled</span>
                                        @endif
                                    </div>
                                </div>
                                <form method="POST" action="{{ route('tasks.destroy', $task) }}" class="shrink-0"
                                    data-hold-confirm="Delete this task? Its history goes with it."
                                    onsubmit="return this.dataset.holdConfirmed === '1' || confirm('Delete this task? Its history goes with it.');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" title="Delete task — press and hold" aria-label="Delete '{{ $task->title }}' (press and hold)"
                                        class="tap-expand text-slate-600 hover:text-rose-400 transition-colors text-sm px-1">✕</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
            {{-- Completed daily tasks, grouped by the day they were done (T4) --}}
            @if ($completedByDay->isNotEmpty())
                <section class="chrono-panel rounded-2xl p-6 md:p-8">
                    <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300 mb-4">Completed</h2>
                    <div class="space-y-5">
                        @foreach ($completedByDay as $dayKey => $dayTasks)
                            <div>
                                <h3 class="text-[0.65rem] uppercase tracking-[0.2em] text-emerald-300 mb-2">
                                    {{ \Carbon\CarbonImmutable::parse($dayKey)->isSameDay($today)
                                        ? 'Today'
                                        : \Carbon\CarbonImmutable::parse($dayKey)->format('l, F j, Y') }}
                                    · {{ $dayTasks->count() }} {{ Str::plural('task', $dayTasks->count()) }}
                                </h3>
                                <ul class="space-y-1.5">
                                    @foreach ($dayTasks as $task)
                                        <li class="rounded-lg border border-slate-800/60 bg-slate-950/40 px-3 py-2 flex items-center gap-3">
                                            <span class="text-emerald-300 shrink-0" aria-hidden="true">✓</span>
                                            <div class="min-w-0 flex-1">
                                                <span class="text-sm text-slate-400 line-through break-words">{{ $task->title }}</span>
                                                @if ($task->completed_at)
                                                    <span class="ml-2 text-[0.65rem] text-slate-600">{{ $task->completed_at->format('g:i A') }}</span>
                                                @endif
                                            </div>
                                            <form method="POST" action="{{ route('tasks.reopen', $task) }}" class="shrink-0">
                                                @csrf
                                                <button type="submit" title="Reopen — back to the to-do list"
                                                    class="text-[0.65rem] uppercase tracking-wider text-slate-500 hover:text-[var(--chrono-blue)] transition-colors">Reopen</button>
                                            </form>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                    <p class="mt-4 text-[0.65rem] text-slate-500">
                        Tasks completed on the same day always appear together here — and on that day's
                        <a href="{{ route('history.index') }}" class="text-[var(--chrono-blue)] hover:underline">history report</a>.
                    </p>
                </section>
            @endif
        </div>
        {{-- ============ Yearly column ============ --}}
        <div class="lg:col-span-2 space-y-6">
            <section class="chrono-panel rounded-2xl p-6 md:p-8">
                <div class="flex items-baseline justify-between gap-3 mb-1">
                    <h2 class="font-display text-sm uppercase tracking-[0.3em] text-slate-300">{{ $year }} · Necessary things</h2>
                    <span class="text-xs {{ $yearlyTotal > 0 && $yearlyDone >= $yearlyTotal ? 'text-emerald-300' : 'text-slate-500' }}">{{ $yearlyDone }}/{{ $yearlyTotal }} done</span>
                </div>
                <p class="text-xs text-slate-500 mb-3">Everything that must happen this year. List as many as you like, then work through them and check them off.</p>

                <div class="chrono-bar h-1.5 rounded-full bg-slate-800/80 overflow-hidden mb-5" role="progressbar"
                    aria-valuenow="{{ $yearlyPct }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ $year }} yearly progress">
                    <div class="h-full rounded-full bg-emerald-400/80" style="width: 100%; transform: scaleX({{ number_format($yearlyPct / 100, 4) }});"></div>
                </div>

                <form method="POST" action="{{ route('tasks.store') }}" class="space-y-3 mb-5" data-live-validate>
                    @csrf
                    <input type="hidden" name="kind" value="yearly">
                    <input type="hidden" name="year" value="{{ $year }}">
                    <div>
                        <label for="yearly_title" class="block text-[0.65rem] uppercase tracking-wider text-slate-500 mb-1.5">Add to {{ $year }}</label>
                        <input type="text" id="yearly_title" name="title" maxlength="500" required
                            placeholder="e.g. Renew passport"
                            class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100 placeholder-slate-500 focus:border-emerald-500/60 focus:outline-none">
                    </div>
                    <div>
                        <label for="yearly_target" class="block text-[0.65rem] uppercase tracking-wider text-slate-500 mb-1.5">Target date (optional)</label>
                        <input type="date" id="yearly_target" name="due_date"
                            class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100 focus:border-emerald-500/60 focus:outline-none"
                            style="color-scheme: dark">
                    </div>
                    @error('title')
                        <p class="text-xs text-rose-400" aria-live="polite">{{ $message }}</p>
                    @enderror
                    <div class="flex justify-end">
                        <button type="submit"
                            class="inline-flex items-center gap-2 rounded-md border border-emerald-500/50 hover:bg-emerald-500/15 text-emerald-300 font-semibold px-4 py-2 text-sm transition-colors">
                            Add to {{ $year }}
                        </button>
                    </div>
                </form>
                @if ($yearly->isEmpty())
                    <p class="chrono-empty rounded-xl border border-dashed px-4 py-6 text-center text-sm text-slate-500">No yearly goals yet — list everything {{ $year }} must deliver. As many as you want.</p>
                @else
                    <ul class="space-y-2">
                        @foreach ($yearly as $task)
                            <li class="rounded-xl border p-3 flex items-start gap-3
                                {{ $task->status === 'completed' ? 'border-emerald-500/25 bg-emerald-500/5' : 'border-slate-800/60 bg-slate-950/40' }}">
                                @if ($task->status === 'completed')
                                    <form method="POST" action="{{ route('tasks.reopen', $task) }}" class="shrink-0 mt-0.5">
                                        @csrf
                                        <button type="submit" title="Reopen" aria-label="Reopen '{{ $task->title }}'"
                                            class="h-5 w-5 rounded-md border border-emerald-400 bg-emerald-500/30 flex items-center justify-center text-emerald-200 text-xs">✓</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('tasks.complete', $task) }}" class="shrink-0 mt-0.5">
                                        @csrf
                                        <button type="submit" title="Mark done" aria-label="Mark '{{ $task->title }}' done"
                                            class="tap-expand h-5 w-5 rounded-md border border-slate-600 hover:border-emerald-400 hover:bg-emerald-500/20 transition-colors flex items-center justify-center text-transparent hover:text-emerald-300 text-xs">✓</button>
                                    </form>
                                @endif
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm break-words {{ $task->status === 'completed' ? 'text-slate-500 line-through' : 'text-slate-100' }}">{{ $task->title }}</p>
                                    @if ($task->description)
                                        <p class="text-xs text-slate-500 mt-0.5 break-words">{{ $task->description }}</p>
                                    @endif
                                    @if ($task->isCarriedOver() && $task->carried_from_year)
                                        <p class="mt-1.5">
                                            <span class="rounded-full border border-amber-500/40 bg-amber-500/10 px-2 py-0.5 text-[0.65rem] text-amber-300"
                                                title="This task was not completed in {{ $task->carried_from_year }}, so it rolled into {{ $year }} automatically.">
                                                ↻ Carried over from {{ $task->carried_from_year }}
                                            </span>
                                        </p>
                                    @endif
                                    @if ($task->due_date)
                                        <p class="mt-1 text-[0.65rem] text-slate-500">
                                            Target: {{ $task->due_date->format('M j, Y') }}
                                            @if ($task->status !== 'completed' && $task->due_date->lt($today))
                                                <span class="text-rose-400">· past target</span>
                                            @endif
                                        </p>
                                    @endif
                                </div>
                                <form method="POST" action="{{ route('tasks.destroy', $task) }}" class="shrink-0"
                                    data-hold-confirm="Delete this yearly goal?"
                                    onsubmit="return this.dataset.holdConfirmed === '1' || confirm('Delete this yearly goal?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" title="Delete — press and hold" aria-label="Delete '{{ $task->title }}' (press and hold)"
                                        class="tap-expand text-slate-600 hover:text-rose-400 transition-colors text-sm px-1">✕</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="rounded-2xl border border-slate-800/60 bg-slate-900/30 p-5">
                <p class="text-[0.65rem] text-slate-500 leading-relaxed">
                    🔒 Task titles and details are encrypted in storage — the same protection as your daily logs.
                    They are included in your email backup file and restored with it.
                    Missed daily tasks roll over automatically and keep a "rolled over from" trail.
                    Yearly tasks still open when the year changes carry over into the new year automatically.
                </p>
            </section>
        </div>
    </div>
@endsection