<?php

use App\Mail\UserDataBackupMail;
use App\Models\DataExportLog;
use App\Models\Goal;
use App\Models\Rule;
use App\Models\TimeBlock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('data backup export includes user rules', function () {
    $source = file_get_contents(app_path('Services/DataExportService.php'));

    expect($source)
        ->toContain('public const SCHEMA_VERSION = 5')
        ->toContain('Rule::withoutGlobalScopes()')
        ->toContain("'rules_count'    => count(\$rulesOut)")
        ->toContain("'rules'       => \$rulesOut");
});

test('backup email renders real counts range and rules without changing status during render', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $start = CarbonImmutable::parse('2026-05-01');
    $end = CarbonImmutable::parse('2026-05-03');

    foreach ([2, 3] as $day) {
        $blockStart = CarbonImmutable::parse("2026-05-0{$day} 09:00:00");
        TimeBlock::create([
            'user_id' => $user->id,
            'external_id' => "backup_{$day}",
            'start_time' => $blockStart,
            'end_time' => $blockStart->addHour(),
            'duration_seconds' => 3600,
            'reason' => 'Deep work',
            'category' => 'productive',
            'auto_filled' => false,
        ]);
    }
    Goal::create([
        'user_id' => $user->id,
        'title' => 'Backup goal',
        'category' => 'custom',
        'start_date' => '2026-05-01',
        'target_date' => '2026-05-03',
        'original_target_date' => '2026-05-03',
        'keywords' => ['backup'],
        'status' => 'active',
    ]);
    Rule::create([
        'user_id' => $user->id,
        'text' => 'Follow the deep-work rule',
        'sort_order' => 1,
        'is_active' => true,
    ]);
    $log = DataExportLog::create([
        'user_id' => $user->id,
        'email' => $user->email,
        'export_type' => DataExportLog::TYPE_MANUAL_RANGE,
        'range_start' => $start,
        'range_end' => $end,
        'status' => DataExportLog::STATUS_QUEUED,
    ]);
    $mail = new UserDataBackupMail($user, $log->id, $start, $end, DataExportLog::TYPE_MANUAL_RANGE);

    $data = $mail->content()->with;
    expect($data['blocksCount'])->toBe(2)
        ->and($data['goalsCount'])->toBe(1)
        ->and($data['rulesCount'])->toBe(1)
        ->and($data['rangeStart'])->toBe('2026-05-01')
        ->and($data['rangeEnd'])->toBe('2026-05-03');
    $html = $mail->render();
    expect($html)->toContain('2026-05-01', '2026-05-03', 'Follow the deep-work rule');
    expect($log->fresh()->status)->toBe(DataExportLog::STATUS_QUEUED);

    $mail->markSent();
    $sent = $log->fresh();
    expect($sent->status)->toBe(DataExportLog::STATUS_SENT)
        ->and($sent->blocks_count)->toBe(2)
        ->and($sent->goals_count)->toBe(1);
});
