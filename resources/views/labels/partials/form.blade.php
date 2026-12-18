@php
    $categoryValue = old('category', $activityLabel?->category ?? 'productive');
    $focusAreaValue = old('focus_area', $activityLabel?->focus_area ?? 'life');
    $colorValue = old('color', $activityLabel?->color ?? '#0f766e');
@endphp
<form method="POST" action="{{ $action }}" class="space-y-4">
    @csrf
    @if(($method ?? 'POST') === 'PUT') @method('PUT') @endif
    <div>
        <label for="name" class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1">Label name</label>
        <input id="name" name="name" type="text" required maxlength="80"
            value="{{ old('name', $activityLabel?->name) }}"
            placeholder="e.g. Study, Job, Reels, Helping at home"
            class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100 placeholder-slate-500">
        @error('name')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
    </div>
    <div>
        <label for="focus_area" class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1">Focus area</label>
        <select id="focus_area" name="focus_area" required
            class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
            @foreach (['study' => 'Study', 'life' => 'Life', 'recovery' => 'Recovery', 'other' => 'Other'] as $value => $text)
                <option value="{{ $value }}" @selected($focusAreaValue === $value)>{{ $text }}</option>
            @endforeach
        </select>
        <p class="mt-1 text-xs text-slate-500">Study includes this label in study reports, independently of its classification. Existing labels default to Life.</p>
        @error('focus_area')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div>
            <label for="category" class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1">Classification</label>
            <select id="category" name="category" required
                class="w-full rounded-lg bg-slate-900/70 border border-slate-700 px-3 py-2 text-slate-100">
                @foreach (['productive' => 'Productive', 'wasted' => 'Wasted', 'neutral' => 'Neutral'] as $value => $text)
                    <option value="{{ $value }}" @selected($categoryValue === $value)>{{ $text }}</option>
                @endforeach
            </select>
            @error('category')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="color" class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1">Display color</label>
            <input id="color" name="color" type="color" value="{{ $colorValue }}"
                class="h-10 w-20 rounded-lg bg-slate-900/70 border border-slate-700 p-1 cursor-pointer">
            @error('color')<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
        </div>
    </div>
    <p class="text-xs text-slate-500">Classification drives efficiency math. The label name and color make it recognizable in your history.</p>
    <div class="flex items-center gap-2">
        <button type="submit" class="rounded-lg bg-[var(--chrono-blue)] text-slate-950 font-semibold px-4 py-2 text-sm hover:opacity-90">
            {{ $submitLabel }}
        </button>
        <a href="{{ route('labels.index') }}" class="rounded-lg border border-slate-600 px-4 py-2 text-sm text-slate-300">Cancel</a>
    </div>
</form>
