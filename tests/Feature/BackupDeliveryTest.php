<?php

namespace Tests\Feature;

use App\Mail\UserDataBackupMail;
use App\Models\DataExportLog;
use App\Models\User;
use App\Services\DataExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class BackupDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function backupUser(): User
    {
        return User::factory()->create([
            'created_at' => now()->subDays(3),
            'backup_email_enabled' => true,
            'backup_auto_daily' => true,
            'backup_email_address' => 'backup@example.com',
            'timezone' => 'UTC',
        ]);
    }

    public function test_future_range_is_rejected_after_clamping_without_creating_a_log(): void
    {
        Mail::fake();
        $user = $this->backupUser();
        $future = now()->addDay()->toDateString();

        $this->actingAs($user)
            ->post('/backup/send', [
                'email' => 'backup@example.com',
                'mode' => 'range',
                'from' => $future,
                'to' => $future,
            ])
            ->assertSessionHasErrors('from');

        $this->assertDatabaseCount('data_export_logs', 0);
        Mail::assertNothingSent();
    }

    public function test_automatic_backup_is_claimed_and_sent_only_once_per_day(): void
    {
        Mail::fake();
        $user = $this->backupUser();

        $this->actingAs($user)->get('/')->assertOk();
        $this->actingAs($user->fresh())->get('/')->assertOk();

        Mail::assertSent(UserDataBackupMail::class, 1);
        $fresh = $user->fresh();
        $this->assertNotNull($fresh->backup_auto_last_attempt_at);
        $this->assertNotNull($fresh->backup_auto_last_sent_at);
        $this->assertDatabaseHas('data_export_logs', [
            'user_id' => $user->id,
            'export_type' => DataExportLog::TYPE_AUTO_DAILY,
            'status' => DataExportLog::STATUS_SENT,
        ]);
    }

    public function test_failed_automatic_delivery_clears_attempt_for_retry(): void
    {
        $user = $this->backupUser();
        $pending = Mockery::mock();
        $pending->shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP unavailable'));
        Mail::shouldReceive('to')->once()->andReturn($pending);

        $this->actingAs($user)->get('/')->assertOk();

        $this->assertNull($user->fresh()->backup_auto_last_attempt_at);
        $this->assertDatabaseHas('data_export_logs', [
            'user_id' => $user->id,
            'status' => DataExportLog::STATUS_FAILED,
        ]);
    }

    public function test_manual_timestamp_does_not_suppress_automatic_backup(): void
    {
        Mail::fake();
        $user = $this->backupUser();
        $user->forceFill(['backup_last_sent_at' => now()])->save();

        $this->actingAs($user)->get('/')->assertOk();

        Mail::assertSent(UserDataBackupMail::class, 1);
        $this->assertNotNull($user->fresh()->backup_auto_last_attempt_at);
    }

    public function test_accepted_backup_is_not_resent_when_post_processing_fails(): void
    {
        Mail::fake();
        $user = $this->backupUser();
        $service = Mockery::mock(DataExportService::class);
        $service->shouldReceive('build')->andThrow(new RuntimeException('Audit export failed'));
        $this->app->instance(DataExportService::class, $service);

        $this->actingAs($user)->get('/')->assertOk();
        $this->actingAs($user->fresh())->get('/')->assertOk();

        Mail::assertSent(UserDataBackupMail::class, 1);
        $this->assertNotNull($user->fresh()->backup_auto_last_sent_at);
        $this->assertDatabaseHas('data_export_logs', [
            'user_id' => $user->id,
            'status' => DataExportLog::STATUS_SENT,
        ]);
    }
}
