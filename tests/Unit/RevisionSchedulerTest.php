<?php

use App\Models\RevisionTopic;
use App\Services\RevisionSchedulerService;
use Carbon\CarbonImmutable;

/*
 * Pure Revision Ladder math (repetitive-feature.md §9). No database, no HTTP:
 * these tests cover the ladder transitions, fuzzy streaks, queue ordering,
 * and cap partitioning in isolation. DB-backed rules (policies, capture,
 * tenant isolation) live in tests/Feature/RevisionFeatureTest.php.
 */

$today = CarbonImmutable::parse('2026-01-01');

test('ladder normalizes: sorts, dedupes, drops invalid entries', function () {
    $service = app(RevisionSchedulerService::class);

    expect($service->normalizeLadder([7, 3, 30, 3]))->toBe([3, 7, 30]);
    expect($service->normalizeLadder(['x', 0, -2, 5]))->toBe([5]);
    expect($service->normalizeLadder([10, 10, 10]))->toBe([10]);
});

test('ladder falls back to the configured default when unusable', function () {
    $service = app(RevisionSchedulerService::class);

    expect($service->normalizeLadder([]))->toBe($service->defaultLadder());
    expect($service->normalizeLadder(null))->toBe($service->defaultLadder());
    expect($service->normalizeLadder('nope'))->toBe($service->defaultLadder());
    expect($service->defaultLadder())->toBe([3, 7, 30]);
});

test('schedule input parses preset keys and custom day lists', function () {
    $service = app(RevisionSchedulerService::class);

    // Preset keys resolve to the configured preset ladders (config/revision.php).
    expect($service->parseScheduleInput('standard'))->toBe([3, 7, 30]);
    expect($service->parseScheduleInput('light'))->toBe([1, 3, 7]);
    expect($service->parseScheduleInput('deep'))->toBe([3, 7, 30, 90]);

    // Custom lists: separators normalized, sorted, deduped.
    expect($service->parseScheduleInput('  30, 3, 7  '))->toBe([3, 7, 30]);
    expect($service->parseScheduleInput('1/5 14'))->toBe([1, 5, 14]);
    expect($service->parseScheduleInput('5'))->toBe([5]);

    // Empty input → configured default ladder.
    expect($service->parseScheduleInput(''))->toBe($service->defaultLadder());
    expect($service->parseScheduleInput(null))->toBe($service->defaultLadder());
});

test('schedule input rejects garbage instead of silently defaulting', function () {
    $service = app(RevisionSchedulerService::class);

    expect($service->parseScheduleInput('whenever'))->toBeNull();
    expect($service->parseScheduleInput('3, banana'))->toBeNull();
    expect($service->parseScheduleInput('-3'))->toBeNull();

    // Repeated separators are tolerated, not rejected: "3,,7" → [3, 7].
    expect($service->parseScheduleInput('3,,7'))->toBe([3, 7]);
});

test('got it advances one step and schedules the next interval', function () use ($today) {
    $service = app(RevisionSchedulerService::class);
    // Step 0 → 1: due today + ladder[1] (7 days). Matches spec §5 day-3 case.
    $r = $service->computeNextSchedule([3, 7, 30], 0, 0, 'got_it', $today);
    expect($r['step_index'])->toBe(1);
    expect($r['fuzzy_streak'])->toBe(0);
    expect($r['next_due_date'])->toBe('2026-01-08');
    expect($r['status'])->toBe('active');

    // Step 1 → 2: due today + ladder[2] (30 days). Spec §5 day-10 case.
    $r = $service->computeNextSchedule([3, 7, 30], 1, 0, 'got_it', $today);
    expect($r['step_index'])->toBe(2);
    expect($r['next_due_date'])->toBe('2026-01-31');
});

test('got it on the final step graduates the topic', function () use ($today) {
    $service = app(RevisionSchedulerService::class);
    $r = $service->computeNextSchedule([3, 7, 30], 2, 0, 'got_it', $today);

    expect($r['status'])->toBe('graduated');
    expect($r['next_due_date'])->toBeNull();
    expect($r['step_index'])->toBe(3);
});

test('fuzzy repeats tomorrow; two in a row downgrade one step and reset the streak', function () use ($today) {
    $service = app(RevisionSchedulerService::class);
    // First fuzzy at step 1: same step, streak 1, due tomorrow.
    $r = $service->computeNextSchedule([3, 7, 30], 1, 0, 'fuzzy', $today);
    expect($r['step_index'])->toBe(1);
    expect($r['fuzzy_streak'])->toBe(1);
    expect($r['next_due_date'])->toBe('2026-01-02');

    // Second consecutive fuzzy: step back to 0, streak resets, due tomorrow.
    $r = $service->computeNextSchedule([3, 7, 30], 1, 1, 'fuzzy', $today);
    expect($r['step_index'])->toBe(0);
    expect($r['fuzzy_streak'])->toBe(0);
    expect($r['next_due_date'])->toBe('2026-01-02');

    // Fuzzy at step 0 stays at 0 (floor).
    $r = $service->computeNextSchedule([3, 7, 30], 0, 1, 'fuzzy', $today);
    expect($r['step_index'])->toBe(0);
});

test('forgot downgrades one step with floor zero and retries after ladder[0]', function () use ($today) {
    $service = app(RevisionSchedulerService::class);
    $r = $service->computeNextSchedule([3, 7, 30], 2, 0, 'forgot', $today);
    expect($r['step_index'])->toBe(1);
    expect($r['fuzzy_streak'])->toBe(0);
    expect($r['next_due_date'])->toBe('2026-01-04'); // today + ladder[0]

    $r = $service->computeNextSchedule([3, 7, 30], 0, 0, 'forgot', $today);
    expect($r['step_index'])->toBe(0);
    expect($r['next_due_date'])->toBe('2026-01-04');
});

test('step indexes beyond the ladder are clamped safely', function () use ($today) {
    $service = app(RevisionSchedulerService::class);
    // Absurd step input must not explode; it behaves like the final step.
    $r = $service->computeNextSchedule([3, 7, 30], 99, 0, 'got_it', $today);
    expect($r['status'])->toBe('graduated');

    $r = $service->computeNextSchedule([3, 7, 30], -5, 0, 'forgot', $today);
    expect($r['step_index'])->toBe(0);
});

test('due queue sorts by overdue desc, then deck, title, id', function () {
    $service = app(RevisionSchedulerService::class);

    $make = function (int $id, int $overdue, ?string $deck, string $title) {
        $topic = new RevisionTopic(['deck' => $deck, 'title' => $title, 'overdue_days' => $overdue]);
        $topic->id = $id;

        return $topic;
    };

    $sorted = $service->sortDueTopics(collect([
        $make(1, 0, 'CEH', 'aaa'),
        $make(2, 5, 'CEH', 'zzz'),
        $make(3, 5, 'Bad', 'mmm'),
        $make(4, 5, null, 'bbb'),
        $make(7, 5, 'CEH', 'tie'),
        $make(5, 5, 'CEH', 'tie'),
    ]));

    // Overdue 5 first; among those: deck 'Bad' < 'CEH' < null(last);
    // title ties broken by id (5 before 7); zero-overdue topic last.
    expect($sorted->pluck('id')->all())->toBe([3, 5, 7, 2, 4, 1]);
});

test('partition by cap splits queue and overflow', function () {
    $service = app(RevisionSchedulerService::class);

    $sorted = collect(range(1, 7))->map(fn (int $i) => (object) ['id' => $i]);

    [$queue, $deferred] = $service->partitionByCap($sorted, 5);

    expect($queue->count())->toBe(5);
    expect($deferred->count())->toBe(2);
    expect($queue->pluck('id')->all())->toBe([1, 2, 3, 4, 5]);
    expect($deferred->pluck('id')->all())->toBe([6, 7]);

    // Cap is clamped to at least 1.
    [$queue, $deferred] = $service->partitionByCap($sorted, 0);
    expect($queue->count())->toBe(1);
});