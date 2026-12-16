@extends('layouts.app')

@section('page_title', 'Edit activity label')

@section('content')
    <div class="max-w-2xl mx-auto">
        <header class="mb-6">
            <h1 class="font-display text-2xl uppercase tracking-[0.2em] text-slate-100">Edit activity label</h1>
            <p class="mt-2 text-sm text-slate-400">Changing the name or classification updates all blocks that use this label.</p>
        </header>
        <section class="chrono-panel rounded-2xl p-6">
            @include('labels.partials.form', [
                'activityLabel' => $activityLabel,
                'action' => route('labels.update', $activityLabel),
                'method' => 'PUT',
                'submitLabel' => 'Save changes',
            ])
        </section>
    </div>
@endsection
