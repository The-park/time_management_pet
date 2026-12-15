<?php

use App\Models\Goal;
use App\Models\TimeBlock;
use App\Models\User;
use App\Services\GoalAttributionService;
use App\Services\GoalProbabilityService;
use App\Services\UserCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function calendarUser(string $timezone): User
{
    return User::factory()->create([
        'timezone' => $timezone,
        'end_of_day_time' => '22:00',
        'wake_up_time' => '07:00',
        'status' => 'active',
    ]);
}

function calendarGoal(User $user, string $target): Goal
{
    return Goal::create([
        'user_id' => $user->id,
        'title' => 'Timezone goal',
        'category' => 'custom',
        'start_date' => '2026-05-01',
        'target_date' => $target,
        'original_target_date' => $target,
        'keywords' => ['focus'],
        'status' => 'active',
    ]);
}

test('kolkata goal rolls past its deadline at local midnight', function () {
    $user = calendarUser('Asia/Kolkata');
    $this->actingAs($user);
    $goal = calendarGoal($user, '2026-05-09');
    $now = CarbonImmutable::create(2026, 5, 9, 20, 30, 0, 'UTC'); // May 10, 02:00 local

    expect(app(UserCalendarService::class)->now($user, $now)->toDateString())->toBe('2026-05-10');
    $result = app(GoalProbabilityService::class)->compute($goal, $now);

    expect($result['percent'])->toBe(1.5)
        ->and($result['details']['deadline_passed'])->toBeTrue();
});

test('new york goal remains active throughout its local target date', function () {
    $user = calendarUser('America/New_York');
    $this->actingAs($user);
    $goal = calendarGoal($user, '2026-05-09');
    $now = CarbonImmutable::create(2026, 5, 10, 2, 30, 0, 'UTC'); // May 9, 22:30 local

    expect(app(UserCalendarService::class)->now($user, $now)->toDateString())->toBe('2026-05-09');
    $result = app(GoalProbabilityService::class)->compute($goal, $now);

    expect($result['percent'])->not->toBe(1.5)
        ->and($result['details']['deadline_passed'])->toBeFalse();
});

test('attribution normalizes a zoned instant exactly once', function () {
    $user = calendarUser('Asia/Kolkata');
    $this->actingAs($user);
    $goal = calendarGoal($user, '2026-05-20');
    $start = CarbonImmutable::create(2026, 5, 10, 9, 0, 0, 'UTC'); // legacy local wall-time value
    TimeBlock::create([
        'user_id' => $user->id,
        'external_id' => 'timezone_block',
        'start_time' => $start,
        'end_time' => $start->addHour(),
        'duration_seconds' => 3600,
        'reason' => 'focus work',
        'category' => 'productive',
        'auto_filled' => false,
    ]);
    $now = CarbonImmutable::create(2026, 5, 9, 20, 30, 0, 'UTC'); // May 10 local

    $attr = app(GoalAttributionService::class)->forGoal($goal, $now);

    expect($attr['hours_done'])->toBe(1.0)
        ->and($attr['recent_hours'])->toBe(1.0)
        ->and($attr['recent_days_with_logs'])->toBe(1);
});
