<?php

namespace Tests\Feature;

use App\Models\ActivityLabel;
use App\Models\Goal;
use App\Models\GoalLog;
use App\Models\Rule;
use App\Models\TimeBlock;
use App\Models\User;
use App\Services\DataExportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class BackupRestoreTest extends TestCase
{
    use RefreshDatabase;

    private function backupUser(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'timezone' => 'UTC',
            'status' => 'active',
            'backup_email_enabled' => true,
            'backup_auto_daily' => false,
            'backup_email_address' => 'backup@example.com',
            // The account must pre-date the seeded history. DataExportService
            // clamps a null range start to the signup date, so a user created
            // "today" would produce an inverted/empty block window
            // (signup-today 00:00 → yesterday 23:59) and every restore
            // assertion about blocks would see a file with zero blocks.
            'created_at' => now()->subDays(15),
        ], $attributes));
    }

    private function seedHistory(User $user): ActivityLabel
    {
        $label = ActivityLabel::create([
            'user_id' => $user->id,
            'name' => 'Deep work',
            'category' => 'productive',
            'focus_area' => 'study',
            'color' => '#0f766e',
        ]);

        // Two completed past days of blocks.
        foreach ([2, 1] as $daysAgo) {
            $start = now()->subDays($daysAgo)->setTime(9, 0);
            TimeBlock::create([
                'user_id' => $user->id,
                'external_id' => 'block_day_'.$daysAgo,
                'start_time' => $start,
                'end_time' => $start->copy()->addHour(),
                'duration_seconds' => 3600,
                'reason' => 'Wrote the report',
                'category' => 'productive',
                'custom_label_id' => $label->id,
                'custom_label_name' => $label->name,
                'category_manual' => true,
                'auto_filled' => false,
            ]);
        }

        $goal = Goal::create([
            'user_id' => $user->id,
            'title' => 'Finish certification',
            'description' => 'Long-range goal',
            'category' => 'custom',
            'start_date' => now()->subDays(10)->toDateString(),
            'target_date' => now()->addDays(20)->toDateString(),
            'original_target_date' => now()->addDays(20)->toDateString(),
            'keywords' => ['certification'],
            'status' => 'active',
        ]);
        GoalLog::create([
            'goal_id' => $goal->id,
            'user_id' => $user->id,
            'action' => GoalLog::ACTION_CREATED,
            'new_value' => ['status' => 'active'],
            'reason' => 'Goal created',
        ]);

        Rule::create([
            'user_id' => $user->id,
            'text' => 'Log every hour',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        return $label;
    }

    private function exportFile(User $user, ?CarbonImmutable $end = null): UploadedFile
    {
        $service = app(DataExportService::class);
        $payload = $service->build($user, null, $end);

        return UploadedFile::fake()->createWithContent(
            'chrono-backup-test.json',
            $service->toJson($payload),
        );
    }

    public function test_restore_page_is_hidden_for_users_without_email_backup(): void
    {
        $user = $this->backupUser(['backup_email_enabled' => false]);

        $this->actingAs($user)->get('/backup/restore')->assertRedirect(route('settings.show'));

        $this->actingAs($user)
            ->get('/settings')
            ->assertOk()
            ->assertDontSee('Open restore page');
    }

    public function test_restore_page_and_settings_link_only_exist_when_backup_is_enabled(): void
    {
        $user = $this->backupUser();

        $this->actingAs($user)
            ->get('/backup/restore')
            ->assertOk()
            ->assertSee('Restore from a backup file')
            ->assertSee('backup_file', false);

        $this->actingAs($user)
            ->get('/settings')
            ->assertOk()
            ->assertSee('Open restore page');
    }

    public function test_full_restore_rebuilds_a_wiped_account(): void
    {
        $user = $this->backupUser();
        $label = $this->seedHistory($user);

        // The emailed file: everything up to yesterday.
        $end = CarbonImmutable::now()->subDay();
        $file = $this->exportFile($user, $end);

        // Simulate total server data loss.
        TimeBlock::withoutGlobalScopes()->where('user_id', $user->id)->delete();
        Goal::withoutGlobalScopes()->where('user_id', $user->id)->delete();
        GoalLog::withoutGlobalScopes()->where('user_id', $user->id)->delete();
        Rule::withoutGlobalScopes()->where('user_id', $user->id)->delete();
        ActivityLabel::withoutGlobalScopes()->where('user_id', $user->id)->delete();

        $this->actingAs($user)
            ->post('/backup/restore', ['backup_file' => $file])
            ->assertRedirect()
            ->assertSessionHas('toast');

        $this->assertSame(2, TimeBlock::withoutGlobalScopes()->where('user_id', $user->id)->count());
        $this->assertSame(1, Goal::withoutGlobalScopes()->where('user_id', $user->id)->count());
        $this->assertSame(1, GoalLog::withoutGlobalScopes()->where('user_id', $user->id)->count());
        $this->assertSame(1, Rule::withoutGlobalScopes()->where('user_id', $user->id)->count());

        $restoredLabel = ActivityLabel::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('name', 'Deep work')
            ->firstOrFail();
        $this->assertSame('study', $restoredLabel->focus_area);

        // Blocks relink to the recreated label (ids changed after the wipe).
        $block = TimeBlock::withoutGlobalScopes()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame($restoredLabel->id, $block->custom_label_id);
        $this->assertSame('Deep work', $block->custom_label_name);
        $this->assertNotSame($label->id, $restoredLabel->id);

        $restoredGoal = Goal::withoutGlobalScopes()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('Finish certification', $restoredGoal->title);
        $this->assertSame(['certification'], $restoredGoal->keywords);

        // Sync revision bumped so browsers re-hydrate.
        $this->assertGreaterThan(0, $user->fresh()->time_blocks_revision);
    }

    public function test_restore_only_backfills_missing_days_and_never_duplicates(): void
    {
        $user = $this->backupUser();
        $this->seedHistory($user);

        // File covers both days that already exist...
        $file = $this->exportFile($user, CarbonImmutable::now()->subDay());

        // ...but day 2 was lost on the server.
        TimeBlock::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereDate('start_time', now()->subDays(2)->toDateString())
            ->delete();

        $this->actingAs($user)
            ->post('/backup/restore', ['backup_file' => $file])
            ->assertSessionHas('toast');

        // Lost day backfilled; surviving day untouched; nothing duplicated.
        $this->assertSame(2, TimeBlock::withoutGlobalScopes()->where('user_id', $user->id)->count());
        $this->assertSame(1, TimeBlock::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('external_id', 'block_day_2')
            ->count());
        $this->assertSame(1, TimeBlock::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('external_id', 'block_day_1')
            ->count());

        // Labels/goals/rules already existed → recreated zero times over.
        $this->assertSame(1, ActivityLabel::withoutGlobalScopes()->where('user_id', $user->id)->count());
        $this->assertSame(1, Goal::withoutGlobalScopes()->where('user_id', $user->id)->count());
        $this->assertSame(1, GoalLog::withoutGlobalScopes()->where('user_id', $user->id)->count());
        $this->assertSame(1, Rule::withoutGlobalScopes()->where('user_id', $user->id)->count());
    }

    public function test_restore_never_writes_today_or_future_days(): void
    {
        $user = $this->backupUser();

        // A block logged today; the default export window includes today.
        $start = now()->setTime(9, 0);
        TimeBlock::create([
            'user_id' => $user->id,
            'external_id' => 'block_today',
            'start_time' => $start,
            'end_time' => $start->copy()->addHour(),
            'duration_seconds' => 3600,
            'reason' => 'Working today',
            'category' => 'productive',
            'category_manual' => true,
            'auto_filled' => false,
        ]);
        $file = $this->exportFile($user);

        TimeBlock::withoutGlobalScopes()->where('user_id', $user->id)->delete();

        $this->actingAs($user)
            ->post('/backup/restore', ['backup_file' => $file])
            ->assertSessionHas('toast');

        // Today's block was skipped, not restored.
        $this->assertSame(0, TimeBlock::withoutGlobalScopes()->where('user_id', $user->id)->count());
    }

    public function test_restore_rejects_a_backup_from_another_account(): void
    {
        $owner = $this->backupUser();
        $this->seedHistory($owner);
        $file = $this->exportFile($owner, CarbonImmutable::now()->subDay());

        $intruder = $this->backupUser(['email' => 'someone.else@example.com']);

        $this->actingAs($intruder)
            ->post('/backup/restore', ['backup_file' => $file])
            ->assertSessionHasErrors('backup_file');

        $this->assertSame(0, TimeBlock::withoutGlobalScopes()->where('user_id', $intruder->id)->count());
        $this->assertSame(0, ActivityLabel::withoutGlobalScopes()->where('user_id', $intruder->id)->count());
    }

    public function test_restore_rejects_invalid_json_and_unsupported_schema_versions(): void
    {
        $user = $this->backupUser();

        $this->actingAs($user)
            ->post('/backup/restore', ['backup_file' => UploadedFile::fake()->createWithContent('broken.json', 'this is not json')])
            ->assertSessionHasErrors('backup_file');

        $future = [
            'meta' => ['schema_version' => DataExportService::SCHEMA_VERSION + 10],
            'user' => ['email' => $user->email],
            'time_blocks' => [],
            'goals' => [],
            'rules' => [],
            'activity_labels' => [],
        ];
        $this->actingAs($user)
            ->post('/backup/restore', ['backup_file' => UploadedFile::fake()->createWithContent('future.json', json_encode($future))])
            ->assertSessionHasErrors('backup_file');

        $notABackup = ['hello' => 'world'];
        $this->actingAs($user)
            ->post('/backup/restore', ['backup_file' => UploadedFile::fake()->createWithContent('random.json', json_encode($notABackup))])
            ->assertSessionHasErrors('backup_file');

        $this->assertSame(0, TimeBlock::withoutGlobalScopes()->where('user_id', $user->id)->count());
    }

    public function test_round_trip_preserves_block_fidelity_fields_and_goal_logs(): void
    {
        $user = $this->backupUser();
        $this->seedHistory($user);

        $start = now()->subDays(3)->setTime(14, 0);
        TimeBlock::create([
            'user_id' => $user->id,
            'external_id' => 'block_fidelity',
            'start_time' => $start,
            'end_time' => $start->copy()->addMinutes(90),
            'duration_seconds' => 5400,
            'reason' => 'Split session',
            'category' => 'productive',
            'category_manual' => true,
            'auto_filled' => false,
            'source' => 'desktop',
            'split_migrated' => true,
            'ambiguity_pending' => true,
        ]);

        $goal = Goal::withoutGlobalScopes()->where('user_id', $user->id)->firstOrFail();
        GoalLog::create([
            'goal_id' => $goal->id,
            'user_id' => $user->id,
            'action' => GoalLog::ACTION_EXTENDED,
            'old_value' => ['target_date' => $goal->target_date->toDateString()],
            'new_value' => ['target_date' => $goal->target_date->copy()->addDays(5)->toDateString()],
            'reason' => 'Needed more time',
        ]);

        $file = $this->exportFile($user, CarbonImmutable::now()->subDay());

        // Wipe everything, then restore.
        TimeBlock::withoutGlobalScopes()->where('user_id', $user->id)->delete();
        Goal::withoutGlobalScopes()->where('user_id', $user->id)->delete();
        GoalLog::withoutGlobalScopes()->where('user_id', $user->id)->delete();
        Rule::withoutGlobalScopes()->where('user_id', $user->id)->delete();
        ActivityLabel::withoutGlobalScopes()->where('user_id', $user->id)->delete();

        $this->actingAs($user)->post('/backup/restore', ['backup_file' => $file])->assertSessionHas('toast');

        $restored = TimeBlock::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('external_id', 'block_fidelity')
            ->firstOrFail();
        $this->assertSame(5400, $restored->duration_seconds);
        $this->assertSame('Split session', $restored->reason);
        $this->assertSame('desktop', $restored->source);
        $this->assertTrue($restored->split_migrated);
        $this->assertTrue($restored->ambiguity_pending);

        // Both goal logs (created + extended) were rebuilt on the new goal.
        $restoredGoal = Goal::withoutGlobalScopes()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(
            2,
            GoalLog::withoutGlobalScopes()->where('goal_id', $restoredGoal->id)->count()
        );
    }

    public function test_profile_settings_are_refilled_only_while_at_defaults(): void
    {
        // Account customised its settings, then took a backup...
        $user = $this->backupUser();
        $this->seedHistory($user);
        $user->forceFill([
            'timezone' => 'Asia/Karachi',
            'wake_up_time' => '05:30:00',
            'end_of_day_time' => '23:30:00',
            'gap_threshold_minutes' => 30,
        ])->save();

        $file = $this->exportFile($user, CarbonImmutable::now()->subDay());

        // ...the server was rebuilt on the same account: profile back at
        // schema defaults and history wiped. Restoring refills them.
        TimeBlock::withoutGlobalScopes()->where('user_id', $user->id)->delete();
        ActivityLabel::withoutGlobalScopes()->where('user_id', $user->id)->delete();
        $user->forceFill([
            'timezone' => 'UTC',
            'wake_up_time' => '07:00:00',
            'end_of_day_time' => '22:00:00',
            'gap_threshold_minutes' => 60,
        ])->save();

        $this->actingAs($user)->post('/backup/restore', ['backup_file' => $file])->assertSessionHas('toast');
        $user->refresh();
        $this->assertSame('Asia/Karachi', $user->timezone);
        $this->assertSame('05:30', substr($user->wake_up_time, 0, 5));
        $this->assertSame('23:30', substr($user->end_of_day_time, 0, 5));
        $this->assertSame(30, $user->gap_threshold_minutes);

        // An account that customised settings AFTER its backup keeps its
        // own values — the file never clobbers newer preferences.
        $custom = $this->backupUser();
        $custom->forceFill([
            'timezone' => 'Europe/Berlin',
            'wake_up_time' => '08:00:00',
        ])->save();
        $customFile = $this->exportFile($custom, CarbonImmutable::now()->subDay());

        $this->actingAs($custom)->post('/backup/restore', ['backup_file' => $customFile])->assertSessionHas('toast');
        $custom->refresh();
        $this->assertSame('Europe/Berlin', $custom->timezone);
        $this->assertSame('08:00', substr($custom->wake_up_time, 0, 5));
    }
}