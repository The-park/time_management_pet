<?php

namespace App\Services;

use App\Models\ActivityLabel;
use App\Models\DailyTask;
use App\Models\Goal;
use App\Models\GoalLog;
use App\Models\RevisionReview;
use App\Models\RevisionTopic;
use App\Models\Rule;
use App\Models\TimeBlock;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Builds a JSON-serialisable snapshot of a user's data for the
 * email-backup feature. Bypasses the BelongsToUser global scope
 * deliberately — admin/system callers need access regardless of
 * the currently-authenticated user.
 *
 * Output schema is stable: callers (re-import scripts, the user's
 * own analytics) can rely on the key names. If we ever need to
 * change a field, bump `meta.schema_version`.
 */
class DataExportService
{
    // v6: added `daily_tasks` (TASKS_FEATURE_TRACKER.md T7).
    // v7: added `daily_tasks.carried_from_year` (yearly carry-over trail,
    //     2027-01-01 fix — pending yearly tasks roll into the new year).
    public const SCHEMA_VERSION = 7;

    /**
     * Build the export payload as a PHP array. JSON-encoding is left
     * to the caller (the Mailable attaches it via Storage::put or
     * builds a string at send time).
     *
     * @param  CarbonImmutable|null  $rangeStart  inclusive; null = signup date
     * @param  CarbonImmutable|null  $rangeEnd    inclusive; null = today end-of-day
     * @return array{meta:array, user:array, time_blocks:array, goals:array, goal_logs:array, rules:array, activity_labels:array, revision_topics:array, revision_reviews:array, daily_tasks:array}
     */
    public function build(User $user, ?CarbonImmutable $rangeStart = null, ?CarbonImmutable $rangeEnd = null): array
    {
        $signup = CarbonImmutable::parse($user->created_at ?? now());
        $rangeStart = $rangeStart ?? $signup;
        $rangeEnd   = $rangeEnd   ?? CarbonImmutable::now();

        // Normalise to whole-day windows so 'from May 1 to May 3' captures
        // every block logged on May 3 regardless of the time component.
        $startDt = $rangeStart->startOfDay();
        $endDt   = $rangeEnd->endOfDay();

        $blocks = TimeBlock::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereBetween('start_time', [$startDt, $endDt])
            ->orderBy('start_time')
            ->get();

        $goals = Goal::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->orderBy('start_date')
            ->get();

        $rules = Rule::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->ordered()
            ->get();

        $activityLabels = ActivityLabel::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->orderBy('name')
            ->get();

        $blocksOut = $blocks->map(function (TimeBlock $b) {
            return [
                'id'              => $b->id,
                'external_id'     => $b->external_id,
                // Encrypted in storage; auto-decrypted by the cast on read.
                'reason'          => (string) ($b->reason ?? ''),
                'start_time'      => optional($b->start_time)->toIso8601String(),
                'end_time'        => optional($b->end_time)->toIso8601String(),
                'duration_seconds'=> (int) $b->duration_seconds,
                'category'        => $b->category,
                'custom_label_id' => $b->custom_label_id,
                'custom_label_name' => $b->custom_label_name,
                'category_manual' => (bool) $b->category_manual,
                'auto_filled'     => (bool) $b->auto_filled,
                // Sync-contract fields. Without these a restored block
                // would silently lose its origin and split/ambiguity state.
                'source'              => $b->source,
                'split_migrated'      => (bool) $b->split_migrated,
                'ambiguity_pending'   => (bool) $b->ambiguity_pending,
                'created_at'      => optional($b->created_at)->toIso8601String(),
                'updated_at'      => optional($b->updated_at)->toIso8601String(),
            ];
        })->all();

        $goalsOut = $goals->map(function (Goal $g) {
            return [
                'id'              => $g->id,
                'title'           => $g->title,
                // Encrypted in storage; auto-decrypted by the cast on read.
                'description'     => (string) ($g->description ?? ''),
                'category'        => $g->category,
                'start_date'      => optional($g->start_date)->toDateString(),
                'target_date'     => optional($g->target_date)->toDateString(),
                'original_target_date' => optional($g->original_target_date)->toDateString(),
                'keywords'        => is_array($g->keywords) ? $g->keywords : [],
                'status'          => $g->status,
                'completed_at'    => optional($g->completed_at)->toIso8601String(),
                'extension_count' => (int) $g->extension_count,
                'change_count'    => (int) $g->change_count,
                'created_at'      => optional($g->created_at)->toIso8601String(),
            ];
        })->all();

        $rulesOut = $rules->map(function (Rule $r) {
            return [
                'id'         => $r->id,
                'text'       => $r->text,
                'sort_order' => (int) $r->sort_order,
                'is_active'  => (bool) $r->is_active,
                'created_at' => optional($r->created_at)->toIso8601String(),
                'updated_at' => optional($r->updated_at)->toIso8601String(),
            ];
        })->all();

        $labelsOut = $activityLabels->map(function (ActivityLabel $label) {
            return [
                'id' => $label->id,
                'name' => $label->name,
                'category' => $label->category,
                'focus_area' => $label->focus_area ?? 'life',
                'color' => $label->color,
                'is_archived' => (bool) $label->is_archived,
                'created_at' => optional($label->created_at)->toIso8601String(),
                'updated_at' => optional($label->updated_at)->toIso8601String(),
            ];
        })->all();

        // Goal audit trail. `goal_id` references the `id` of a goal inside
        // this same file, so BackupRestoreService can remap logs onto
        // recreated goals when a backup is re-imported.
        $goalLogs = GoalLog::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get();

        $goalLogsOut = $goalLogs->map(function (GoalLog $l) {
            return [
                'goal_id'    => $l->goal_id,
                'action'     => $l->action,
                'old_value'  => is_array($l->old_value) ? $l->old_value : null,
                'new_value'  => is_array($l->new_value) ? $l->new_value : null,
                'reason'     => (string) ($l->reason ?? ''),
                'created_at' => optional($l->created_at)->toIso8601String(),
            ];
        })->all();

        // Revision Ladder (spaced repetition). Stateful entities like goals:
        // the whole ladder is exported regardless of the block range, because
        // a half-restored ladder is useless for disaster recovery.
        // `revision_topic_id` references the `id` of a revision_topics entry
        // inside this same file, so BackupRestoreService can remap reviews
        // onto recreated topics.
        $revisionTopics = RevisionTopic::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get();

        $revisionTopicsOut = $revisionTopics->map(function (RevisionTopic $t) {
            return [
                'id'                   => $t->id,
                'deck'                 => $t->deck,
                'title'                => $t->title,
                // Encrypted in storage; auto-decrypted by the cast on read.
                'description'          => (string) ($t->description ?? ''),
                'source_time_block_id' => $t->source_time_block_id,
                'ladder'               => is_array($t->ladder) ? $t->ladder : [],
                'step_index'           => (int) $t->step_index,
                'fuzzy_streak'         => (int) $t->fuzzy_streak,
                'next_due_date'        => optional($t->next_due_date)->toDateString(),
                'last_reviewed_at'     => optional($t->last_reviewed_at)->toIso8601String(),
                'overdue_days'         => (int) $t->overdue_days,
                'status'               => $t->status,
                'paused_until'         => optional($t->paused_until)->toDateString(),
                'graduated_at'         => optional($t->graduated_at)->toIso8601String(),
                'created_at'           => optional($t->created_at)->toIso8601String(),
            ];
        })->all();

        $revisionReviewsOut = RevisionReview::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get()
            ->map(function (RevisionReview $r) {
                return [
                    'revision_topic_id' => $r->revision_topic_id,
                    'reviewed_at'       => optional($r->reviewed_at)->toIso8601String(),
                    'rating'            => $r->rating,
                    'from_step'         => (int) $r->from_step,
                    'to_step'           => (int) $r->to_step,
                    'next_due'          => optional($r->next_due)->toDateString(),
                    // Encrypted in storage; auto-decrypted by the cast on read.
                    'note'              => (string) ($r->note ?? ''),
                    'created_at'        => optional($r->created_at)->toIso8601String(),
                ];
            })->all();

        // Daily & Yearly to-do tasks (TASKS_FEATURE_TRACKER.md T7). Stateful
        // like the revision ladder: the whole list is exported regardless of
        // the block range — a half-restored task list is useless for disaster
        // recovery, and yearly lists in particular span the full year.
        $dailyTasks = DailyTask::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get();

        $dailyTasksOut = $dailyTasks->map(function (DailyTask $t) {
            return [
                'id'              => $t->id,
                'kind'            => $t->kind,
                // Encrypted in storage; auto-decrypted by the cast on read.
                'title'           => (string) ($t->title ?? ''),
                'description'     => (string) ($t->description ?? ''),
                'due_date'        => optional($t->due_date)->toDateString(),
                'status'          => $t->status,
                'completed_at'    => optional($t->completed_at)->toIso8601String(),
                'rolled_from'     => optional($t->rolled_from)->toDateString(),
                'rollover_count'  => (int) $t->rollover_count,
                'year'            => $t->year !== null ? (int) $t->year : null,
                'carried_from_year' => $t->carried_from_year !== null ? (int) $t->carried_from_year : null,
                'created_at'      => optional($t->created_at)->toIso8601String(),
            ];
        })->all();

        return [
            'meta' => [
                'schema_version' => self::SCHEMA_VERSION,
                'app'            => config('app.name'),
                'generated_at'   => CarbonImmutable::now()->toIso8601String(),
                'range_start'    => $startDt->toDateString(),
                'range_end'      => $endDt->toDateString(),
                'blocks_count'   => count($blocksOut),
                'goals_count'    => count($goalsOut),
                'rules_count'    => count($rulesOut),
                'activity_labels_count' => count($labelsOut),
                'goal_logs_count' => count($goalLogsOut),
                'revision_topics_count' => count($revisionTopicsOut),
                'revision_reviews_count' => count($revisionReviewsOut),
                'daily_tasks_count' => count($dailyTasksOut),
                'is_complete'    => $rangeStart->lessThanOrEqualTo($signup),
            ],
            'user' => [
                'id'                    => $user->id,
                'name'                  => $user->name,
                'email'                 => $user->email,
                'signup_date'           => $signup->toDateString(),
                'timezone'              => $user->timezone,
                'wake_up_time'          => $user->wake_up_time,
                'end_of_day_time'       => $user->end_of_day_time,
                'gap_threshold_minutes' => $user->gap_threshold_minutes,
            ],
            'time_blocks' => $blocksOut,
            'goals'       => $goalsOut,
            'goal_logs'   => $goalLogsOut,
            'rules'       => $rulesOut,
            'activity_labels' => $labelsOut,
            'revision_topics' => $revisionTopicsOut,
            'revision_reviews' => $revisionReviewsOut,
            'daily_tasks' => $dailyTasksOut,
        ];
    }

    /**
     * Serialise the payload to a JSON string ready for attachment.
     * Pretty-printed so the user can open it in any text editor and
     * read it; minor size cost is irrelevant for typical exports
     * (low MB even for power users).
     */
    public function toJson(array $payload): string
    {
        return json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * Suggested filename. Includes the range so the user can stack
     * multiple exports in a folder without overwriting each other.
     */
    public function filename(array $payload): string
    {
        $userId = $payload['user']['id'] ?? 'user';
        $start  = $payload['meta']['range_start']  ?? 'unknown';
        $end    = $payload['meta']['range_end']    ?? 'unknown';
        $stamp  = CarbonImmutable::now()->format('Ymd-His');
        return "chrono-backup-user{$userId}-{$start}-to-{$end}-{$stamp}.json";
    }
}
