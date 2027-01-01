<?php

namespace App\Http\Controllers;

use App\Models\DailyTask;
use App\Services\TaskService;
use Illuminate\Http\Request;

/**
 * Daily & Yearly to-do tasks (TASKS_FEATURE_TRACKER.md).
 *
 * `index` runs the idempotent rollover sweep first (so badges are fresh
 * AND pending yearly tasks from earlier years are carried into the current
 * year — the 2026→2027 fix), then splits the page into: pending daily
 * queue (most-overdue first), completed daily tasks grouped by completion
 * day (T4), and the current year's yearly list with its progress (T5).
 * Complete / reopen / delete act on either kind — route-model binding is
 * tenant-scoped by the model's BelongsToUser global scope, so other
 * users' tasks 404.
 */
class TaskController extends Controller
{
    public function __construct(private TaskService $tasks)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $today = $this->tasks->today($user);

        // Fresh badges: roll anything missed on earlier days forward.
        $this->tasks->applyRolloverPolicy($user, $today);

        $pendingDaily = DailyTask::query()
            ->daily()
            ->pending()
            ->orderBy('due_date')
            ->orderByRaw('COALESCE(rolled_from, due_date)')
            ->orderBy('id')
            ->get();

        // Completed daily tasks grouped by the day they were finished —
        // two tasks completed the same day always render together (T4).
        $completedByDay = DailyTask::query()
            ->daily()
            ->completed()
            ->whereNotNull('completed_at')
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->limit(120)
            ->get()
            ->groupBy(fn (DailyTask $t) => $t->completed_at->format('Y-m-d'));

        $year = (int) $today->year;
        // Current year's list PLUS any pending task still stamped with an
        // earlier year — belt-and-braces on top of the carry-over sweep:
        // a pending task must NEVER disappear just because the calendar
        // year changed (the "2026 task invisible in 2027" bug). Completed
        // tasks from earlier years stay on their own year's list.
        $yearly = DailyTask::query()
            ->yearly()
            ->where(function ($query) use ($year) {
                $query->where('year', $year)
                    ->orWhere(fn ($q) => $q
                        ->where('status', DailyTask::STATUS_PENDING)
                        ->where('year', '<', $year));
            })
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get();

        return view('tasks.index', [
            'today' => $today,
            'pendingDaily' => $pendingDaily,
            'completedByDay' => $completedByDay,
            'year' => $year,
            'yearly' => $yearly,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'kind' => ['required', 'string', \Illuminate\Validation\Rule::in(DailyTask::KINDS)],
            'title' => ['required', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:2000'],
            'due_date' => ['nullable', 'date', 'before_or_equal:2100-12-31'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ], [
            'title.required' => 'Give the task a name first.',
            'title.max' => 'Keep task titles under 500 characters.',
        ]);

        $user = $request->user();
        $title = trim($data['title']);
        $description = isset($data['description']) && trim($data['description']) !== ''
            ? trim($data['description'])
            : null;
        $dueDate = isset($data['due_date']) && trim((string) $data['due_date']) !== ''
            ? \Carbon\CarbonImmutable::parse($data['due_date'], $user->timezone ?: config('app.timezone', 'UTC'))->startOfDay()
            : null;

        if ($data['kind'] === DailyTask::KIND_YEARLY) {
            $year = (int) ($data['year'] ?? $this->tasks->today($user)->year);
            $this->tasks->createYearly($user, $title, $description, $year, $dueDate);

            return back()->with('toast', "'{$title}' added to your {$year} list.");
        }

        $this->tasks->createDaily($user, $title, $description, $dueDate);

        return back()->with('toast', "'{$title}' added to today's tasks.");
    }

    public function complete(Request $request, DailyTask $task)
    {
        $this->tasks->complete($task, $this->tasks->today($request->user()));

        return back()->with('toast', "'{$task->title}' done — nice work.");
    }

    public function reopen(Request $request, DailyTask $task)
    {
        $this->tasks->reopen($task);

        return back()->with('toast', "'{$task->title}' is back on the list.");
    }

    public function destroy(DailyTask $task)
    {
        $title = $task->title;
        $task->delete();

        return back()->with('toast', "'{$title}' deleted.");
    }
}