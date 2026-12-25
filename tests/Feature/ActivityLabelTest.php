<?php

namespace Tests\Feature;

use App\Models\ActivityLabel;
use App\Models\TimeBlock;
use App\Models\User;
use App\Services\DataExportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityLabelTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create([
            'timezone' => 'UTC',
            'status' => 'active',
        ]);
    }

    public function test_user_can_create_an_activity_label(): void
    {
        $user = $this->user();

        $this->actingAs($user)->post('/labels', [
            'name' => 'Helping at home',
            'category' => 'productive',
            'color' => '#123456',
        ])->assertRedirect(route('labels.index'));

        $this->assertDatabaseHas('activity_labels', [
            'user_id' => $user->id,
            'name' => 'Helping at home',
            'category' => 'productive',
            'color' => '#123456',
            'is_archived' => false,
        ]);
    }

    public function test_create_uses_the_category_default_color_when_color_is_omitted(): void
    {
        $user = $this->user();

        $this->actingAs($user)->post('/labels', [
            'name' => 'Study',
            'category' => 'productive',
        ])->assertRedirect(route('labels.index'));

        $this->assertDatabaseHas('activity_labels', [
            'user_id' => $user->id,
            'name' => 'Study',
            'category' => 'productive',
            'color' => '#0f766e',
            'is_archived' => false,
        ]);
    }

    public function test_duplicate_names_are_rejected_case_insensitively(): void
    {
        $user = $this->user();
        ActivityLabel::create([
            'user_id' => $user->id,
            'name' => 'Study',
            'category' => 'productive',
            'color' => '#0f766e',
        ]);

        $this->actingAs($user)
            ->post('/labels', ['name' => 'STUDY', 'category' => 'productive'])
            ->assertSessionHasErrors('name');

        $this->assertSame(1, ActivityLabel::count());
    }

    public function test_updating_a_label_propagates_name_and_category_to_history(): void
    {
        $user = $this->user();
        $label = ActivityLabel::create([
            'user_id' => $user->id,
            'name' => 'Helping at home',
            'category' => 'productive',
            'color' => '#0f766e',
        ]);
        $block = TimeBlock::create([
            'user_id' => $user->id,
            'external_id' => 'label_history_1',
            'start_time' => now()->subHours(2),
            'end_time' => now()->subHour(),
            'duration_seconds' => 3600,
            'reason' => 'Cleaned the kitchen',
            'category' => 'productive',
            'custom_label_id' => $label->id,
            'custom_label_name' => $label->name,
            'category_manual' => true,
            'auto_filled' => false,
        ]);

        $this->actingAs($user)
            ->put("/labels/{$label->id}", [
                'name' => 'Home support',
                'category' => 'neutral',
                'color' => '#64748b',
            ])
            ->assertRedirect(route('labels.index'));

        $block->refresh();
        $label->refresh();
        $this->assertSame('Home support', $label->name);
        $this->assertSame('neutral', $label->category);
        $this->assertSame($label->id, $block->custom_label_id);
        $this->assertSame('Home support', $block->custom_label_name);
        $this->assertSame('neutral', $block->category);
        $this->assertTrue($block->category_manual);
    }

    public function test_archived_label_preserves_history_and_can_be_restored(): void
    {
        $user = $this->user();
        $label = ActivityLabel::create([
            'user_id' => $user->id,
            'name' => 'Reels',
            'category' => 'wasted',
            'color' => '#be123c',
        ]);

        $this->actingAs($user)->post("/labels/{$label->id}/archive");
        $this->assertTrue($label->fresh()->is_archived);
        $this->assertSame(0, ActivityLabel::active()->count());
        $this->actingAs($user)
            ->get('/labels')
            ->assertOk()
            ->assertSee('Reels')
            ->assertSee('Archived');

        $this->actingAs($user)->post("/labels/{$label->id}/unarchive");
        $this->assertFalse($label->fresh()->is_archived);
        $this->assertSame(1, ActivityLabel::active()->count());
    }

    public function test_label_index_aggregates_month_year_and_all_time(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 12, 0, 0, 'UTC'));
        $user = $this->user();
        $label = ActivityLabel::create([
            'user_id' => $user->id,
            'name' => 'Study',
            'category' => 'productive',
            'color' => '#0f766e',
        ]);
        foreach ([
            ['2026-06-10 09:00:00', 3600],
            ['2026-05-20 09:00:00', 7200],
            ['2025-12-20 09:00:00', 1800],
        ] as $index => [$start, $seconds]) {
            TimeBlock::create([
                'user_id' => $user->id,
                'external_id' => 'aggregate_'.$index,
                'start_time' => Carbon::parse($start),
                'end_time' => Carbon::parse($start)->addSeconds($seconds),
                'duration_seconds' => $seconds,
                'reason' => 'Study session',
                'category' => 'productive',
                'custom_label_id' => $label->id,
                'custom_label_name' => $label->name,
                'category_manual' => true,
                'auto_filled' => false,
            ]);
        }

        $response = $this->actingAs($user)->get('/labels');
        $response->assertOk();
        $summary = $response->viewData('summaries')->firstWhere('label.id', $label->id);

        $this->assertSame(3600, $summary['month_seconds']);
        $this->assertSame(10800, $summary['year_seconds']);
        $this->assertSame(12600, $summary['total_seconds']);
        $this->assertSame(3600, $response->viewData('monthSeconds'));
        $this->assertSame(10800, $response->viewData('yearSeconds'));
        $this->assertSame(12600, $response->viewData('totalSeconds'));
        Carbon::setTestNow();
    }

    public function test_dashboard_offers_activity_label_choices(): void
    {
        $user = $this->user();
        $label = ActivityLabel::create([
            'user_id' => $user->id,
            'name' => 'Helping at home',
            'category' => 'productive',
            'color' => '#0f766e',
        ]);

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertSee('activity_label_select', false)
            ->assertSee('Helping at home', false)
            ->assertSee('Manage labels', false);
    }

    public function test_backup_includes_label_definitions_and_block_association(): void
    {
        $user = $this->user();
        $label = ActivityLabel::create([
            'user_id' => $user->id,
            'name' => 'Study',
            'category' => 'productive',
            'color' => '#0f766e',
        ]);
        TimeBlock::create([
            'user_id' => $user->id,
            'external_id' => 'backup_label_1',
            'start_time' => now()->subHour(),
            'end_time' => now(),
            'duration_seconds' => 3600,
            'reason' => 'Study session',
            'category' => 'productive',
            'custom_label_id' => $label->id,
            'custom_label_name' => $label->name,
            'category_manual' => true,
            'auto_filled' => false,
        ]);

        $payload = app(DataExportService::class)->build($user);

        // Assert against the constant, not a hardcoded number, so future
        // schema bumps don't break this test (was 5 before daily_tasks v6).
        $this->assertSame(DataExportService::SCHEMA_VERSION, $payload['meta']['schema_version']);
        $this->assertSame(1, $payload['meta']['activity_labels_count']);
        $this->assertSame('Study', $payload['activity_labels'][0]['name']);
        $this->assertSame('life', $payload['activity_labels'][0]['focus_area']);
        $this->assertSame($label->id, $payload['time_blocks'][0]['custom_label_id']);
        $this->assertSame('Study', $payload['time_blocks'][0]['custom_label_name']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
