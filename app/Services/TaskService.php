<?php

namespace App\Services;

use App\Models\DailyTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Daily / Yearly to-do tasks (TASKS_FEATURE_TRACKER.md §3).
 *
 * Pure-ish computation kept out of the controller: the rollover sweep is
 * idempotent (safe to run on every page load, like the revision policies)
 * and completion stamps are centralized. Yearly lists are uncapped —
 * list as many necessary things as you want and work through them.
 */
class TaskService
{
    /**
     * The user's "today" in their own timezone — same rule the revision
     * scheduler and dashboard use.
     */
    public function today(User $user): CarbonImmutable
    {
        return CarbonImmutable::today($user->timezone ?: config('app.timezone', 'UTC'));
    }

    /**
     * Idempotent rollover sweep (tracker T2): every pending daily task whose
     * due_date is in the past rolls forward to today. `rolled_from` keeps
     * the FIRST missed day (so a task missed Mon and never touched again
     * still says "rolled over from Mon" on Friday), and `rollover_count`
     * tracks how many days it has rolled. Completed tasks are never touched.
     *
     * Yearly carry-over (2027-01-01 fix): a pending yearly task whose
     * `year` is in the past is carried into the current year instead of
     * vanishing from the list when the calendar year changes.
     * `carried_from_year` keeps the FIRST year it was carried from (same
     * "original story" rule as `rolled_from`) and `rollover_count` counts
     * the carries. Completed yearly tasks stay on their original year —
     * only unfinished work rolls over.
     *
     * @return int number of tasks rolled/carried
     */
    public function applyRolloverPolicy(User $user, CarbonImmutable $today): int
    {
        $stale = DailyTask::query()
            ->daily()
            ->pending()
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', $today->toDateString())
            ->get();

        $rolled = 0;
        foreach ($stale as $task) {
            /** @var DailyTask $task */
            $task->rolled_from = $task->rolled_from ?? $task->due_date;
            $task->rollover_count = (int) $task->rollover_count + 1;
            $task->due_date = $today;
            $task->save();
            $rolled++;
        }

        // Yearly carry-over: pending tasks still stamped with an earlier
        // calendar year move into the user's current year. Idempotent —
        // once carried, `year` matches the current year and the row no
        // longer matches this query.
        $staleYearly = DailyTask::query()
            ->yearly()
            ->pending()
            ->whereNotNull('year')
            ->where('year', '<', (int) $today->year)
            ->get();

        foreach ($staleYearly as $task) {
            /** @var DailyTask $task */
            $task->carried_from_year = $task->carried_from_year ?? $task->year;
            $task->rollover_count = (int) $task->rollover_count + 1;
            $task->year = (int) $today->year;
            $task->save();
            $rolled++;
        }

        return $rolled;
    }

    /**
     * Create a daily task. due_date defaults to the user's today.
     */
    public function createDaily(User $user, string $title, ?string $description, ?CarbonImmutable $dueDate = null): DailyTask
    {
        return DailyTask::create([
            'user_id' => $user->id,
            'kind' => DailyTask::KIND_DAILY,
            'title' => $title,
            'description' => $description,
            'due_date' => $dueDate ?? $this->today($user),
            'status' => DailyTask::STATUS_PENDING,
        ]);
    }

    /**
     * Create a yearly task. Yearly lists are UNCAPPED (requirement
     * revision, 24-Dec-2026 — tracker T5/A10): the user lists as many
     * necessary things as they want and completes them at their own pace.
     */
    public function createYearly(User $user, string $title, ?string $description, int $year, ?CarbonImmutable $targetDate = null): DailyTask
    {
        return DailyTask::create([
            'user_id' => $user->id,
            'kind' => DailyTask::KIND_YEARLY,
            'title' => $title,
            'description' => $description,
            'due_date' => $targetDate,
            'status' => DailyTask::STATUS_PENDING,
            'year' => $year,
        ]);
    }

    /**
     * Mark a task complete (tracker T3). Idempotent: re-completing keeps
     * the ORIGINAL completion timestamp so same-day grouping (T4) stays
     * honest even if the user double-taps.
     */
    public function complete(DailyTask $task, CarbonImmutable $when): DailyTask
    {
        if ($task->status !== DailyTask::STATUS_COMPLETED) {
            $task->status = DailyTask::STATUS_COMPLETED;
            $task->completed_at = $when;
            $task->save();
        }

        return $task;
    }

    /**
     * Undo a completion — back to pending. The task keeps its due_date and
     * rollover trail; it simply re-enters the pending queue.
     */
    public function reopen(DailyTask $task): DailyTask
    {
        if ($task->status === DailyTask::STATUS_COMPLETED) {
            $task->status = DailyTask::STATUS_PENDING;
            $task->completed_at = null;
            $task->save();
        }

        return $task;
    }

    /**
     * Daily tasks completed on a given calendar day, ordered by completion
     * time (tracker T4 — powers the history day page section).
     */
    public function completedOn(User $user, CarbonImmutable $day): Collection
    {
        return DailyTask::query()
            ->daily()
            ->completed()
            ->whereDate('completed_at', $day->toDateString())
            ->orderBy('completed_at')
            ->get();
    }
}