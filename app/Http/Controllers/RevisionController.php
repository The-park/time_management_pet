<?php

namespace App\Http\Controllers;

use App\Models\RevisionTopic;
use App\Services\RevisionSchedulerService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Revision Ladder endpoints (repetitive-feature.md §4.0 capture-first UX).
 *
 * There is no manual topic-creation page: topics are captured from logged
 * time blocks via `capture`. `index` is a light deck browser that also runs
 * the daily missed-review policies and the due-today queue with cap-based
 * deferral. Reviews happen inline (dashboard card / this page) via `review`.
 */
class RevisionController extends Controller
{
    public function __construct(private RevisionSchedulerService $scheduler)
    {
    }

    /**
     * Deck browser + today's due queue. Runs the idempotent policy sweep
     * first so overdue badges and downgrades are fresh, then partitions the
     * due list by the daily cap. Overflow is persisted as deferred-to-
     * tomorrow (spec §4.4) so nothing silently disappears.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $today = $this->scheduler->today($user);
        $this->scheduler->applyMissedReviewPolicies($user, $today);

        // Sort first (spec §4.4): most overdue leads the queue, so the
        // overflow that gets deferred is always the least overdue.
        $due = $this->scheduler->sortDueTopics($this->dueCollection($user, $today));
        [$queue, $deferred] = $this->scheduler->partitionByCap($due, $this->cap());

        foreach ($deferred as $topic) {
            $topic->next_due_date = $today->addDay()->toDateString();
            $topic->overdue_days = 0;
            $topic->save();
        }

        $decks = RevisionTopic::query()
            ->whereNotNull('deck')
            ->distinct()
            ->orderBy('deck')
            ->pluck('deck');

        $topics = RevisionTopic::query()
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'needs_relearn' THEN 1 WHEN 'paused' THEN 2 ELSE 3 END")
            ->orderBy('deck')
            ->orderBy('title')
            ->get();

        return view('revisions.index', [
            'decks' => $decks,
            'topics' => $topics,
            'queue' => $queue,
            'deferredCount' => $deferred->count(),
            'today' => $today,
            'dailyCap' => $this->cap(),
        ]);
    }

    /**
     * File a logged time block into a deck (spec §4.0). Accepts JSON (fetch
     * from the dashboard/history widgets) or a normal form post. Responds
     * with the Undo URL so the UI can offer the misclick safety net.
     */
    public function capture(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'time_block_key' => ['required', 'string', 'max:190'],
            'deck' => ['required', 'string', 'max:120'],
            'schedule' => ['nullable', 'string', 'max:60'],
        ]);

        // Schedule choice (spec §3 ladder presets): a preset key or a custom
        // day list. Empty → configured default; garbage → rejected.
        $scheduleInput = trim((string) ($data['schedule'] ?? ''));
        $ladder = $scheduleInput === '' ? null : $this->scheduler->parseScheduleInput($scheduleInput);

        if ($scheduleInput !== '' && $ladder === null) {
            $presets = implode(', ', array_keys($this->scheduler->presets()));

            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => "Unknown schedule — use a preset ({$presets}) or day numbers like 3, 7, 30, 90.",
                ], 422);
            }

            return back()->with('toast', 'Unknown schedule — use a preset or numbers like 3, 7, 30, 90.');
        }

        $deck = trim($data['deck']);
        $block = $this->scheduler->resolveBlock($user, $data['time_block_key']);

        if (! $block) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => "That time block isn't on the server yet — let it sync and try again.",
                ], 422);
            }

            return back()->with('toast', "Couldn't find that time block — it may not be synced yet.");
        }

        $title = $this->scheduler->titleFromBlock($block);

        // Dedupe (spec §4.0): same deck + same title = already captured.
        $existing = $this->scheduler->findDuplicate($user, $deck, $title);
        if ($existing) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => true,
                    'already' => true,
                    'message' => "Already in {$deck}.",
                ]);
            }

            return back()->with('toast', "Already in {$deck}.");
        }

        $topic = $this->scheduler->capture($user, $block, $deck, $ladder);
        $firstInterval = $this->scheduler->normalizeLadder($topic->ladder)[0];
        $message = "Added '{$topic->title}' to {$deck} — first review in {$firstInterval} days.";

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'already' => false,
                'message' => $message,
                'undo_url' => route('revisions.undo', $topic),
            ]);
        }

        return back()->with('toast', $message);
    }

    /** Topic detail: recall UI, schedule state, full review history. */
    public function show(Request $request, RevisionTopic $revisionTopic)
    {
        $user = $request->user();
        $today = $this->scheduler->today($user);
        $this->scheduler->applyMissedReviewPolicies($user, $today);
        $revisionTopic->refresh();

        return view('revisions.show', [
            'topic' => $revisionTopic,
            'today' => $today,
            'reviews' => $revisionTopic->reviews()->get(),
        ]);
    }

    /**
     * Record a review rating (spec §4.1). The topic is route-model-bound
     * through the BelongsToUser scope, so other tenants' topics 404 before
     * this action ever runs.
     */
    public function review(Request $request, RevisionTopic $revisionTopic)
    {
        $data = $request->validate([
            'rating' => ['required', Rule::in(RevisionSchedulerService::RATINGS)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $today = $this->scheduler->today($request->user());
        $wasGraduating = $this->scheduler->computeNextSchedule(
            is_array($revisionTopic->ladder) ? $revisionTopic->ladder : [],
            (int) $revisionTopic->step_index,
            (int) $revisionTopic->fuzzy_streak,
            $data['rating'],
            $today,
        )['status'] === RevisionTopic::STATUS_GRADUATED;

        $this->scheduler->applyReview(
            $revisionTopic,
            $data['rating'],
            $today,
            $data['note'] ?? null,
        );

        $title = $revisionTopic->title;
        $ladder = $this->scheduler->normalizeLadder($revisionTopic->ladder);

        if ($wasGraduating) {
            $message = "'{$title}' graduated — final review complete. Nice work.";
        } elseif ($data['rating'] === RevisionSchedulerService::RATING_GOT_IT) {
            $step = (int) $revisionTopic->step_index;
            $interval = $ladder[min($step, count($ladder) - 1)];
            $message = "Nice. '{$title}' moves to step ".($step + 1)." — next review in {$interval} days.";
        } elseif ($data['rating'] === RevisionSchedulerService::RATING_FUZZY) {
            $message = "'{$title}' comes back tomorrow — fuzzy counts, it's honest work.";
        } else {
            $message = "'{$title}' stepped back — review again in {$ladder[0]} days.";
        }

        return redirect()->route('revisions.show', $revisionTopic)
            ->with('toast', $message);
    }

    /**
     * Undo a capture (spec §4.0 misclick safety net). The route-model scope
     * guarantees the topic belongs to the acting user; reviews cascade.
     */
    public function undo(Request $request, RevisionTopic $revisionTopic)
    {
        $revisionTopic->delete();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Removed.']);
        }

        return back()->with('toast', 'Revision topic removed.');
    }

    /** "I'm busy" — push due dates forward (spec §4.3 snooze). */
    public function snooze(Request $request)
    {
        $data = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:30'],
            'deck' => ['nullable', 'string', 'max:120'],
        ]);

        $count = $this->scheduler->snooze(
            $request->user(),
            (int) $data['days'],
            $data['deck'] ?? null,
            $this->scheduler->today($request->user()),
        );

        return back()->with('toast', $count === 0
            ? 'Nothing to snooze.'
            : 'Snoozed '.Str::plural('topic', $count)." by {$data['days']} day".($data['days'] === 1 ? '' : 's').'.');
    }

    /** Pause a topic until a date (spec §4.3). */
    public function pause(Request $request, RevisionTopic $revisionTopic)
    {
        $data = $request->validate([
            'until' => ['required', 'date', 'after_or_equal:today'],
        ]);

        $this->scheduler->pause($revisionTopic, CarbonImmutable::parse($data['until']));

        return back()->with('toast', "'{$revisionTopic->title}' paused until {$data['until']}.");
    }

    public function resume(Request $request, RevisionTopic $revisionTopic)
    {
        $this->scheduler->resume($revisionTopic);

        return back()->with('toast', "'{$revisionTopic->title}' resumed — back in the queue.");
    }

    /**
     * Swap a topic's ladder (spec §3 presets + custom day counts). The step
     * is kept (clamped to the new ladder) and queueable topics are
     * rescheduled from today — the service owns the math.
     */
    public function updateLadder(Request $request, RevisionTopic $revisionTopic)
    {
        $data = $request->validate([
            'schedule' => ['required', 'string', 'max:60'],
        ]);

        $ladder = $this->scheduler->parseScheduleInput($data['schedule']);

        if ($ladder === null) {
            return back()->withInput()->with('toast',
                'Unknown schedule — use a preset or numbers like 3, 7, 30, 90.');
        }

        $this->scheduler->applyLadder(
            $revisionTopic,
            $ladder,
            $this->scheduler->today($request->user()),
        );

        return back()->with('toast',
            "Schedule set to ".implode(' → ', $ladder).' day'.(count($ladder) === 1 ? '' : 's').'.');
    }

    /** Rule 3 action: fresh start at step 0, history preserved. */
    public function relearn(Request $request, RevisionTopic $revisionTopic)
    {
        $this->scheduler->relearn($revisionTopic, $this->scheduler->today($request->user()));

        return back()->with('toast', "'{$revisionTopic->title}' reset to step 1 — fresh start, history kept.");
    }

    public function destroy(RevisionTopic $revisionTopic)
    {
        $revisionTopic->delete();

        return redirect()->route('revisions.index')
            ->with('toast', 'Revision topic deleted.');
    }

    /**
     * Queueable topics due on or before today (policy sweep must have run
     * first so overdue_days is fresh for ordering).
     */
    private function dueCollection($user, CarbonImmutable $today): Collection
    {
        return RevisionTopic::query()
            ->dueOn($today->toDateString())
            ->get();
    }

    private function cap(): int
    {
        return max(1, (int) config('revision.daily_cap', 5));
    }
}