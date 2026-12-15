<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Goal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventDrivenMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    private function overdueGoal(User $user, string $title): Goal
    {
        return Goal::create([
            'user_id' => $user->id,
            'title' => $title,
            'category' => 'custom',
            'start_date' => now()->subDays(10)->toDateString(),
            'target_date' => now()->subDay()->toDateString(),
            'original_target_date' => now()->subDay()->toDateString(),
            'keywords' => ['focus'],
            'status' => 'active',
        ]);
    }

    public function test_authenticated_activity_runs_goal_maintenance_once_per_hour(): void
    {
        $user = User::factory()->create(['timezone' => 'UTC', 'status' => 'active']);
        $first = $this->overdueGoal($user, 'First overdue goal');

        $this->actingAs($user)->get('/settings')->assertOk();
        $this->assertSame('missed', $first->fresh()->status);

        $second = $this->overdueGoal($user, 'Second overdue goal');
        $this->actingAs($user)->get('/settings')->assertOk();
        $this->assertSame('active', $second->fresh()->status, 'The hourly cache window should prevent a duplicate run.');
    }

    public function test_admin_activity_prunes_old_audit_entries_once_per_day(): void
    {
        $admin = Admin::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'secret-password',
        ]);
        $old = AdminAuditLog::create([
            'admin_id' => $admin->id,
            'action' => 'old_test_entry',
            'viewed_at' => now()->subDays(91),
        ]);
        $recent = AdminAuditLog::create([
            'admin_id' => $admin->id,
            'action' => 'recent_test_entry',
            'viewed_at' => now()->subDays(2),
        ]);

        $this->actingAs($admin, 'admin')->get('/admin')->assertOk();
        $this->assertDatabaseMissing('admin_audit_log', ['id' => $old->id]);
        $this->assertDatabaseHas('admin_audit_log', ['id' => $recent->id]);

        $secondOld = AdminAuditLog::create([
            'admin_id' => $admin->id,
            'action' => 'second_old_test_entry',
            'viewed_at' => now()->subDays(100),
        ]);
        $this->actingAs($admin, 'admin')->get('/admin')->assertOk();
        $this->assertDatabaseHas('admin_audit_log', ['id' => $secondOld->id]);
    }

    public function test_no_cron_schedule_is_required_for_maintenance(): void
    {
        $console = file_get_contents(base_path('routes/console.php'));
        $this->assertStringNotContainsString('Schedule::command', $console);
    }
}
