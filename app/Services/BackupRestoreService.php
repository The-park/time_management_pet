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
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Re-imports a user-data-backup JSON file (the attachment from
 * UserDataBackupMail) back into the server.
 *
 * Design contract — "the user uploads the COMPLETE backup file, but only
 * the lost data is written":
 *
 *  - Day-gap rule: the backup's blocks are grouped by calendar day. A day
 *    is only restored when the server has zero blocks for that day. If the
 *    server still holds that day (even partially), the live data wins and
 *    the whole day is skipped — so a full-file upload after losing, say,
 *    10 days backfills exactly those 10 days and never duplicates or mixes
 *    with surviving data.
 *  - Today (and any future day) is never written: it is in progress and
 *    the daily backups already end at yesterday.
 *  - external_id dedupe: blocks whose external_id already exists on the
 *    server are skipped (the DB unique index on (user_id, external_id) is
 *    the final backstop).
 *  - Labels/goals/rules are matched case-insensitively by name/title/text;
 *    existing rows are left untouched, missing ones are recreated with a
 *    fresh id. Block label references are remapped through the new ids.
 *  - Goal audit logs are only recreated for goals that were themselves
 *    recreated (an existing goal keeps its own history).
 *  - Revision Ladder topics are matched deck + title case-insensitively
 *    (the same dedupe key the capture widget uses). Existing topics keep
 *    their own review history; reviews are only rebuilt for topics this
 *    restore created. The source-block link is dropped because restored
 *    blocks receive fresh ids.
 *  - Profile settings (timezone, wake/sleep, gap threshold) are only
 *    filled in while the account still sits at its defaults — customised
 *    settings are never clobbered by an older file.
 *  - Everything runs in one transaction; a failure leaves no half-restored
 *    state. The time-block sync revision is bumped when blocks are written
 *    so open browser tabs re-hydrate from the server snapshot.
 */
class BackupRestoreService
{
    private const LABEL_CATEGORIES = ['productive', 'wasted', 'neutral'];
    private const LABEL_COLORS = [
        'productive' => '#0f766e',
        'wasted' => '#be123c',
        'neutral' => '#64748b',
    ];
    private const LABEL_FOCUS_AREAS = ['study', 'life', 'recovery', 'other'];
    private const GOAL_STATUSES = ['active', 'completed', 'abandoned', 'missed'];
    private const BLOCK_CATEGORIES = ['productive', 'wasted', 'neutral', 'unknown'];

    /** Mirrors the users-table schema defaults (see create_users migration). */
    private const PROFILE_DEFAULTS = [
        'timezone' => 'UTC',
        'wake_up_time' => '07:00',
        'end_of_day_time' => '22:00',
        'gap_threshold_minutes' => 60,
    ];

    public function __construct(private RevisionSchedulerService $scheduler)
    {
    }

    /**
     * Decode and structurally validate an uploaded backup file.
     *
     * @throws ValidationException on 'backup_file'
     */
    public function parse(string $json): array
    {
        $payload = json_decode($json, true);

        if (! is_array($payload)) {
            throw ValidationException::withMessages([
                'backup_file' => 'That file is not valid JSON. Upload the .json file exactly as it was emailed to you.',
            ]);
        }

        $version = $payload['meta']['schema_version'] ?? null;
        if (! is_numeric($version)) {
            throw ValidationException::withMessages([
                'backup_file' => 'This file has no backup schema version — it is not a Chrono backup file.',
            ]);
        }
        if ((int) $version > DataExportService::SCHEMA_VERSION) {
            throw ValidationException::withMessages([
                'backup_file' => 'This backup was made by a newer version of the app. Update the server (or ask your admin) before restoring it.',
            ]);
        }

        foreach (['time_blocks', 'goals', 'rules', 'activity_labels'] as $key) {
            if (! array_key_exists($key, $payload) || ! is_array($payload[$key])) {
                throw ValidationException::withMessages([
                    'backup_file' => 'This file is missing the "'.$key.'" section — it does not look like a complete Chrono backup.',
                ]);
            }
        }

        return $payload;
    }

    /**
     * Merge the backup into the account. Returns a summary array that the
     * controller turns into a user-facing toast.
     *
     * @throws ValidationException on 'backup_file' (ownership problems)
     */
    public function restore(User $user, array $payload): array
    {
        $this->assertOwnership($user, $payload);

        return DB::transaction(function () use ($user, $payload) {
            $labels = $this->restoreLabels($user, $payload['activity_labels']);
            $blocks = $this->restoreBlocks($user, $payload['time_blocks'], $labels['map']);
            $goals = $this->restoreGoals($user, $payload['goals'], $payload['goal_logs'] ?? []);
            $rules = $this->restoreRules($user, $payload['rules']);
            // Pre-v5 files simply carry no revision sections; both default
            // to empty and the ladder stays untouched.
            $revisions = $this->restoreRevisionTopics(
                $user,
                $payload['revision_topics'] ?? [],
                $payload['revision_reviews'] ?? [],
            );
            // Pre-v6 files simply carry no daily_tasks section; it defaults
            // to empty and the task list stays untouched (TASKS_FEATURE_TRACKER.md T7).
            $tasks = $this->restoreDailyTasks($user, $payload['daily_tasks'] ?? []);
            $profile = $this->restoreProfile($user, $payload['user'] ?? []);

            // Bump the sync revision so open browser tabs discard their
            // stale localStorage baseline and re-hydrate from the server.
            if ($blocks['blocks_restored'] > 0) {
                $user->increment('time_blocks_revision');
            }

            return array_merge($labels, $blocks, $goals, $rules, $revisions, $tasks, $profile);
        });
    }

    /**
     * A backup may only be restored onto the account it was exported for.
     * Email is the stable identity (ids change when an account is rebuilt).
     */
    private function assertOwnership(User $user, array $payload): void
    {
        $ownerEmail = strtolower(trim((string) ($payload['user']['email'] ?? '')));

        if ($ownerEmail === '') {
            throw ValidationException::withMessages([
                'backup_file' => 'This backup file does not say which account it belongs to, so it cannot be verified. Contact your admin for help.',
            ]);
        }

        if ($ownerEmail !== strtolower((string) $user->email)) {
            throw ValidationException::withMessages([
                'backup_file' => 'This backup belongs to a different account (exported for "'.filter_var((string) ($payload['user']['email'] ?? ''), FILTER_SANITIZE_EMAIL).'"). Sign in with that account to restore it.',
            ]);
        }
    }

    /**
     * Recreate missing labels; existing ones win and are never modified.
     *
     * @return array{map:array<int,int>, labels_created:int, labels_skipped:int}
     */
    private function restoreLabels(User $user, array $labels): array
    {
        $existing = ActivityLabel::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy(fn (ActivityLabel $l) => strtolower(trim($l->name)));

        $map = [];
        $created = 0;
        $skipped = 0;

        foreach ($labels as $label) {
            if (! is_array($label)) {
                $skipped++;
                continue;
            }
            $name = trim((string) ($label['name'] ?? ''));
            if ($name === '') {
                $skipped++;
                continue;
            }

            $key = strtolower($name);
            if (isset($existing[$key])) {
                // Server copy wins; just remember the id mapping for blocks.
                $map[(int) ($label['id'] ?? 0)] = $existing[$key]->id;
                $skipped++;
                continue;
            }

            $category = in_array($label['category'] ?? null, self::LABEL_CATEGORIES, true)
                ? $label['category']
                : 'productive';

            $new = ActivityLabel::create([
                'user_id' => $user->id,
                'name' => mb_substr($name, 0, 80),
                'category' => $category,
                'focus_area' => in_array($label['focus_area'] ?? null, self::LABEL_FOCUS_AREAS, true)
                    ? $label['focus_area']
                    : 'life',
                'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($label['color'] ?? ''))
                    ? $label['color']
                    : self::LABEL_COLORS[$category],
                'is_archived' => (bool) ($label['is_archived'] ?? false),
            ]);
            $this->preserveCreatedAt($new, $label['created_at'] ?? null);

            $existing[$key] = $new;
            $map[(int) ($label['id'] ?? 0)] = $new->id;
            $created++;
        }

        return ['map' => $map, 'labels_created' => $created, 'labels_skipped' => $skipped];
    }

    /**
     * Gap-day restore. Only days with zero server blocks are written,
     * today/future days are skipped, and existing external_ids never
     * duplicate.
     *
     * @param  array<int,int>  $labelMap  old label id => current label id
     * @return array{blocks_restored:int, days_restored:int, blocks_skipped_existing_days:int, blocks_skipped_existing_ids:int, blocks_skipped_today:int, blocks_malformed:int}
     */
    private function restoreBlocks(User $user, array $blocks, array $labelMap): array
    {
        // Group backup blocks by calendar day (dates as stored — the sync
        // contract writes them in the app timezone, UTC by default).
        $byDay = [];
        $malformed = 0;
        foreach ($blocks as $block) {
            if (! is_array($block)) {
                $malformed++;
                continue;
            }
            $start = $this->parseDateTime($block['start_time'] ?? null);
            if ($start === null) {
                $malformed++;
                continue;
            }
            $byDay[$start->toDateString()][] = $block;
        }
        ksort($byDay);

        // Which days does the server already hold? Those are "not lost".
        $serverDays = TimeBlock::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->get(['start_time'])
            ->map(fn (TimeBlock $b) => $b->start_time->toDateString())
            ->unique()
            ->flip();

        // Second dedupe layer on top of the DB unique index.
        $existingExternalIds = TimeBlock::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereNotNull('external_id')
            ->pluck('external_id')
            ->flip();

        $todayKey = Carbon::now()->toDateString();

        $restored = 0;
        $skippedExistingDays = 0;
        $skippedExistingIds = 0;
        $skippedToday = 0;
        $daysRestored = 0;

        foreach ($byDay as $day => $dayBlocks) {
            if ($day >= $todayKey) {
                // Today is in progress; future days do not exist yet.
                $skippedToday += count($dayBlocks);
                continue;
            }
            if ($serverDays->has($day)) {
                // This day survived — live data wins, skip the whole day.
                $skippedExistingDays += count($dayBlocks);
                continue;
            }

            foreach ($dayBlocks as $block) {
                $record = $this->blockRecord($user, $block, $labelMap);
                if ($record === null) {
                    $malformed++;
                    continue;
                }
                $externalId = $record['external_id'];
                if ($externalId !== null && $existingExternalIds->has($externalId)) {
                    $skippedExistingIds++;
                    continue;
                }
                TimeBlock::create($record);
                if ($externalId !== null) {
                    $existingExternalIds[$externalId] = true;
                }
                $restored++;
            }
            $daysRestored++;
        }

        return [
            'blocks_restored' => $restored,
            'days_restored' => $daysRestored,
            'blocks_skipped_existing_days' => $skippedExistingDays,
            'blocks_skipped_existing_ids' => $skippedExistingIds,
            'blocks_skipped_today' => $skippedToday,
            'blocks_malformed' => $malformed,
        ];
    }

    /**
     * @param  array<int,int>  $labelMap
     * @return array<string,mixed>|null  null when the row is unusable
     */
    private function blockRecord(User $user, array $block, array $labelMap): ?array
    {
        $start = $this->parseDateTime($block['start_time'] ?? null);
        $duration = (int) ($block['duration_seconds'] ?? 0);
        if ($start === null || $duration <= 0) {
            return null;
        }

        $end = $this->parseDateTime($block['end_time'] ?? null);
        if ($end === null || $end->lte($start)) {
            $end = $start->copy()->addSeconds($duration);
        }

        $oldLabelId = $block['custom_label_id'] ?? null;
        $mappedLabelId = $oldLabelId !== null
            ? ($labelMap[(int) $oldLabelId] ?? null)
            : null;

        $externalId = trim((string) ($block['external_id'] ?? ''));

        return [
            'user_id' => $user->id,
            'external_id' => $externalId !== '' ? $externalId : null,
            'start_time' => $start,
            'end_time' => $end,
            'duration_seconds' => $duration,
            'reason' => (string) ($block['reason'] ?? ''),
            'source' => is_string($block['source'] ?? null) ? $block['source'] : null,
            'category' => in_array($block['category'] ?? null, self::BLOCK_CATEGORIES, true)
                ? $block['category']
                : null,
            'custom_label_id' => $mappedLabelId,
            'custom_label_name' => is_string($block['custom_label_name'] ?? null)
                ? mb_substr($block['custom_label_name'], 0, 80)
                : null,
            'category_manual' => (bool) ($block['category_manual'] ?? false),
            'split_migrated' => (bool) ($block['split_migrated'] ?? false),
            'ambiguity_pending' => (bool) ($block['ambiguity_pending'] ?? false),
            'auto_filled' => (bool) ($block['auto_filled'] ?? false),
        ];
    }

    /**
     * Recreate missing goals (match: title + start date, case-insensitive)
     * and their audit logs. Existing goals are never touched.
     *
     * @return array{goals_created:int, goals_skipped:int, goal_logs_created:int}
     */
    private function restoreGoals(User $user, array $goals, array $goalLogs): array
    {
        $existing = Goal::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy(fn (Goal $g) => $this->goalKey($g->title, $g->start_date?->toDateString()));

        $map = [];          // old goal id => current goal id
        $newGoalIds = [];   // ids of goals created by this restore
        $created = 0;
        $skipped = 0;

        foreach ($goals as $goal) {
            if (! is_array($goal)) {
                $skipped++;
                continue;
            }
            $title = trim((string) ($goal['title'] ?? ''));
            $startDate = $this->parseDay($goal['start_date'] ?? null);
            if ($title === '' || $startDate === null) {
                $skipped++;
                continue;
            }

            $key = $this->goalKey($title, $startDate);
            if (isset($existing[$key])) {
                $map[(int) ($goal['id'] ?? 0)] = $existing[$key]->id;
                $skipped++;
                continue;
            }

            $new = Goal::create([
                'user_id' => $user->id,
                'title' => mb_substr($title, 0, 255),
                'description' => (string) ($goal['description'] ?? ''),
                'category' => is_string($goal['category'] ?? null) ? mb_substr($goal['category'], 0, 32) : 'custom',
                'start_date' => $startDate,
                'target_date' => $this->parseDay($goal['target_date'] ?? null) ?? $startDate,
                'original_target_date' => $this->parseDay($goal['original_target_date'] ?? null) ?? $startDate,
                'keywords' => is_array($goal['keywords'] ?? null) ? $goal['keywords'] : [],
                'status' => in_array($goal['status'] ?? null, self::GOAL_STATUSES, true) ? $goal['status'] : 'active',
                'completed_at' => $this->parseDateTime($goal['completed_at'] ?? null),
                'extension_count' => max(0, (int) ($goal['extension_count'] ?? 0)),
                'change_count' => max(0, (int) ($goal['change_count'] ?? 0)),
            ]);
            $this->preserveCreatedAt($new, $goal['created_at'] ?? null);

            $existing[$key] = $new;
            $map[(int) ($goal['id'] ?? 0)] = $new->id;
            $newGoalIds[$new->id] = true;
            $created++;
        }

        // Audit logs are only rebuilt for goals this restore created — an
        // existing goal keeps its own history untouched.
        $logsCreated = 0;
        foreach ($goalLogs as $log) {
            if (! is_array($log)) {
                continue;
            }
            $oldGoalId = (int) ($log['goal_id'] ?? 0);
            $newGoalId = $map[$oldGoalId] ?? null;
            if ($newGoalId === null || ! isset($newGoalIds[$newGoalId])) {
                continue;
            }
            $action = (string) ($log['action'] ?? '');
            if ($action === '') {
                continue;
            }
            $entry = GoalLog::create([
                'goal_id' => $newGoalId,
                'user_id' => $user->id,
                'action' => $action,
                'old_value' => is_array($log['old_value'] ?? null) ? $log['old_value'] : null,
                'new_value' => is_array($log['new_value'] ?? null) ? $log['new_value'] : null,
                'reason' => (string) ($log['reason'] ?? ''),
            ]);
            if (! empty($log['created_at'])) {
                $entry->forceFill(['created_at' => $log['created_at']])->saveQuietly();
            }
            $logsCreated++;
        }

        return ['goals_created' => $created, 'goals_skipped' => $skipped, 'goal_logs_created' => $logsCreated];
    }

    /**
     * Recreate missing rules (match: trimmed text, case-insensitive).
     */
    private function restoreRules(User $user, array $rules): array
    {
        $existing = Rule::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->get()
            ->map(fn (Rule $r) => strtolower(trim($r->text)))
            ->flip();

        $created = 0;
        $skipped = 0;
        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                $skipped++;
                continue;
            }
            $text = trim((string) ($rule['text'] ?? ''));
            if ($text === '') {
                $skipped++;
                continue;
            }
            $key = strtolower($text);
            if ($existing->has($key)) {
                $skipped++;
                continue;
            }
            Rule::create([
                'user_id' => $user->id,
                'text' => mb_substr($text, 0, 255),
                'sort_order' => (int) ($rule['sort_order'] ?? 0),
                'is_active' => (bool) ($rule['is_active'] ?? true),
            ]);
            $existing[$key] = true;
            $created++;
        }

        return ['rules_created' => $created, 'rules_skipped' => $skipped];
    }

    /**
     * Recreate missing Revision Ladder topics (match: deck + title,
     * case-insensitive — the same dedupe key the capture widget uses) and
     * their review history. Existing topics win and are never touched;
     * reviews are only rebuilt for topics this restore created, so a
     * surviving topic keeps its own honest audit trail.
     *
     * source_time_block_id is intentionally not remapped: block ids are
     * auto-increment and a restored block gets a fresh id, so the link is
     * dropped (null) rather than pointed at an unrelated row.
     *
     * @param  array<int,array<mixed,mixed>>  $topics
     * @param  array<int,array<mixed,mixed>>  $reviews
     * @return array{revision_topics_created:int, revision_topics_skipped:int, revision_reviews_created:int}
     */
    private function restoreRevisionTopics(User $user, array $topics, array $reviews): array
    {
        $existing = RevisionTopic::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy(fn (RevisionTopic $t) => $this->revisionKey($t->deck, $t->title));

        $map = [];          // old topic id => current topic id
        $newTopicIds = [];  // ids of topics created by this restore
        $created = 0;
        $skipped = 0;

        foreach ($topics as $topic) {
            if (! is_array($topic)) {
                $skipped++;
                continue;
            }
            $title = trim((string) ($topic['title'] ?? ''));
            if ($title === '') {
                $skipped++;
                continue;
            }
            $deck = is_string($topic['deck'] ?? null) ? mb_substr(trim($topic['deck']), 0, 120) : null;

            $key = $this->revisionKey($deck, $title);
            if (isset($existing[$key])) {
                // Server copy wins; just remember the id mapping for reviews.
                $map[(int) ($topic['id'] ?? 0)] = $existing[$key]->id;
                $skipped++;
                continue;
            }

            $status = in_array($topic['status'] ?? null, RevisionTopic::STATUSES, true)
                ? $topic['status']
                : RevisionTopic::STATUS_ACTIVE;

            $new = RevisionTopic::create([
                'user_id' => $user->id,
                'deck' => $deck,
                'title' => mb_substr($title, 0, 255),
                'description' => is_string($topic['description'] ?? null) && trim($topic['description']) !== ''
                    ? $topic['description']
                    : null,
                'source_time_block_id' => null,
                'ladder' => $this->scheduler->normalizeLadder($topic['ladder'] ?? null),
                'step_index' => min(255, max(0, (int) ($topic['step_index'] ?? 0))),
                'fuzzy_streak' => min(255, max(0, (int) ($topic['fuzzy_streak'] ?? 0))),
                'next_due_date' => $this->parseDay($topic['next_due_date'] ?? null),
                'last_reviewed_at' => $this->parseDateTime($topic['last_reviewed_at'] ?? null),
                'overdue_days' => min(65535, max(0, (int) ($topic['overdue_days'] ?? 0))),
                'status' => $status,
                'paused_until' => $this->parseDay($topic['paused_until'] ?? null),
                'graduated_at' => $this->parseDateTime($topic['graduated_at'] ?? null),
            ]);
            $this->preserveCreatedAt($new, $topic['created_at'] ?? null);

            $existing[$key] = $new;
            $map[(int) ($topic['id'] ?? 0)] = $new->id;
            $newTopicIds[$new->id] = true;
            $created++;
        }

        // Audit rows are only rebuilt for topics this restore created — a
        // surviving topic keeps its own history untouched.
        $reviewsCreated = 0;
        foreach ($reviews as $review) {
            if (! is_array($review)) {
                continue;
            }
            $oldTopicId = (int) ($review['revision_topic_id'] ?? 0);
            $newTopicId = $map[$oldTopicId] ?? null;
            if ($newTopicId === null || ! isset($newTopicIds[$newTopicId])) {
                continue;
            }
            $rating = (string) ($review['rating'] ?? '');
            if (! in_array($rating, RevisionReview::RATINGS, true)) {
                continue;
            }
            RevisionReview::create([
                'revision_topic_id' => $newTopicId,
                'user_id' => $user->id,
                'reviewed_at' => $this->parseDateTime($review['reviewed_at'] ?? null) ?? Carbon::now(),
                'rating' => $rating,
                'from_step' => min(255, max(0, (int) ($review['from_step'] ?? 0))),
                'to_step' => min(255, max(0, (int) ($review['to_step'] ?? 0))),
                'next_due' => $this->parseDay($review['next_due'] ?? null),
                'note' => is_string($review['note'] ?? null) && trim($review['note']) !== ''
                    ? mb_substr(trim($review['note']), 0, 2000)
                    : null,
            ]);
            $reviewsCreated++;
        }

        return [
            'revision_topics_created' => $created,
            'revision_topics_skipped' => $skipped,
            'revision_reviews_created' => $reviewsCreated,
        ];
    }

    private function revisionKey(?string $deck, string $title): string
    {
        return mb_strtolower(trim((string) $deck)).'|'.mb_strtolower(trim($title));
    }

    /**
     * Recreate missing Daily / Yearly tasks (TASKS_FEATURE_TRACKER.md T7).
     * Dedupe key: kind + case-insensitive title + due_date + year — the
     * same task exported twice never lands twice, and a task the user
     * already has on the server wins (it is never modified). Completion
     * state and the rollover trail are restored verbatim so a rebuilt list
     * keeps its history honest.
     *
     * @param  array<int,array<mixed,mixed>>  $tasks
     * @return array{daily_tasks_created:int, daily_tasks_skipped:int}
     */
    private function restoreDailyTasks(User $user, array $tasks): array
    {
        $existing = DailyTask::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy(fn (DailyTask $t) => $this->dailyTaskKey($t));

        $created = 0;
        $skipped = 0;

        foreach ($tasks as $task) {
            if (! is_array($task)) {
                $skipped++;
                continue;
            }
            $title = trim((string) ($task['title'] ?? ''));
            if ($title === '') {
                $skipped++;
                continue;
            }

            $candidate = new DailyTask([
                'kind' => in_array($task['kind'] ?? null, DailyTask::KINDS, true)
                    ? $task['kind']
                    : DailyTask::KIND_DAILY,
                'title' => $title,
                'due_date' => $this->parseDay($task['due_date'] ?? null),
                'year' => isset($task['year']) ? (int) $task['year'] : null,
            ]);
            $key = $this->dailyTaskKey($candidate);

            if ($existing->has($key)) {
                $skipped++;
                continue;
            }

            $status = in_array($task['status'] ?? null, DailyTask::STATUSES, true)
                ? $task['status']
                : DailyTask::STATUS_PENDING;

            $new = DailyTask::create([
                'user_id' => $user->id,
                'kind' => $candidate->kind,
                'title' => mb_substr($title, 0, 500),
                'description' => is_string($task['description'] ?? null) && trim($task['description']) !== ''
                    ? $task['description']
                    : null,
                'due_date' => $candidate->due_date,
                'status' => $status,
                'completed_at' => $status === DailyTask::STATUS_COMPLETED
                    ? ($this->parseDateTime($task['completed_at'] ?? null) ?? Carbon::now())
                    : null,
                'rolled_from' => $this->parseDay($task['rolled_from'] ?? null),
                'rollover_count' => min(65535, max(0, (int) ($task['rollover_count'] ?? 0))),
                'year' => $candidate->year,
                // Yearly carry-over trail (2027-01-01 fix). Older exports
                // (schema < v7) have no key — restore them as null.
                'carried_from_year' => isset($task['carried_from_year'])
                    ? min(2100, max(2000, (int) $task['carried_from_year']))
                    : null,
            ]);
            $this->preserveCreatedAt($new, $task['created_at'] ?? null);

            $existing[$key] = $new;
            $created++;
        }

        return ['daily_tasks_created' => $created, 'daily_tasks_skipped' => $skipped];
    }

    /**
     * Dedupe key for tasks: kind + title + due date + year. Titles are
     * encrypted at rest, so this runs on the decrypted model attributes.
     */
    private function dailyTaskKey(DailyTask $task): string
    {
        return $task->kind
            .'|'.mb_strtolower(trim((string) $task->title))
            .'|'.optional($task->due_date)->toDateString()
            .'|'.(string) ($task->year ?? '');
    }

    /**
     * Fill profile settings from the backup, but only while the account
     * still sits at its defaults — anything the user customised after the
     * backup was taken is left alone.
     *
     * @return array{profile_updated:list<string>}
     */
    private function restoreProfile(User $user, array $profile): array
    {
        if ($profile === []) {
            return ['profile_updated' => []];
        }

        $updates = [];

        // Timezone — only while still at the default (UTC) and the file's
        // value is a real timezone identifier.
        $tz = (string) ($profile['timezone'] ?? '');
        if ($tz !== '' && in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $current = $user->timezone ?: 'UTC';
            if ($current === self::PROFILE_DEFAULTS['timezone']) {
                $updates['timezone'] = $tz;
            }
        }

        // Wake / end-of-day times — only while still at schema defaults.
        foreach (['wake_up_time', 'end_of_day_time'] as $field) {
            $value = $this->normaliseClock((string) ($profile[$field] ?? ''));
            if ($value === null) {
                continue;
            }
            $current = $this->normaliseClock((string) ($user->{$field} ?? ''));
            if ($current === null || $current === self::PROFILE_DEFAULTS[$field]) {
                $updates[$field] = $value;
            }
        }

        // Gap threshold — only while still at the schema default.
        $gap = $profile['gap_threshold_minutes'] ?? null;
        if (is_numeric($gap) && (int) $gap > 0) {
            $currentGap = $user->gap_threshold_minutes !== null
                ? (int) $user->gap_threshold_minutes
                : self::PROFILE_DEFAULTS['gap_threshold_minutes'];
            if ($currentGap === self::PROFILE_DEFAULTS['gap_threshold_minutes']) {
                $updates['gap_threshold_minutes'] = (int) $gap;
            }
        }

        if ($updates !== []) {
            $user->forceFill($updates)->save();
        }

        return ['profile_updated' => array_keys($updates)];
    }

    private function goalKey(string $title, ?string $startDate): string
    {
        return strtolower(trim($title)).'|'.($startDate ?? '');
    }

    private function parseDateTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function parseDay(mixed $value): ?string
    {
        return $this->parseDateTime($value)?->toDateString();
    }

    /** '22:00', '22:00:00' → '22:00'; anything else → null. */
    private function normaliseClock(string $value): ?string
    {
        $value = substr(trim($value), 0, 5);

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : null;
    }

    private function preserveCreatedAt(Goal|ActivityLabel|GoalLog|RevisionTopic|DailyTask $model, mixed $createdAt): void
    {
        $parsed = $this->parseDateTime($createdAt);
        if ($parsed !== null) {
            $model->forceFill(['created_at' => $parsed])->saveQuietly();
        }
    }
}