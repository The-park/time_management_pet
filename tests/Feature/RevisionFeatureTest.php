<?php

namespace Tests\Feature;

use App\Models\RevisionReview;
use App\Models\RevisionTopic;
use App\Models\TimeBlock;
use App\Models\User;
use App\Services\RevisionSchedulerService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revision Ladder feature tests (repetitive-feature.md §9).
 *
 * Covers the capture-first flow, dedupe, undo, review transitions, the
 * missed-review policies (carry-forward / auto-downgrade / relearn flag),
 * snooze / pause / resume, the daily-cap deferral, tenant isolation, and a
 * full CEH-style capture→graduation path.
 */
class RevisionFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'timezone' => 'UTC',
            'status' => 'active',
        ], $attributes));
    }

    private function block(User $user, string $reason = 'CEH M05 Scanning', ?string $externalId = null): TimeBlock
    {
        $start = now()->subHours(2);

        return TimeBlock::create([
            'user_id' => $user->id,
            'external_id' => $externalId ?? ('blk_'.uniqid()),
            'start_time' => $start,
            'end_time' => $start->copy()->addHour(),
            'duration_seconds' => 3600,
            'reason' => $reason,
            'category' => 'productive',
            'category_manual' => true,
            'auto_filled' => false,
        ]);
    }

    private function topic(User $user, array $attributes = []): RevisionTopic
    {
        return RevisionTopic::create(array_merge([
            'user_id' => $user->id,
            'deck' => 'CEH',
            'title' => 'M05 Scanning',
            'ladder' => [3, 7, 30],
            'step_index' => 0,
            'fuzzy_streak' => 0,
            'next_due_date' => CarbonImmutable::today('UTC')->addDays(3)->toDateString(),
            'overdue_days' => 0,
            'status' => 'active',
        ], $attributes));
    }

    // ------------------------------------------------------------------
    // Capture (spec §4.0)
    // ------------------------------------------------------------------

    public function test_capture_files_a_block_into_a_deck(): void
    {
        $user = $this->user();
        $block = $this->block($user, 'CEH M05 Scanning');

        $this->actingAs($user)
            ->postJson('/revisions/capture', [
                'time_block_key' => (string) $block->id,
                'deck' => 'CEH',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('already', false);

        $topic = RevisionTopic::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->firstOrFail();

        $this->assertSame('CEH M05 Scanning', $topic->title);
        $this->assertSame('CEH', $topic->deck);
        $this->assertSame($block->id, $topic->source_time_block_id);
        $this->assertSame([3, 7, 30], $topic->ladder);
        $this->assertSame(
            CarbonImmutable::today('UTC')->addDays(3)->toDateString(),
            $topic->next_due_date->toDateString()
        );
    }

    public function test_capture_dedupes_same_deck_and_title(): void
    {
        $user = $this->user();
        $block1 = $this->block($user, 'CEH M05 Scanning');
        // Same topic, messy case + whitespace — must still dedupe.
        $block2 = $this->block($user, 'ceh m05   scanning');

        $this->actingAs($user)
            ->postJson('/revisions/capture', ['time_block_key' => (string) $block1->id, 'deck' => 'CEH'])
            ->assertOk()
            ->assertJsonPath('already', false);

        $this->actingAs($user)
            ->postJson('/revisions/capture', ['time_block_key' => (string) $block2->id, 'deck' => 'CEH'])
            ->assertOk()
            ->assertJsonPath('already', true);

        $this->assertSame(
            1,
            RevisionTopic::withoutGlobalScopes()->where('user_id', $user->id)->count()
        );
    }

    public function test_capture_resolves_external_id_and_srv_keys(): void
    {
        $user = $this->user();
        $block = $this->block($user, 'Physics — Rotational Motion', 'client_block_42');

        // Client-side id (the sync contract stores it in external_id).
        $this->actingAs($user)
            ->postJson('/revisions/capture', ['time_block_key' => 'client_block_42', 'deck' => 'Physics'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        // Server-only snapshot id format.
        $this->actingAs($user)
            ->postJson('/revisions/capture', ['time_block_key' => 'srv_'.$block->id, 'deck' => 'Physics'])
            ->assertOk()
            ->assertJsonPath('already', true); // same block → same title → dedupe

        $this->assertSame(
            1,
            RevisionTopic::withoutGlobalScopes()->where('user_id', $user->id)->count()
        );
    }

    public function test_capture_cannot_use_another_users_block(): void
    {
        $owner = $this->user();
        $intruder = $this->user(['email' => 'intruder@example.com']);
        $block = $this->block($owner);

        $this->actingAs($intruder)
            ->postJson('/revisions/capture', ['time_block_key' => (string) $block->id, 'deck' => 'CEH'])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertSame(
            0,
            RevisionTopic::withoutGlobalScopes()->where('user_id', $intruder->id)->count()
        );
    }

    public function test_undo_removes_a_captured_topic(): void
    {
        $user = $this->user();
        $this->block($user);
        $topic = $this->topic($user);

        $this->actingAs($user)
            ->from('/revisions')
            ->post(route('revisions.undo', $topic))
            ->assertRedirect('/revisions');

        $this->assertDatabaseCount('revision_topics', 0);
    }

    // ------------------------------------------------------------------
    // Ladder presets + custom schedules (spec §3)
    // ------------------------------------------------------------------

    public function test_capture_accepts_a_preset_schedule(): void
    {
        $user = $this->user();
        $block = $this->block($user, 'Chemistry — Alkanes');

        $this->actingAs($user)
            ->postJson('/revisions/capture', [
                'time_block_key' => (string) $block->id,
                'deck' => 'Chemistry',
                'schedule' => 'deep',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $topic = RevisionTopic::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->firstOrFail();

        $this->assertSame([3, 7, 30, 90], $topic->ladder);
        $this->assertSame(
            CarbonImmutable::today('UTC')->addDays(3)->toDateString(),
            $topic->next_due_date->toDateString()
        );
    }

    public function test_capture_accepts_a_custom_ladder_and_rejects_garbage(): void
    {
        $user = $this->user();
        $block = $this->block($user, 'Spanish — Verbos');

        $this->actingAs($user)
            ->postJson('/revisions/capture', [
                'time_block_key' => (string) $block->id,
                'deck' => 'Spanish',
                'schedule' => '1, 5',
            ])
            ->assertOk();

        $topic = RevisionTopic::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->firstOrFail();
        $this->assertSame([1, 5], $topic->ladder);

        // Garbage schedule → 422, nothing captured.
        $block2 = $this->block($user, 'Spanish — Sustantivos');
        $this->actingAs($user)
            ->postJson('/revisions/capture', [
                'time_block_key' => (string) $block2->id,
                'deck' => 'Spanish',
                'schedule' => 'whenever',
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertSame(
            1,
            RevisionTopic::withoutGlobalScopes()->where('user_id', $user->id)->count()
        );
    }

    public function test_ladder_can_be_changed_and_clamps_the_step(): void
    {
        $user = $this->user();
        $today = CarbonImmutable::today('UTC');
        $topic = $this->topic($user, [
            'step_index' => 2, // step 3 of the standard ladder
            'next_due_date' => $today->addDays(10)->toDateString(),
        ]);

        // Swap to a shorter 2-rung custom ladder: step clamps 2 → 1,
        // and the queueable topic reschedules from today + ladder[1] (5d).
        $this->actingAs($user)
            ->from('/revisions')
            ->post(route('revisions.ladder', $topic), ['schedule' => '1, 5'])
            ->assertRedirect('/revisions');

        $topic->refresh();
        $this->assertSame([1, 5], $topic->ladder);
        $this->assertSame(1, $topic->step_index);
        $this->assertSame($today->addDays(5)->toDateString(), $topic->next_due_date->toDateString());
        $this->assertSame(0, $topic->overdue_days);
    }

    public function test_intruder_cannot_change_another_users_ladder(): void
    {
        $owner = $this->user();
        $intruder = $this->user(['email' => 'intruder@example.com']);
        $topic = $this->topic($owner);

        $this->actingAs($intruder)
            ->post(route('revisions.ladder', $topic), ['schedule' => 'deep'])
            ->assertNotFound();

        $topic->refresh();
        $this->assertSame([3, 7, 30], $topic->ladder);
    }

    public function test_deep_ladder_supports_four_steps_before_graduation(): void
    {
        $user = $this->user();
        $topic = $this->topic($user, [
            'ladder' => [3, 7, 30, 90],
            'next_due_date' => CarbonImmutable::today('UTC')->toDateString(),
        ]);

        // Steps 1–3 stay active; the fourth "Got it" graduates.
        foreach ([1, 2, 3] as $expectedStep) {
            $this->actingAs($user)
                ->post(route('revisions.review', $topic), ['rating' => 'got_it']);
            $topic->refresh();
            $this->assertSame($expectedStep, $topic->step_index);
            $this->assertSame('active', $topic->status);
        }

        $this->actingAs($user)
            ->post(route('revisions.review', $topic), ['rating' => 'got_it']);
        $topic->refresh();
        $this->assertSame('graduated', $topic->status);
    }

    // ------------------------------------------------------------------
    // Reviews (spec §4.1)
    // ------------------------------------------------------------------

    public function test_review_got_it_advances_step_and_logs_history(): void
    {
        $user = $this->user();
        $topic = $this->topic($user, [
            'next_due_date' => CarbonImmutable::today('UTC')->subDay()->toDateString(),
        ]);

        $this->actingAs($user)
            ->post(route('revisions.review', $topic), ['rating' => 'got_it'])
            ->assertRedirect(route('revisions.show', $topic));

        $topic->refresh();
        $this->assertSame(1, $topic->step_index);
        $this->assertSame('active', $topic->status);
        $this->assertSame(
            CarbonImmutable::today('UTC')->addDays(7)->toDateString(),
            $topic->next_due_date->toDateString()
        );

        $review = RevisionReview::withoutGlobalScopes()
            ->where('revision_topic_id', $topic->id)
            ->firstOrFail();
        $this->assertSame('got_it', $review->rating);
        $this->assertSame(0, $review->from_step);
        $this->assertSame(1, $review->to_step);
    }

    public function test_final_review_graduates_the_topic(): void
    {
        $user = $this->user();
        $topic = $this->topic($user, [
            'step_index' => 2,
            'next_due_date' => CarbonImmutable::today('UTC')->toDateString(),
        ]);

        $this->actingAs($user)
            ->post(route('revisions.review', $topic), ['rating' => 'got_it']);

        $topic->refresh();
        $this->assertSame('graduated', $topic->status);
        $this->assertNull($topic->next_due_date);
        $this->assertNotNull($topic->graduated_at);
    }

    // ------------------------------------------------------------------
    // Missed-review policies (spec §4.2)
    // ------------------------------------------------------------------

    public function test_missed_day_carries_forward_without_penalty(): void
    {
        $user = $this->user();
        $dueYesterday = CarbonImmutable::today('UTC')->subDay()->toDateString();
        $topic = $this->topic($user, ['next_due_date' => $dueYesterday]);

        $changed = app(RevisionSchedulerService::class)
            ->applyMissedReviewPolicies($user, CarbonImmutable::today('UTC'));

        $topic->refresh();
        $this->assertSame(0, $topic->step_index);   // no downgrade at 1 day
        $this->assertSame(1, $topic->overdue_days); // badge fresh
        $this->assertSame($dueYesterday, $topic->next_due_date->toDateString()); // stays due, untouched
        $this->assertSame(0, $changed);
    }

    public function test_week_plus_missed_review_downgrades_one_step_once(): void
    {
        $user = $this->user();
        $today = CarbonImmutable::today('UTC');
        $topic = $this->topic($user, [
            'step_index' => 1, // interval ladder[1] = 7 days
            'next_due_date' => $today->subDays(8)->toDateString(),
        ]);

        $service = app(RevisionSchedulerService::class);
        $service->applyMissedReviewPolicies($user, $today);

        $topic->refresh();
        $this->assertSame(0, $topic->step_index);
        $this->assertSame(0, $topic->overdue_days);
        $this->assertSame($today->toDateString(), $topic->next_due_date->toDateString());
        $this->assertSame(
            1,
            RevisionReview::withoutGlobalScopes()
                ->where('revision_topic_id', $topic->id)
                ->where('rating', 'system_downgrade')
                ->count()
        );

        // Second run the same day: no-op (idempotent).
        $service->applyMissedReviewPolicies($user, $today);
        $topic->refresh();
        $this->assertSame(0, $topic->step_index);
        $this->assertSame(
            1,
            RevisionReview::withoutGlobalScopes()
                ->where('revision_topic_id', $topic->id)
                ->where('rating', 'system_downgrade')
                ->count()
        );
    }

    public function test_short_overdue_does_not_downgrade(): void
    {
        $user = $this->user();
        $topic = $this->topic($user, [
            'step_index' => 2, // interval 30; half = 15 → 8 days is carry-forward only
            'next_due_date' => CarbonImmutable::today('UTC')->subDays(8)->toDateString(),
        ]);

        app(RevisionSchedulerService::class)
            ->applyMissedReviewPolicies($user, CarbonImmutable::today('UTC'));

        $topic->refresh();
        $this->assertSame(2, $topic->step_index);
        $this->assertSame(8, $topic->overdue_days);
        $this->assertSame(
            0,
            RevisionReview::withoutGlobalScopes()->where('revision_topic_id', $topic->id)->count()
        );
    }

    public function test_month_plus_missed_flags_needs_relearn_and_action_resets(): void
    {
        $user = $this->user();
        $topic = $this->topic($user, [
            'step_index' => 1,
            'next_due_date' => CarbonImmutable::today('UTC')->subDays(30)->toDateString(),
        ]);

        app(RevisionSchedulerService::class)
            ->applyMissedReviewPolicies($user, CarbonImmutable::today('UTC'));

        $topic->refresh();
        $this->assertSame('needs_relearn', $topic->status);
        $this->assertSame(1, $topic->step_index); // Rule 3 never auto-downgrades

        $this->actingAs($user)
            ->from('/revisions')
            ->post(route('revisions.relearn', $topic))
            ->assertRedirect('/revisions');

        $topic->refresh();
        $this->assertSame('active', $topic->status);
        $this->assertSame(0, $topic->step_index);
        $this->assertSame(
            CarbonImmutable::today('UTC')->addDay()->toDateString(),
            $topic->next_due_date->toDateString()
        );
        $this->assertSame(
            1,
            RevisionReview::withoutGlobalScopes()
                ->where('revision_topic_id', $topic->id)
                ->where('rating', 'relearn')
                ->count()
        );
    }

    // ------------------------------------------------------------------
    // Planned breaks (spec §4.3) + daily cap (spec §4.4)
    // ------------------------------------------------------------------

    public function test_snooze_shifts_due_dates_and_clears_overdue(): void
    {
        $user = $this->user();
        $today = CarbonImmutable::today('UTC');

        $overdue = $this->topic($user, [
            'title' => 'Overdue one',
            'next_due_date' => $today->subDays(3)->toDateString(),
            'overdue_days' => 3,
        ]);
        $future = $this->topic($user, [
            'title' => 'Future one',
            'next_due_date' => $today->addDays(5)->toDateString(),
        ]);

        $this->actingAs($user)
            ->from('/revisions')
            ->post(route('revisions.snooze'), ['days' => 7])
            ->assertRedirect('/revisions');

        $overdue->refresh();
        $future->refresh();

        // Overdue rebases from today; future shifts from its own date.
        $this->assertSame($today->addDays(7)->toDateString(), $overdue->next_due_date->toDateString());
        $this->assertSame($today->addDays(12)->toDateString(), $future->next_due_date->toDateString());
        $this->assertSame(0, $overdue->overdue_days);
        $this->assertSame(0, $overdue->step_index); // steps untouched
    }

    public function test_pause_excludes_from_queue_and_resume_requeues(): void
    {
        $user = $this->user();
        $today = CarbonImmutable::today('UTC');
        $topic = $this->topic($user, ['next_due_date' => $today->toDateString()]);

        $this->actingAs($user)
            ->from('/revisions')
            ->post(route('revisions.pause', $topic), ['until' => $today->addDays(10)->toDateString()])
            ->assertRedirect('/revisions');

        $topic->refresh();
        $this->assertSame('paused', $topic->status);
        $this->assertNull($topic->next_due_date);

        // Paused topic is not in the due queue.
        $response = $this->actingAs($user)->get('/revisions');
        $response->assertOk();
        $this->assertCount(0, $response->viewData('queue'));

        $this->actingAs($user)
            ->from('/revisions')
            ->post(route('revisions.resume', $topic))
            ->assertRedirect('/revisions');

        $topic->refresh();
        $this->assertSame('active', $topic->status);
        // Spec §4.3: on resume, next_due = paused_until + 1 day.
        $this->assertSame($today->addDays(11)->toDateString(), $topic->next_due_date->toDateString());
    }

    public function test_daily_cap_defers_overflow_to_tomorrow(): void
    {
        $user = $this->user();
        $today = CarbonImmutable::today('UTC');

        for ($i = 1; $i <= 7; $i++) {
            $this->topic($user, [
                'title' => "Topic {$i}",
                'next_due_date' => $today->subDay()->toDateString(),
            ]);
        }

        $response = $this->actingAs($user)->get('/revisions');
        $response->assertOk();

        $this->assertCount(5, $response->viewData('queue'));
        $this->assertSame(2, $response->viewData('deferredCount'));

        // Overflow persisted as deferred-to-tomorrow; the rest stay due.
        // whereDate() is required because the 'date' cast stores
        // 'Y-m-d H:i:s' strings, so an exact 'Y-m-d' match never hits.
        $this->assertSame(
            2,
            RevisionTopic::withoutGlobalScopes()
                ->where('user_id', $user->id)
                ->whereDate('next_due_date', $today->addDay())
                ->count()
        );
        $this->assertSame(
            5,
            RevisionTopic::withoutGlobalScopes()
                ->where('user_id', $user->id)
                ->whereDate('next_due_date', $today->subDay())
                ->count()
        );
    }

    // ------------------------------------------------------------------
    // Tenant isolation + rendering + full path
    // ------------------------------------------------------------------

    public function test_users_cannot_see_or_review_each_others_topics(): void
    {
        $owner = $this->user();
        $intruder = $this->user(['email' => 'intruder@example.com']);
        $topic = $this->topic($owner);

        $this->actingAs($intruder)->get(route('revisions.show', $topic))->assertNotFound();
        $this->actingAs($intruder)
            ->post(route('revisions.review', $topic), ['rating' => 'got_it'])
            ->assertNotFound();

        $topic->refresh();
        $this->assertSame(0, $topic->step_index);
    }

    public function test_revisions_page_renders_for_empty_account(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->get('/revisions')
            ->assertOk()
            ->assertSee('Revision Ladder');
    }

    public function test_topic_page_renders_recall_and_history(): void
    {
        $user = $this->user();
        $topic = $this->topic($user);

        $this->actingAs($user)
            ->get(route('revisions.show', $topic))
            ->assertOk()
            ->assertSee('Recall session')
            ->assertSee('M05 Scanning');
    }

    public function test_ceh_style_full_path_capture_to_graduation(): void
    {
        $user = $this->user();
        $block = $this->block($user, 'CEH M01 Introduction');

        $this->actingAs($user)
            ->postJson('/revisions/capture', [
                'time_block_key' => (string) $block->id,
                'deck' => 'CEH',
            ])
            ->assertOk();

        $topic = RevisionTopic::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->firstOrFail();

        // Fast-forward: make it due today, then walk the whole ladder.
        $topic->forceFill(['next_due_date' => CarbonImmutable::today('UTC')->toDateString()])->save();

        foreach ([1, 2] as $expectedStep) {
            $this->actingAs($user)
                ->post(route('revisions.review', $topic), ['rating' => 'got_it']);
            $topic->refresh();
            $this->assertSame($expectedStep, $topic->step_index);
        }

        // Final step graduates.
        $this->actingAs($user)
            ->post(route('revisions.review', $topic), ['rating' => 'got_it']);

        $topic->refresh();
        $this->assertSame('graduated', $topic->status);
        $this->assertNull($topic->next_due_date);
        $this->assertSame(
            3,
            RevisionReview::withoutGlobalScopes()->where('revision_topic_id', $topic->id)->count()
        );
    }
}