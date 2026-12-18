<?php

use App\Models\ActivityLabel;
use App\Models\TimeBlock;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();
});

function studyMetricUser(string $createdAt = '2026-06-22 06:00:00'): User
{
    return User::factory()->create([
        'timezone' => 'UTC',
        'wake_up_time' => '06:00',
        'end_of_day_time' => '22:00',
        'created_at' => $createdAt,
        'status' => 'active',
    ]);
}

function studyMetricBlock(User $user, string $id, string $start, int $seconds, string $category, ?ActivityLabel $label = null): void
{
    $startAt = Carbon::parse($start, 'UTC');
    TimeBlock::create([
        'user_id' => $user->id,
        'external_id' => $id,
        'start_time' => $startAt,
        'end_time' => $startAt->copy()->addSeconds($seconds),
        'duration_seconds' => $seconds,
        'reason' => $id,
        'category' => $category,
        'custom_label_id' => $label?->id,
        'custom_label_name' => $label?->name,
        'category_manual' => $label !== null,
        'auto_filled' => false,
    ]);
}

function studyMetricPanel(string $content, string $period): array
{
    preg_match(
        '/data-study-section="'.preg_quote($period, '/').'".*?data-study-ratio[^>]*>([^<]+).*?data-study-hours[^>]*>([^<]+).*?data-study-nonstudy[^>]*>([^<]+)/s',
        $content,
        $matches,
    );

    return array_slice($matches, 1);
}

test('focus area defaults safely and legacy updates retain study metadata', function () {
    $user = studyMetricUser();

    $this->actingAs($user)->post('/labels', [
        'name' => 'Mathematics',
        'category' => 'productive',
        'focus_area' => 'study',
    ])->assertRedirect(route('labels.index'));

    $study = ActivityLabel::withoutGlobalScopes()->where('name', 'Mathematics')->firstOrFail();
    $this->assertSame('study', $study->focus_area);

    $this->actingAs($user)->post('/labels', [
        'name' => 'Homestuff',
        'category' => 'productive',
    ])->assertRedirect(route('labels.index'));
    $this->assertSame('life', ActivityLabel::withoutGlobalScopes()->where('name', 'Homestuff')->value('focus_area'));

    $this->actingAs($user)->put("/labels/{$study->id}", [
        'name' => 'Mathematics revised',
        'category' => 'neutral',
    ])->assertRedirect(route('labels.index'));
    $this->assertSame('study', $study->fresh()->focus_area);

    $this->actingAs($user)->post('/labels', [
        'name' => 'Invalid focus',
        'category' => 'productive',
        'focus_area' => 'everything',
    ])->assertSessionHasErrors('focus_area');
});

test('dashboard separates study efficiency from general life efficiency', function () {
    Carbon::setTestNow(Carbon::create(2026, 6, 22, 12, 0, 0, 'UTC'));
    $user = studyMetricUser();
    $study = ActivityLabel::create([
        'user_id' => $user->id,
        'name' => 'Mathematics',
        'category' => 'productive',
        'focus_area' => 'study',
    ]);
    $home = ActivityLabel::create([
        'user_id' => $user->id,
        'name' => 'Homestuff',
        'category' => 'productive',
        'focus_area' => 'life',
    ]);

    studyMetricBlock($user, 'study', '2026-06-22 07:00:00', 7200, 'productive', $study);
    studyMetricBlock($user, 'home', '2026-06-22 09:00:00', 7200, 'productive', $home);
    studyMetricBlock($user, 'reels', '2026-06-22 11:00:00', 3600, 'wasted');

    $response = $this->actingAs($user)->get(route('dashboard'))->assertOk();
    $content = $response->getContent();

    $this->assertSame(['33%', '2.0h', '4.0h'], studyMetricPanel($content, 'month'));
    $this->assertSame('33%', studyMetricPanel($content, 'year')[0]);
    preg_match('/data-period-section="month".*?data-period-ratio[^>]*>([^<]+)/s', $content, $lifeRatio);
    $this->assertSame('67%', $lifeRatio[1] ?? null, 'General-life efficiency must retain its existing formula.');
});

test('neutral non-study time cannot produce one hundred percent study efficiency', function () {
    Carbon::setTestNow(Carbon::create(2026, 6, 22, 12, 0, 0, 'UTC'));
    $user = studyMetricUser();
    $study = ActivityLabel::create([
        'user_id' => $user->id,
        'name' => 'Physics',
        'category' => 'productive',
        'focus_area' => 'study',
    ]);
    studyMetricBlock($user, 'study', '2026-06-22 07:00:00', 7200, 'productive', $study);
    studyMetricBlock($user, 'neutral', '2026-06-22 09:00:00', 14400, 'neutral');

    $content = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
    $this->assertSame(['33%', '2.0h', '4.0h'], studyMetricPanel($content, 'month'));
});

test('study ratio is unavailable when no awake time has elapsed', function () {
    Carbon::setTestNow(Carbon::create(2026, 6, 22, 12, 0, 0, 'UTC'));
    $user = studyMetricUser('2026-06-22 12:00:00');
    ActivityLabel::create([
        'user_id' => $user->id,
        'name' => 'Mathematics',
        'category' => 'productive',
        'focus_area' => 'study',
    ]);

    $content = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
    $this->assertSame(['—', '0m', '0m'], studyMetricPanel($content, 'month'));
});
