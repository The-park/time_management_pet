<?php

use App\Models\Goal;
use App\Models\TimeBlock;
use App\Models\User;
use App\Services\DataExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function tenantGoal(User $user, string $title): Goal
{
    return Goal::create([
        'user_id' => $user->id,
        'title' => $title,
        'category' => 'custom',
        'start_date' => '2026-05-01',
        'target_date' => '2026-06-01',
        'original_target_date' => '2026-06-01',
        'keywords' => ['focus'],
        'status' => 'active',
    ]);
}

test('console queries still isolate goals and blocks to the authenticated user', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($owner);
    $ownedGoal = tenantGoal($owner, 'Owned goal');
    tenantGoal($other, 'Other goal');
    $start = now()->setTime(9, 0);
    foreach ([$owner, $other] as $user) {
        TimeBlock::create([
            'user_id' => $user->id,
            'external_id' => 'block_'.$user->id,
            'start_time' => $start,
            'end_time' => $start->copy()->addHour(),
            'duration_seconds' => 3600,
            'reason' => 'focus',
            'category' => 'productive',
            'auto_filled' => false,
        ]);
    }

    expect(app()->runningInConsole())->toBeTrue()
        ->and(Goal::query()->pluck('id')->all())->toBe([$ownedGoal->id])
        ->and(TimeBlock::query()->pluck('user_id')->unique()->all())->toBe([$owner->id]);

    auth()->logout();
    expect(Goal::query()->count())->toBe(0)
        ->and(TimeBlock::query()->count())->toBe(0);
});

test('system export bypass remains explicitly limited to the requested user', function () {
    $owner = User::factory()->create(['created_at' => now()->subDay()]);
    $other = User::factory()->create();
    $this->actingAs($owner);
    tenantGoal($owner, 'Owned goal');
    tenantGoal($other, 'Other goal');

    auth()->logout();
    $payload = app(DataExportService::class)->build($owner);

    expect($payload['goals'])->toHaveCount(1)
        ->and($payload['goals'][0]['title'])->toBe('Owned goal');
});
