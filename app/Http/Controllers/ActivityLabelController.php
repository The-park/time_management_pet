<?php

namespace App\Http\Controllers;

use App\Models\ActivityLabel;
use App\Models\TimeBlock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ActivityLabelController extends Controller
{
    private const CATEGORY_COLORS = [
        'productive' => '#0f766e',
        'wasted' => '#be123c',
        'neutral' => '#64748b',
    ];

    public function index(Request $request)
    {
        $timezone = $request->user()->timezone ?: 'UTC';
        $now = CarbonImmutable::now($timezone);
        $monthStart = $now->startOfMonth();
        $yearStart = $now->startOfYear();
        $labels = ActivityLabel::query()
            ->withCount('timeBlocks')
            ->orderBy('is_archived')
            ->orderBy('name')
            ->get();
        $blocks = TimeBlock::withoutGlobalScopes()
            ->where('user_id', $request->user()->id)
            ->where('duration_seconds', '>', 0)
            ->whereNotNull('custom_label_id')
            ->get(['custom_label_id', 'duration_seconds', 'start_time']);

        $summaries = $labels->map(function (ActivityLabel $label) use ($blocks, $monthStart, $yearStart) {
            $owned = $blocks->where('custom_label_id', $label->id);
            return [
                'label' => $label,
                'month_seconds' => (int) $owned->where('start_time', '>=', $monthStart)->sum('duration_seconds'),
                'year_seconds' => (int) $owned->where('start_time', '>=', $yearStart)->sum('duration_seconds'),
                'total_seconds' => (int) $owned->sum('duration_seconds'),
            ];
        });

        return view('labels.index', [
            'summaries' => $summaries,
            'monthSeconds' => (int) $blocks->where('start_time', '>=', $monthStart)->sum('duration_seconds'),
            'yearSeconds' => (int) $blocks->where('start_time', '>=', $yearStart)->sum('duration_seconds'),
            'totalSeconds' => (int) $blocks->sum('duration_seconds'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $this->ensureUniqueName($request->user(), $data['name']);
        $label = ActivityLabel::create([
            ...$data,
            'user_id' => $request->user()->id,
            'is_archived' => false,
        ]);

        return redirect()->route('labels.index')
            ->with('toast', "Label '{$label->name}' created.");
    }

    public function edit(ActivityLabel $activityLabel)
    {
        $this->authorize('view', $activityLabel);
        return view('labels.edit', ['activityLabel' => $activityLabel]);
    }

    public function update(Request $request, ActivityLabel $activityLabel)
    {
        $this->authorize('update', $activityLabel);
        $data = $this->validated($request);
        $this->ensureUniqueName($request->user(), $data['name'], $activityLabel->id);

        DB::transaction(function () use ($activityLabel, $data) {
            $activityLabel->fill($data)->save();
            TimeBlock::withoutGlobalScopes()
                ->where('user_id', $activityLabel->user_id)
                ->where('custom_label_id', $activityLabel->id)
                ->update([
                    'custom_label_name' => $activityLabel->name,
                    'category' => $activityLabel->category,
                    'category_manual' => true,
                ]);
        });

        return redirect()->route('labels.index')
            ->with('toast', "Label '{$activityLabel->name}' and its history were updated.");
    }

    public function archive(ActivityLabel $activityLabel)
    {
        $this->authorize('update', $activityLabel);
        $activityLabel->forceFill(['is_archived' => true])->save();

        return redirect()->route('labels.index')
            ->with('toast', "Label '{$activityLabel->name}' archived. Existing history is preserved.");
    }

    public function unarchive(ActivityLabel $activityLabel)
    {
        $this->authorize('update', $activityLabel);
        $activityLabel->forceFill(['is_archived' => false])->save();

        return redirect()->route('labels.index')
            ->with('toast', "Label '{$activityLabel->name}' is active again.");
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'category' => ['required', Rule::in(['productive', 'wasted', 'neutral'])],
            'focus_area' => ['sometimes', 'required', Rule::in(['study', 'life', 'recovery', 'other'])],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        // Older clients did not send focus_area. New labels default to life;
        // updates retain the existing value instead of silently resetting it.
        if (! array_key_exists('focus_area', $data)) {
            $existingLabel = $request->route('activityLabel');
            $data['focus_area'] = $existingLabel instanceof ActivityLabel
                ? ($existingLabel->focus_area ?? 'life')
                : 'life';
        }

        $data['name'] = trim($data['name']);
        if ($data['name'] === '') {
            throw ValidationException::withMessages(['name' => 'Label name cannot be blank.']);
        }
        $data['color'] = ($data['color'] ?? null) ?: self::CATEGORY_COLORS[$data['category']];
        return $data;
    }

    private function ensureUniqueName(User $user, string $name, ?int $ignoreId = null): void
    {
        $query = ActivityLabel::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)]);
        if ($ignoreId !== null) $query->where('id', '!=', $ignoreId);
        if ($query->exists()) {
            throw ValidationException::withMessages([
                'name' => 'You already have a label with this name.',
            ]);
        }
    }
}
