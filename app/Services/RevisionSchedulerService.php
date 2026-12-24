<?php

namespace App\Services;

use App\Models\RevisionReview;
use App\Models\RevisionTopic;
use App\Models\TimeBlock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Revision Ladder scheduling engine (repetitive-feature.md §4).
 *
 * Pure computation (computeNextSchedule, normalizeLadder, sortDueTopics,
 * partitionByCap) is database-free and unit-testable. Stateful operations
 * (capture, applyReview, applyMissedReviewPolicies, snooze, pause, resume,
 * relearn) scope explicitly by user_id; daily policies are idempotent.
 *
 * Scheduling contract (spec §4):
 *  - got_it → advance one step; past the final step → graduated.
 *  - fuzzy  → repeat the same step tomorrow; two in a row → one step back.
 *  - forgot → one step back (floor 0); retry after ladder[0] days.
 *  - missed day   → carry forward, never delete (Rule 1).
 *  - missed week+ → auto-downgrade past half the interval, min 7 days (Rule 2).
 *  - missed month+→ flag needs_relearn; user decides (Rule 3).
 */
class RevisionSchedulerService
{
    public const RATING_GOT_IT = RevisionReview::RATING_GOT_IT;
    public const RATING_FUZZY = RevisionReview::RATING_FUZZY;
    public const RATING_FORGOT = RevisionReview::RATING_FORGOT;

    /** User-facing ratings only (system ratings are internal). */
    public const RATINGS = [
        self::RATING_GOT_IT,
        self::RATING_FUZZY,
        self::RATING_FORGOT,
    ];

    /** Rule 2: auto-downgrade needs BOTH of these overdue thresholds. */
    public const DOWNGRADE_MIN_OVERDUE_DAYS = 7;

    /** Rule 3: overdue by this many days flags the topic needs_relearn. */
    public const RELEARN_OVERDUE_DAYS = 30;

    /** Hard ceiling for snooze lengths (days). */
    public const MAX_SNOOZE_DAYS = 30;

    public function defaultLadder(): array
    {
        return $this->normalizeLadder(config('revision.default_ladder', [3, 7, 30]));
    }

    /**
     * Sanitize a ladder: positive integers, ascending, deduped, non-empty.
     * Falls back to the configured default when the input is unusable.
     *
     * @return list<int>
     */
    public function normalizeLadder(mixed $ladder): array
    {
        if (! is_array($ladder) || $ladder === []) {
            return $this->defaultLadder();
        }

        $clean = [];
        foreach ($ladder as $value) {
            if (! is_numeric($value)) {
                continue;
            }
            $days = (int) $value;
            if ($days < 1) {
                continue;
            }
            $clean[] = min($days, 3650);
        }

        if ($clean === []) {
            return $this->defaultLadder();
        }

        sort($clean);

        return array_values(array_unique($clean));
    }

    /**
     * Named ladder presets offered in the UI (spec §3):
     * light [1,3,7] · standard [3,7,30] · deep [3,7,30,90].
     *
     * @return array<string, list<int>>
     */
    public function presets(): array
    {
        return config('revision.presets', [
            'light' => [1, 3, 7],
            'standard' => [3, 7, 30],
            'deep' => [3, 7, 30, 90],
        ]);
    }

    /**
     * Parse a user-chosen schedule into a ladder: a preset key ('light',
     * 'standard', 'deep'), or a custom list of day counts ("3, 7, 30, 90" —
     * commas, spaces or slashes as separators). Empty/null → configured
     * default. Returns null when the input matches neither a preset nor a
     * list of positive integers, so the caller can reject it.
     *
     * @return list<int>|null
     */
    public function parseScheduleInput(?string $input): ?array
    {
        $input = trim((string) $input);
        if ($input === '') {
            return $this->defaultLadder();
        }

        $presets = $this->presets();
        if (isset($presets[$input]) && is_array($presets[$input])) {
            return $this->normalizeLadder($presets[$input]);
        }

        // Custom: digits separated by commas, spaces, or slashes only.
        if (preg_match('/^\d+(?:[,\s\/]+\d+)*$/', $input) !== 1) {
            return null;
        }

        return $this->normalizeLadder(preg_split('/[,\s\/]+/', $input) ?: []);
    }

    /**
     * Compute the next state after a rating (spec §4.1). Pure — takes the
     * current state and returns the new one; the caller persists.
     *
     * @param  list<int>  $ladder
     * @return array{step_index:int, fuzzy_streak:int, next_due_date:?string, status:string}
     */
    public function computeNextSchedule(array $ladder, int $step, int $fuzzyStreak, string $rating, CarbonImmutable $today): array
    {
        $ladder = $this->normalizeLadder($ladder);
        $step = max(0, min($step, count($ladder) - 1));
        $fuzzyStreak = max(0, $fuzzyStreak);

        if ($rating === self::RATING_GOT_IT) {
            $newStep = $step + 1;

            // Past the final rung → mastered, no further due date.
            if ($newStep >= count($ladder)) {
                return [
                    'step_index' => $newStep,
                    'fuzzy_streak' => 0,
                    'next_due_date' => null,
                    'status' => RevisionTopic::STATUS_GRADUATED,
                ];
            }

            return [
                'step_index' => $newStep,
                'fuzzy_streak' => 0,
                'next_due_date' => $today->addDays($ladder[$newStep])->toDateString(),
                'status' => RevisionTopic::STATUS_ACTIVE,
            ];
        }

        if ($rating === self::RATING_FUZZY) {
            $newStreak = $fuzzyStreak + 1;
            $newStep = $step;

            // Two consecutive Fuzzy at the same step → one step back,
            // streak resets so the next pair starts fresh.
            if ($newStreak >= 2) {
                $newStep = max(0, $step - 1);
                $newStreak = 0;
            }

            return [
                'step_index' => $newStep,
                'fuzzy_streak' => $newStreak,
                'next_due_date' => $today->addDay()->toDateString(),
                'status' => RevisionTopic::STATUS_ACTIVE,
            ];
        }

        // forgot — one step back (floor 0), retry after the ladder's first
        // interval. Spec §4.1: "next_due = today + ladder[0]".
        return [
            'step_index' => max(0, $step - 1),
            'fuzzy_streak' => 0,
            'next_due_date' => $today->addDays($ladder[0])->toDateString(),
            'status' => RevisionTopic::STATUS_ACTIVE,
        ];
    }

    /**
     * Deterministic due-today ordering (spec §4.4): most overdue first, then
     * deck (nulls last), then title, then id. Stable across renders.
     *
     * @param  Collection<int, RevisionTopic>  $topics
     * @return Collection<int, RevisionTopic>
     */
    public function sortDueTopics(Collection $topics): Collection
    {
        // sortBy()'s array form routes through sortByMany(), which invokes
        // each closure as a COMPARATOR — fn($a, $b): int — not as a value
        // retriever. Every closure must therefore spaceship-compare two
        // topics on a single key, or the sort silently becomes a no-op.
        return $topics->sortBy([
            fn (RevisionTopic $a, RevisionTopic $b) => (int) $b->overdue_days <=> (int) $a->overdue_days,
            fn (RevisionTopic $a, RevisionTopic $b) => ($a->deck === null ? "\xff" : (string) $a->deck) <=> ($b->deck === null ? "\xff" : (string) $b->deck),
            fn (RevisionTopic $a, RevisionTopic $b) => mb_strtolower((string) $a->title) <=> mb_strtolower((string) $b->title),
            fn (RevisionTopic $a, RevisionTopic $b) => (int) $a->id <=> (int) $b->id,
        ])->values();
    }

    /**
     * Split a sorted due collection into today's queue and the overflow that
     * gets deferred to tomorrow (spec §4.4 cap rule).
     *
     * @param  Collection<int, RevisionTopic>  $sorted
     * @return array{0: Collection<int, RevisionTopic>, 1: Collection<int, RevisionTopic>}
     */
    public function partitionByCap(Collection $sorted, int $cap): array
    {
        $cap = max(1, $cap);

        return [$sorted->take($cap), $sorted->slice($cap)->values()];
    }

    // ---------------------------------------------------------------------
    // Capture (spec §4.0)
    // ---------------------------------------------------------------------

    /** The user's "today" in their own timezone (matches UserCalendarService). */
    public function today(User $user): CarbonImmutable
    {
        $timezone = $user->timezone ?: config('app.timezone', 'UTC');

        return CarbonImmutable::today($timezone);
    }

    /**
     * Seed a topic title from a logged block: reason first, then the activity
     * label name, then a generic fallback. Whitespace collapsed, ≤255 chars.
     */
    public function titleFromBlock(TimeBlock $block): string
    {
        foreach ([(string) ($block->reason ?? ''), (string) ($block->custom_label_name ?? '')] as $candidate) {
            $title = trim((string) preg_replace('/\s+/', ' ', $candidate));
            if ($title !== '') {
                return mb_substr($title, 0, 255);
            }
        }

        return 'Study session';
    }

    /**
     * Resolve a time block for capture from any identifier the UI can hold:
     *  - numeric server id ("42")
     *  - snapshot id for server-only blocks ("srv_42")
     *  - client-generated id (the sync contract stores it in external_id)
     * Always scoped to the user — never resolves another tenant's block.
     */
    public function resolveBlock(User $user, string|int $key): ?TimeBlock
    {
        $key = trim((string) $key);
        if ($key === '') {
            return null;
        }

        if (ctype_digit($key)) {
            return TimeBlock::withoutGlobalScopes()
                ->where('user_id', $user->id)
                ->whereKey((int) $key)
                ->first();
        }

        if (str_starts_with($key, 'srv_') && ctype_digit(substr($key, 4))) {
            return TimeBlock::withoutGlobalScopes()
                ->where('user_id', $user->id)
                ->whereKey((int) substr($key, 4))
                ->first();
        }

        return TimeBlock::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('external_id', mb_substr($key, 0, 190))
            ->first();
    }

    /**
     * Dedupe guard (spec §4.0): an existing queueable topic with the same
     * deck + case-insensitive title means "already captured".
     */
    public function findDuplicate(User $user, string $deck, string $title): ?RevisionTopic
    {
        $needle = mb_strtolower(trim($title));
        if ($needle === '') {
            return null;
        }

        return RevisionTopic::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereIn('status', RevisionTopic::QUEUEABLE_STATUSES)
            ->where('deck', $deck)
            ->whereRaw('LOWER(title) = ?', [$needle])
            ->first();
    }

    /**
     * File a logged block into a deck. First review is due ladder[0] days
     * out (Standard: +3 days).
     *
     * @param  list<int>|null  $ladder  null → configured default
     */
    public function capture(User $user, TimeBlock $block, string $deck, ?array $ladder = null): RevisionTopic
    {
        $ladder = $this->normalizeLadder($ladder);
        $today = $this->today($user);

        return RevisionTopic::create([
            'user_id' => $user->id,
            'deck' => mb_substr(trim($deck), 0, 120),
            'title' => $this->titleFromBlock($block),
            'source_time_block_id' => $block->id,
            'ladder' => $ladder,
            'step_index' => 0,
            'fuzzy_streak' => 0,
            'next_due_date' => $today->addDays($ladder[0])->toDateString(),
            'overdue_days' => 0,
            'status' => RevisionTopic::STATUS_ACTIVE,
        ]);
    }

    /**
     * Replace a topic's ladder (spec §3 per-topic ladders). The topic keeps
     * its ladder position, clamped to the new ladder's length. Queueable
     * topics are rescheduled from today using the interval of their (clamped)
     * step so the new schedule is always coherent; graduated/paused topics
     * only get the new ladder stored — their due dates are owned by the
     * graduate/resume flows.
     *
     * @param  list<int>  $ladder
     */
    public function applyLadder(RevisionTopic $topic, array $ladder, CarbonImmutable $today): void
    {
        $ladder = $this->normalizeLadder($ladder);
        $step = max(0, min((int) $topic->step_index, count($ladder) - 1));

        $topic->ladder = $ladder;
        $topic->step_index = $step;

        if (in_array($topic->status, RevisionTopic::QUEUEABLE_STATUSES, true)) {
            $topic->next_due_date = $today->addDays($ladder[$step])->toDateString();
            $topic->overdue_days = 0;
        }

        $topic->save();
    }

    // ---------------------------------------------------------------------
    // Reviews (spec §4.1)
    // ---------------------------------------------------------------------

    /**
     * Apply a user rating: recompute the schedule, persist the topic, and
     * append the immutable audit row. Returns the created review.
     */
    public function applyReview(RevisionTopic $topic, string $rating, CarbonImmutable $today, ?string $note = null): RevisionReview
    {
        $fromStep = (int) $topic->step_index;
        $next = $this->computeNextSchedule(
            is_array($topic->ladder) ? $topic->ladder : [],
            $fromStep,
            (int) $topic->fuzzy_streak,
            $rating,
            $today,
        );

        $graduated = $next['status'] === RevisionTopic::STATUS_GRADUATED;

        $topic->step_index = $next['step_index'];
        $topic->fuzzy_streak = $next['fuzzy_streak'];
        $topic->next_due_date = $next['next_due_date'];
        // A rating on a needs_relearn topic means the user re-engaged with
        // it — back to active unless it just graduated.
        $topic->status = $graduated ? RevisionTopic::STATUS_GRADUATED : RevisionTopic::STATUS_ACTIVE;
        $topic->overdue_days = 0;
        $topic->last_reviewed_at = $today;
        if ($graduated) {
            $topic->graduated_at = $today;
        }
        $topic->save();

        return RevisionReview::create([
            'revision_topic_id' => $topic->id,
            'user_id' => $topic->user_id,
            'reviewed_at' => $today,
            'rating' => $rating,
            'from_step' => $fromStep,
            'to_step' => $next['step_index'],
            'next_due' => $next['next_due_date'],
            'note' => ($note !== null && trim($note) !== '') ? mb_substr(trim($note), 0, 2000) : null,
        ]);
    }

    // ---------------------------------------------------------------------
    // Missed-review policies (spec §4.2) — idempotent daily sweep
    // ---------------------------------------------------------------------

    /**
     * Run carry-forward / gentle-downgrade / relearn-flag rules over the
     * user's queueable topics. Safe to call on every dashboard visit:
     * after a downgrade the overdue cache resets to 0, so re-running the
     * same day is a no-op. Returns the number of topics whose state changed.
     */
    public function applyMissedReviewPolicies(User $user, CarbonImmutable $today): int
    {
        $changed = 0;

        $topics = RevisionTopic::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereIn('status', RevisionTopic::QUEUEABLE_STATUSES)
            ->whereNotNull('next_due_date')
            ->get();

        foreach ($topics as $topic) {
            /** @var RevisionTopic $topic */
            $due = CarbonImmutable::parse($topic->next_due_date);
            $overdue = $this->daysBetween($due, $today);

            // Not overdue: badge cleared, nothing else touched.
            if ($overdue <= 0) {
                if ((int) $topic->overdue_days !== 0) {
                    $topic->overdue_days = 0;
                    $topic->save();
                }
                continue;
            }

            // Already flagged for re-learn: keep the badge fresh, wait for
            // the user's decision (Rule 3 is never automatic).
            if ($topic->status === RevisionTopic::STATUS_NEEDS_RELEARN) {
                if ((int) $topic->overdue_days !== $overdue) {
                    $topic->overdue_days = $overdue;
                    $topic->save();
                }
                continue;
            }

            // Rule 3 — month+ missed: flag, do not reset.
            if ($overdue >= self::RELEARN_OVERDUE_DAYS) {
                $topic->status = RevisionTopic::STATUS_NEEDS_RELEARN;
                $topic->overdue_days = $overdue;
                $topic->save();
                $changed++;
                continue;
            }

            // Rule 2 — week+ missed AND past half the current interval:
            // one step back, due again today, logged as a system review.
            $ladder = $this->normalizeLadder(is_array($topic->ladder) ? $topic->ladder : []);
            $interval = $ladder[min((int) $topic->step_index, count($ladder) - 1)];

            if ($overdue >= self::DOWNGRADE_MIN_OVERDUE_DAYS
                && $overdue * 2 > $interval
                && (int) $topic->step_index > 0) {
                $fromStep = (int) $topic->step_index;
                $toStep = $fromStep - 1;

                $topic->step_index = $toStep;
                $topic->fuzzy_streak = 0;
                $topic->next_due_date = $today->toDateString();
                $topic->overdue_days = 0;
                $topic->save();

                RevisionReview::create([
                    'revision_topic_id' => $topic->id,
                    'user_id' => $topic->user_id,
                    'reviewed_at' => $today,
                    'rating' => RevisionReview::RATING_SYSTEM_DOWNGRADE,
                    'from_step' => $fromStep,
                    'to_step' => $toStep,
                    'next_due' => $topic->next_due_date,
                ]);
                $changed++;
                continue;
            }

            // Rule 1 — carry forward: stays due, badge updated, untouched.
            if ((int) $topic->overdue_days !== $overdue) {
                $topic->overdue_days = $overdue;
                $topic->save();
            }
        }

        return $changed;
    }

    // ---------------------------------------------------------------------
    // Planned breaks (spec §4.3) + re-learn action (Rule 3)
    // ---------------------------------------------------------------------

    /**
     * Push every active topic's due date by $days (1–30), optionally scoped
     * to one deck. Overdue topics are rebased from today so a snooze never
     * lands in the past. Step indices are untouched. Returns the count.
     */
    public function snooze(User $user, int $days, ?string $deck, CarbonImmutable $today): int
    {
        $days = max(1, min(self::MAX_SNOOZE_DAYS, $days));

        $query = RevisionTopic::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('status', RevisionTopic::STATUS_ACTIVE)
            ->whereNotNull('next_due_date');

        if ($deck !== null && trim($deck) !== '') {
            $query->where('deck', trim($deck));
        }

        $count = 0;
        foreach ($query->get() as $topic) {
            /** @var RevisionTopic $topic */
            $due = CarbonImmutable::parse($topic->next_due_date);
            $base = $due->lt($today) ? $today : $due;
            $topic->next_due_date = $base->addDays($days)->toDateString();
            $topic->overdue_days = 0;
            $topic->save();
            $count++;
        }

        return $count;
    }

    public function pause(RevisionTopic $topic, CarbonImmutable $until): void
    {
        $topic->status = RevisionTopic::STATUS_PAUSED;
        $topic->paused_until = $until->toDateString();
        $topic->next_due_date = null;
        $topic->overdue_days = 0;
        $topic->save();
    }

    public function resume(RevisionTopic $topic): void
    {
        $until = $topic->paused_until !== null ? CarbonImmutable::parse($topic->paused_until) : null;

        $topic->status = RevisionTopic::STATUS_ACTIVE;
        $topic->paused_until = null;
        // Spec §4.3: on resume, next_due = paused_until + 1 day.
        $topic->next_due_date = ($until !== null ? $until->addDay() : $this->today($topic->user)->addDay())->toDateString();
        $topic->overdue_days = 0;
        $topic->save();
    }

    /**
     * Rule 3 action: reset to step 0 (history preserved), due tomorrow,
     * logged as a 'relearn' review row.
     */
    public function relearn(RevisionTopic $topic, CarbonImmutable $today): void
    {
        $fromStep = (int) $topic->step_index;

        $topic->step_index = 0;
        $topic->fuzzy_streak = 0;
        $topic->status = RevisionTopic::STATUS_ACTIVE;
        $topic->next_due_date = $today->addDay()->toDateString();
        $topic->overdue_days = 0;
        $topic->save();

        RevisionReview::create([
            'revision_topic_id' => $topic->id,
            'user_id' => $topic->user_id,
            'reviewed_at' => $today,
            'rating' => RevisionReview::RATING_RELEARN,
            'from_step' => $fromStep,
            'to_step' => 0,
            'next_due' => $topic->next_due_date,
        ]);
    }

    /**
     * Whole-day difference ($later − $earlier), DST-safe via timestamps.
     * Positive when $later is after $earlier.
     */
    private function daysBetween(CarbonImmutable $earlier, CarbonImmutable $later): int
    {
        return (int) round(
            ($later->startOfDay()->getTimestamp() - $earlier->startOfDay()->getTimestamp()) / 86400
        );
    }
}