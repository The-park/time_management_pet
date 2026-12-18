@extends('layouts.app')

@section('page_title', 'Activity labels')

@section('content')
    @php
        $formatHours = function (int $seconds): string {
            $minutes = (int) round($seconds / 60);
            $hours = intdiv($minutes, 60);
            $remaining = $minutes % 60;
            return $hours > 0 ? "{$hours}h {$remaining}m" : "{$remaining}m";
        };
    @endphp
    <div class="space-y-8">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="font-display text-2xl uppercase tracking-[0.2em] text-slate-100">Activity labels</h1>
                <p class="mt-2 text-sm text-slate-400">Create meaningful names for your activities, then compare how your time is spent.</p>
            </div>
            <a href="{{ route('dashboard') }}" class="rounded-lg border border-slate-700 px-3 py-2 text-xs text-slate-300 hover:text-slate-100">Back to dashboard</a>
        </header>

        <section class="chrono-panel rounded-2xl p-5 md:p-6">
            <h2 class="font-display text-sm uppercase tracking-[0.2em] text-slate-200">Create a new label</h2>
            <p class="mt-1 text-xs text-slate-400">Choose a recognizable activity name and the classification used for efficiency calculations.</p>
            <div class="mt-5">
                @include('labels.partials.form', [
                    'activityLabel' => null,
                    'action' => route('labels.store'),
                    'method' => 'POST',
                    'submitLabel' => 'Create label',
                ])
            </div>
        </section>

        <section class="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div class="rounded-xl border border-slate-800/60 bg-slate-900/40 p-4">
                <div class="text-xs uppercase tracking-[0.2em] text-slate-400">This month</div>
                <div class="mt-2 font-digital text-2xl text-slate-100">{{ $formatHours($monthSeconds) }}</div>
                <div class="mt-1 text-xs text-slate-500">time with activity labels</div>
            </div>
            <div class="rounded-xl border border-slate-800/60 bg-slate-900/40 p-4">
                <div class="text-xs uppercase tracking-[0.2em] text-slate-400">This year</div>
                <div class="mt-2 font-digital text-2xl text-slate-100">{{ $formatHours($yearSeconds) }}</div>
                <div class="mt-1 text-xs text-slate-500">time with activity labels</div>
            </div>
            <div class="rounded-xl border border-slate-800/60 bg-slate-900/40 p-4">
                <div class="text-xs uppercase tracking-[0.2em] text-slate-400">All time</div>
                <div class="mt-2 font-digital text-2xl text-slate-100">{{ $formatHours($totalSeconds) }}</div>
                <div class="mt-1 text-xs text-slate-500">time with activity labels</div>
            </div>
        </section>

        <section class="chrono-panel rounded-2xl overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-800/60">
                <h2 class="font-display text-sm uppercase tracking-[0.2em] text-slate-200">Label breakdown</h2>
                <p class="mt-1 text-xs text-slate-400">Archived labels remain in your history but cannot be assigned to new blocks.</p>
            </div>
            @if ($summaries->isEmpty())
                <div class="p-8 text-center text-sm text-slate-400">No activity labels yet. Create your first label above to start breaking down your time.</div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[760px] text-sm">
                        <thead class="bg-slate-900/50 text-xs uppercase tracking-[0.15em] text-slate-400">
                            <tr>
                                <th class="px-5 py-3 text-left font-medium">Label</th>
                                <th class="px-4 py-3 text-left font-medium">Type</th>
                                <th class="px-4 py-3 text-right font-medium">This month</th>
                                <th class="px-4 py-3 text-right font-medium">This year</th>
                                <th class="px-4 py-3 text-right font-medium">All time</th>
                                <th class="px-4 py-3 text-right font-medium">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($summaries as $summary)
                                @php($label = $summary['label'])
                                <tr class="border-t border-slate-800/60 {{ $label->is_archived ? 'opacity-55' : '' }}">
                                    <td class="px-5 py-3.5">
                                        <div class="flex items-center gap-2.5">
                                            <span class="inline-block h-3 w-3 shrink-0 rounded-full" style="background-color: {{ $label->color }}"></span>
                                            <div>
                                                <div class="font-medium text-slate-100">{{ $label->name }}</div>
                                                <div class="text-[0.65rem] text-slate-500">{{ ucfirst($label->focus_area ?? 'life') }}</div>
                                                @if ($label->is_archived)<div class="text-[0.65rem] uppercase tracking-wider text-slate-500">Archived</div>@endif
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3.5 capitalize text-slate-300">{{ $label->category }}</td>
                                    <td class="px-4 py-3.5 text-right text-slate-200">{{ $formatHours($summary['month_seconds']) }}</td>
                                    <td class="px-4 py-3.5 text-right text-slate-200">{{ $formatHours($summary['year_seconds']) }}</td>
                                    <td class="px-4 py-3.5 text-right text-slate-200">{{ $formatHours($summary['total_seconds']) }}</td>
                                    <td class="px-4 py-3.5">
                                        <div class="flex justify-end gap-2">
                                            <a href="{{ route('labels.edit', $label) }}" class="rounded-md border border-slate-700 px-2.5 py-1 text-xs text-slate-300 hover:text-slate-100">Edit</a>
                                            <form method="POST" action="{{ route($label->is_archived ? 'labels.unarchive' : 'labels.archive', $label) }}">
                                                @csrf
                                                <button type="submit" class="rounded-md border border-slate-700 px-2.5 py-1 text-xs text-slate-400 hover:text-slate-100">
                                                    {{ $label->is_archived ? 'Restore' : 'Archive' }}
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

    </div>
@endsection
