<?php

namespace App\Services;

use App\Models\DailyTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Daily / Yearly to-do tasks (TASKS_FEATURE_TRACKER.md §3).
 *
 * Pure-ish computation kept out of the controller: the rollover sweep is
 * idempotent (safe to run on every page load, like the revision policies),
 * completion stamps are centralized, and the yearly cap lives here so the
 * backup-restore path can bypass HTTP validation without losing it.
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
     * @return int number of tasks rolled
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
     * Create a yearly task. Enforces the 10-per-year cap (tracker T5) —
     * the count includes completed items so the list never silently
     * outgrows the user's stated intent of "10 necessary things".
     *
     * @throws ValidationException when the year's list is already full
     */
    public function createYearly(User $user, string $title, ?string $description, int $year, ?CarbonImmutable $targetDate = null): DailyTask
    {
        if ($this->yearlyCount($user, $year) >= DailyTask::YEARLY_LIMIT) {
            // Dedicated key (not 'title'): the Tasks page has TWO forms
            // posting to the same endpoint, and a 'title' error would render
            // under the daily form too — confusing. 'yearly_title' scopes
            // the message to the yearly form only.
            throw ValidationException::withMessages([
                'yearly_title' => $year.' is already full — yearly lists hold '.DailyTask::YEARLY_LIMIT.' necessary things. Complete or delete one first.',
            ]);
        }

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
     * How many yearly tasks (pending + completed) exist for a year.
     */
    public function yearlyCount(User $user, int $year): int
    {
        return DailyTask::query()
            ->yearly()
            ->withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('year', $year)
            ->count();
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