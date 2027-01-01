<?php

namespace Tests\Feature;

use App\Models\DailyTask;
use App\Models\User;
use App\Services\BackupRestoreService;
use App\Services\DataExportService;
use App\Services\TaskService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Daily & Yearly to-do tasks feature tests (TASKS_FEATURE_TRACKER.md).
 *
 * Covers creation + at-rest encryption (T7), the rollover policy and its
 * "rolled over from" badge (T2), complete/reopen semantics (T3), the
 * same-day grouping on the history day report (T4), the yearly 10-item
 * cap (T5), backup export/restore round-trip (T7), and tenant isolation.
 */
class TaskFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'timezone' => 'UTC',
            'status' => 'active',
        ], $attributes));
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::today('UTC');
    }

    private function task(User $user, array $attributes = []): DailyTask
    {
        return DailyTask::create(array_merge([
            'user_id' => $user->id,
            'kind' => DailyTask::KIND_DAILY,
            'title' => 'Finish CEH M05 lab',
            'due_date' => $this->today(),
            'status' => DailyTask::STATUS_PENDING,
        ], $attributes));
    }

    // ------------------------------------------------------------------
    // Creation + encryption (T1, T7)
    // ------------------------------------------------------------------

    public function test_user_can_create_a_daily_task_and_text_is_encrypted_at_rest(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->post('/tasks', [
                'kind' => 'daily',
                'title' => 'Buy groceries',
                'description' => 'Milk, eggs, coffee',
            ])
            ->assertRedirect();

        $task = DailyTask::query()->firstOrFail();
        $this->assertSame('Buy groceries', $task->title);
        $this->assertSame('daily', $task->kind);
        $this->assertSame($this->today()->toDateString(), $task->due_date->toDateString());

        // Raw storage must NOT contain the plaintext (encrypted cast).
        $raw = DB::table('daily_tasks')->where('id', $task->id)->value('title');
        $this->assertNotSame('Buy groceries', $raw);
        $rawDesc = DB::table('daily_tasks')->where('id', $task->id)->value('description');
        $this->assertNotSame('Milk, eggs, coffee', $rawDesc);
    }

    public function test_title_is_required(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->post('/tasks', ['kind' => 'daily', 'title' => ''])
            ->assertSessionHasErrors('title');

        $this->assertSame(0, DailyTask::count());
    }

    // ------------------------------------------------------------------
    // Rollover (T2)
    // ------------------------------------------------------------------

    public function test_missed_daily_task_rolls_over_keeping_the_first_missed_date(): void
    {
        $user = $this->user();
        $yesterday = $this->today()->subDay();
        $task = $this->task($user, [
            'title' => 'Water the plants',
            'due_date' => $yesterday,
        ]);

        $this->actingAs($user)->get('/tasks')->assertOk();

        $task->refresh();
        $this->assertSame($this->today()->toDateString(), $task->due_date->toDateString());
        $this->assertSame($yesterday->toDateString(), $task->rolled_from->toDateString());
        $this->assertSame(1, $task->rollover_count);

        // The badge renders the original date.
        $this->actingAs($user)->get('/tasks')
            ->assertSee('Rolled over from '.$yesterday->format('M j, Y'));
    }

    public function test_rollover_keeps_original_date_across_repeated_misses(): void
    {
        $user = $this->user();
        $threeDaysAgo = $this->today()->subDays(3);
        $task = $this->task($user, ['due_date' => $threeDaysAgo]);

        $this->actingAs($user)->get('/tasks');
        $task->refresh();
        $this->assertSame($threeDaysAgo->toDateString(), $task->rolled_from->toDateString());
        $this->assertSame(1, $task->rollover_count);

        // Simulate the task going stale again (due before today) and
        // sweeping once more — rolled_from must NOT move.
        $task->due_date = $this->today()->subDay();
        $task->save();
        $this->actingAs($user)->get('/tasks');

        $task->refresh();
        $this->assertSame($threeDaysAgo->toDateString(), $task->rolled_from->toDateString());
        $this->assertSame(2, $task->rollover_count);
        $this->assertSame($this->today()->toDateString(), $task->due_date->toDateString());
    }

    public function test_completed_and_future_tasks_never_roll(): void
    {
        $user = $this->user();
        $done = $this->task($user, [
            'title' => 'Already done',
            'due_date' => $this->today()->subWeek(),
            'status' => DailyTask::STATUS_COMPLETED,
            'completed_at' => $this->today()->subWeek(),
        ]);
        $future = $this->task($user, [
            'title' => 'Scheduled ahead',
            'due_date' => $this->today()->addWeek(),
        ]);

        $this->actingAs($user)->get('/tasks')->assertOk();

        $this->assertSame($this->today()->subWeek()->toDateString(), $done->refresh()->due_date->toDateString());
        $this->assertNull($done->rolled_from);
        $this->assertSame($this->today()->addWeek()->toDateString(), $future->refresh()->due_date->toDateString());
        $this->assertNull($future->rolled_from);
    }
    // ------------------------------------------------------------------
    // Completion semantics (T3, T4)
    // ------------------------------------------------------------------

    public function test_completing_a_task_stamps_completed_at_and_reopen_clears_it(): void
    {
        $user = $this->user();
        $task = $this->task($user);

        $this->actingAs($user)
            ->post("/tasks/{$task->id}/complete")
            ->assertRedirect();

        $task->refresh();
        $this->assertSame(DailyTask::STATUS_COMPLETED, $task->status);
        $this->assertNotNull($task->completed_at);

        $this->actingAs($user)
            ->post("/tasks/{$task->id}/reopen")
            ->assertRedirect();

        $task->refresh();
        $this->assertSame(DailyTask::STATUS_PENDING, $task->status);
        $this->assertNull($task->completed_at);
    }

    public function test_two_tasks_completed_same_day_appear_together_on_the_history_day_page(): void
    {
        $user = $this->user();
        $a = $this->task($user, ['title' => 'Send invoice to client']);
        $b = $this->task($user, ['title' => 'Book dentist appointment']);

        $service = app(TaskService::class);
        $when = $this->today()->setTime(10, 30);
        $service->complete($a, $when);
        $service->complete($b, $when->addHour());

        // Reviewing the day's logs (even "tomorrow") shows both together.
        $this->actingAs($user)
            ->get('/history/day/'.$this->today()->toDateString())
            ->assertOk()
            ->assertSee('Tasks completed this day')
            ->assertSee('Send invoice to client')
            ->assertSee('Book dentist appointment');
    }

    // ------------------------------------------------------------------
    // Yearly list (T5)
    // ------------------------------------------------------------------

    public function test_yearly_list_accepts_as_many_items_as_the_user_wants(): void
    {
        // Requirement revision (tracker T5/A10): the yearly list is
        // UNCAPPED — the user lists as many necessary things as they like.
        $user = $this->user();
        $year = (int) $this->today()->year;

        for ($i = 1; $i <= 15; $i++) {
            $this->actingAs($user)
                ->post('/tasks', ['kind' => 'yearly', 'year' => $year, 'title' => "Necessary thing {$i}"])
                ->assertRedirect();
        }

        $this->assertSame(15, DailyTask::query()->yearly()->count());
    }

    public function test_yearly_page_renders_progress_counter(): void
    {
        $user = $this->user();
        $year = (int) $this->today()->year;
        $this->task($user, ['kind' => DailyTask::KIND_YEARLY, 'year' => $year, 'title' => 'Renew passport']);

        // 1 listed, 0 completed → "0/1 done" (uncapped: total is whatever
        // the user listed, not a fixed 10).
        $this->actingAs($user)
            ->get('/tasks')
            ->assertOk()
            ->assertSee('Necessary things')
            ->assertSee('0/1 done');
    }

    // ------------------------------------------------------------------
    // Yearly carry-over across calendar years (2027-01-01 fix)
    // ------------------------------------------------------------------

    public function test_pending_yearly_task_from_previous_year_carries_over_and_stays_visible(): void
    {
        $user = $this->user();
        $lastYear = (int) $this->today()->subYear()->year;

        // Simulate a task added to last year's list while "today" is this year.
        $task = $this->task($user, [
            'kind' => DailyTask::KIND_YEARLY,
            'year' => $lastYear,
            'title' => 'Renew passport last year',
            'due_date' => null,
        ]);

        $this->actingAs($user)
            ->get('/tasks')
            ->assertOk()
            ->assertSee('Renew passport last year')
            ->assertSee('Carried over from '.$lastYear);

        $task->refresh();
        $this->assertSame((int) $this->today()->year, $task->year);
        $this->assertSame($lastYear, $task->carried_from_year);
        $this->assertSame(1, $task->rollover_count);
    }

    public function test_completed_yearly_task_is_never_carried_over(): void
    {
        $user = $this->user();
        $lastYear = (int) $this->today()->subYear()->year;

        $task = $this->task($user, [
            'kind' => DailyTask::KIND_YEARLY,
            'year' => $lastYear,
            'title' => 'Finished last year',
            'status' => DailyTask::STATUS_COMPLETED,
            'completed_at' => $this->today()->subYear(),
            'due_date' => null,
        ]);

        $this->actingAs($user)->get('/tasks')->assertOk();

        // Completed work stays on its original year forever — only pending
        // tasks roll over.
        $task->refresh();
        $this->assertSame($lastYear, $task->year);
        $this->assertNull($task->carried_from_year);
        $this->assertSame(0, $task->rollover_count);
    }

    public function test_yearly_carry_over_is_idempotent_and_keeps_the_first_year(): void
    {
        $user = $this->user();
        $lastYear = (int) $this->today()->subYear()->year;

        $task = $this->task($user, [
            'kind' => DailyTask::KIND_YEARLY,
            'year' => $lastYear,
            'title' => 'Renew insurance last year',
            'due_date' => null,
        ]);

        // Two page loads = two sweeps; the second must be a no-op.
        $this->actingAs($user)->get('/tasks')->assertOk();
        $this->actingAs($user)->get('/tasks')->assertOk();

        $task->refresh();
        $this->assertSame((int) $this->today()->year, $task->year);
        $this->assertSame($lastYear, $task->carried_from_year); // first year kept
        $this->assertSame(1, $task->rollover_count);            // counted once
    }

    // ------------------------------------------------------------------
    // Backup export / restore (T7)
    // ------------------------------------------------------------------

    public function test_backup_export_includes_daily_tasks_and_restore_round_trips(): void
    {
        $user = $this->user();
        $this->task($user, ['title' => 'Daily thing']);
        $this->task($user, [
            'kind' => DailyTask::KIND_YEARLY,
            'year' => (int) $this->today()->year,
            'title' => 'Yearly thing',
            'due_date' => null,
        ]);

        $payload = app(DataExportService::class)->build($user);

        $this->assertSame(7, $payload['meta']['schema_version']);
        $this->assertSame(2, $payload['meta']['daily_tasks_count']);
        $this->assertCount(2, $payload['daily_tasks']);

        // Restoring onto the SAME account dedupes everything.
        $summary = app(BackupRestoreService::class)->restore($user, $payload);
        $this->assertSame(0, $summary['daily_tasks_created']);
        $this->assertSame(2, $summary['daily_tasks_skipped']);

        // A rebuilt account with the same email gets the tasks back.
        // The original must go first — users.email has a UNIQUE index, and
        // User uses SoftDeletes, so plain delete() would only stamp
        // deleted_at and keep the email occupied. forceDelete() removes
        // the row (cascading its tasks, which we're done asserting on).
        $rebuiltEmail = $user->email;
        $user->forceDelete();
        $rebuilt = $this->user(['email' => $rebuiltEmail]);
        $summary = app(BackupRestoreService::class)->restore($rebuilt, $payload);
        $this->assertSame(2, $summary['daily_tasks_created']);
        $this->assertSame(
            ['Daily thing', 'Yearly thing'],
            DailyTask::withoutGlobalScopes()
                ->where('user_id', $rebuilt->id)
                ->orderBy('id')
                ->pluck('title')
                ->all(),
        );
    }

    // ------------------------------------------------------------------
    // Tenant isolation
    // ------------------------------------------------------------------

    public function test_users_cannot_complete_or_see_each_others_tasks(): void
    {
        $owner = $this->user();
        $intruder = $this->user();
        // Unique canary title — the helper default matches the add-form's
        // placeholder text ("e.g. Finish CEH M05 lab"), which renders on
        // EVERY tasks page and would make assertDontSee fail falsely.
        $task = $this->task($owner, ['title' => 'Tenant canary task never shown']);

        // Route-model binding is scoped by BelongsToUser → 404.
        $this->actingAs($intruder)
            ->post("/tasks/{$task->id}/complete")
            ->assertNotFound();

        // The intruder's own tasks page never shows the owner's task.
        $this->actingAs($intruder)
            ->get('/tasks')
            ->assertOk()
            ->assertDontSee('Tenant canary task never shown');

        $this->assertSame(DailyTask::STATUS_PENDING, $task->refresh()->status);
    }
}