@php
    $stats = $stats ?? null;
    $tracking = $stats['study_tracking'] ?? false;
    $ratio = $tracking && ($stats['awake_ms'] ?? 0) > 0 ? $stats['study_efficiency_pct'].'%' : '—';
    $studyHours = $tracking ? $fmtHours($stats['study_ms']) : '—';
    $nonStudyHours = $tracking ? $fmtHours($stats['nonstudy_ms']) : '—';
@endphp
<div class="mt-5 rounded-xl border border-sky-500/30 bg-sky-500/5 p-4" data-study-section="{{ $key ?? 'day' }}">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h3 class="text-xs uppercase tracking-[0.2em] text-sky-300">Study efficiency</h3>
        <span class="font-digital text-xl text-sky-200" data-study-ratio>{{ $ratio }}</span>
    </div>
    <div class="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-xs">
        <span class="text-sky-200">Study <strong class="font-digital" data-study-hours>{{ $studyHours }}</strong></span>
        <span class="text-slate-400">Non-study <strong class="font-digital" data-study-nonstudy>{{ $nonStudyHours }}</strong></span>
    </div>
    <p class="mt-1 text-[0.65rem] text-slate-500" data-study-note>
        {{ $tracking ? 'Study hours ÷ awake time. Labels marked Study count independently of life classification.' : 'Add a label marked Study to enable study tracking.' }}
    </p>
</div>
