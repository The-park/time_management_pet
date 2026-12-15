<?php

namespace Tests\Feature;

use App\Models\Goal;
use App\Models\GoalLog;
use App\Models\User;
use App\Services\GoalLifecycleService;
use App\Services\GoalProbabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoalLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create([
            'timezone' => 'UTC',
            'status' => 'active',
        ]);
    }

    private function goal(User $user, string $status, string $target): Goal
    {
        $this->actingAs($user);
        return Goal::create([
            'user_id' => $user->id,
            'title' => 'Lifecycle goal',
            'category' => 'custom',
            'start_date' => '2026-05-01',
            'target_date' => $target,
            'original_target_date' => $target,
            'keywords' => ['focus'],
            'status' => $status,
            'completed_at' => $status === 'completed' ? now() : null,
        ]);
    }

    public function test_overdue_goal_is_marked_missed_once_with_an_audit_log(): void
    {
        $user = $this->user();
        $goal = $this->goal($user, 'active', '2026-05-09');
        $now = CarbonImmutable::create(2026, 5, 10, 12, 0, 0, 'UTC');
        $service = app(GoalLifecycleService::class);

        $this->assertSame(1, $service->markOverdue($user, $now));
        $this->assertSame(0, $service->markOverdue($user, $now));
        $this->assertSame('missed', $goal->fresh()->status);
        $this->assertDatabaseHas('goal_logs', [
            'goal_id' => $goal->id,
            'action' => GoalLog::ACTION_MISSED,
        ]);
    }

    public function test_completed_goal_cannot_be_abandoned(): void
    {
        $user = $this->user();
        $goal = $this->goal($user, 'completed', '2026-05-09');

        $this->actingAs($user)
            ->post(route('goals.abandon', $goal), ['reason' => 'Invalid transition'])
            ->assertSessionHasErrors('goal');

        $this->assertSame('completed', $goal->fresh()->status);
        $this->assertNotNull($goal->fresh()->completed_at);
    }

    public function test_abandoned_goal_cannot_be_completed(): void
    {
        $user = $this->user();
        $goal = $this->goal($user, 'abandoned', '2026-05-09');

        $this->actingAs($user)
            ->post(route('goals.complete', $goal))
            ->assertSessionHasErrors('goal');

        $this->assertSame('abandoned', $goal->fresh()->status);
        $this->assertNull($goal->fresh()->completed_at);
    }

    public function test_extending_a_missed_goal_reopens_it(): void
    {
        $user = $this->user();
        $goal = $this->goal($user, 'missed', '2026-05-09');

        $this->actingAs($user)
            ->post(route('goals.extend', $goal), [
                'target_date' => now()->addMonth()->toDateString(),
                'reason' => 'More time is needed',
            ])
            ->assertRedirect(route('goals.show', $goal));

        $this->assertSame('active', $goal->fresh()->status);
    }

    public function test_target_day_does_not_claim_the_deadline_has_passed(): void
    {
        $user = $this->user();
        $goal = $this->goal($user, 'active', '2026-05-09');
        $now = CarbonImmutable::create(2026, 5, 9, 8, 0, 0, 'UTC');
        $service = app(GoalProbabilityService::class);
        $result = $service->compute($goal, $now);

        $this->assertFalse($result['details']['deadline_passed']);
        $this->assertNotSame(
            'Deadline reached. Mark complete or extend with a reason.',
            $service->narrative($goal, $result),
        );
    }
}
