<?php

namespace App\Services;

use App\Models\Goal;
use App\Models\GoalLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GoalLifecycleService
{
    public function __construct(private UserCalendarService $calendar) {}

    public function ensureCanChange(Goal $goal, string $transition): void
    {
        if (! in_array($goal->status, ['active', 'missed'], true)) {
            throw ValidationException::withMessages([
                'goal' => "A {$goal->status} goal cannot be {$transition}.",
            ]);
        }
    }

    public function markOverdue(User $user, ?CarbonImmutable $now = null): int
    {
        $today = $this->calendar->now($user, $now)->toDateString();
        $goals = Goal::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereDate('target_date', '<', $today)
            ->get();

        $marked = 0;
        DB::transaction(function () use ($goals, &$marked, $today) {
            foreach ($goals as $candidate) {
                $goal = Goal::withoutGlobalScopes()
                    ->whereKey($candidate->id)
                    ->lockForUpdate()
                    ->first();
                if (! $goal || $goal->status !== 'active' || $goal->target_date->toDateString() >= $today) continue;

                $goal->forceFill(['status' => 'missed'])->save();
                GoalLog::withoutGlobalScopes()->create([
                    'goal_id' => $goal->id,
                    'user_id' => $goal->user_id,
                    'action' => GoalLog::ACTION_MISSED,
                    'old_value' => ['status' => 'active'],
                    'new_value' => ['status' => 'missed'],
                    'reason' => 'Deadline passed without completion.',
                ]);
                $marked++;
            }
        });

        return $marked;
    }
}
