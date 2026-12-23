# Prediction Algorithm — Fix Tracker

> **Purpose:** single source of truth for the dashboard-prediction repair.
> Read this BEFORE touching `dashboard.blade.php`'s "Prediction-table module"
> (search for `Prediction-table module`) or `tests/Feature/DashboardPredictionTest.php`
> so fixes are not accidentally reverted or re-litigated.

- **Date:** 2026-12-21
- **Status:** IMPLEMENTED (pending CI + manual browser verification)
- **Scope:** dashboard **Predictions** table only. `GoalProbabilityService`
  (goal probability) was audited and is NOT part of this fix — it is a
  correct sigmoid-based model (see "Not broken" below).

---

## 1. Symptom (user report)

> "The prediction algorithm … was not working properly or accurately, it's
> just showing what we enter."

The prediction table either echoed the user's recently entered blocks or
produced arbitrary picks that did not reflect the user's real routine.

## 2. Diagnosis (root causes, with evidence)

All evidence is in `resources/views/dashboard.blade.php`, "Prediction-table
module" (approx. lines 4140–5320).

### RC-1 — Activity identity was the raw free-text reason (PRIMARY)
- `activityKey(b.label)` keyed every activity by the **entire lowercased
  reason string**. Users write different text daily ("CEH module 5" vs
  "CEH module 6" vs "studying CEH" vs "gym session" vs "gym"), so the
  vocabulary fragmented into near-duplicates.
- Consequence: Markov transitions, time-bucket, dow and freq counts were
  diluted across near-duplicate keys; Laplace smoothing (ALPHA=0.5) then
  made every candidate score ≈ uniform. Top picks became arbitrary, with
  the residual freq/recency bias favoring the **most recently entered**
  activities — i.e. the table looked like a shuffled echo of recent input.
- The app already stores a **stable identity** on blocks —
  `customLabelName` (user-assigned activity label) — and it survives the
  server round-trip (`TimeBlockSyncService::serializeBlock` emits
  `customLabelId` + `customLabelName`; asserted by
  `tests/Feature/TimeBlockSyncTest.php`). **The predictor was ignoring it.**

### RC-2 — `freq` was mis-normalized (double-counted recency)
- `state.freq[k]` accumulates **decay-weighted** counts (weights ≤ 1,
  shrinking with age), but the denominator was `state.totalBlocks` — a
  **raw integer count**. As history aged, every freq value shrank toward 0
  while recently-seen activities kept relatively higher weights, so the
  global-frequency term silently amplified recency beyond its intended
  0.05 share.

### RC-3 — Feedback/dismiss/chaining could miss the model's keys
- 👍/👎 feedback stored only the **display label**; the ranking lookup
  re-derived a key from that label. Any divergence between display label
  and model key (which RC-1's canonical identity introduces) would make
  feedback silently ineffective.
- Logged rows chained Markov off `activityKey(realLabel)` (raw) while the
  model keyed canonical identities → the chain could step off-vocabulary.

### RC-4 — Stale-doc drift (minor)
- Header comment claimed weights `0.25*timeOfDay + 0.10*recency`; code used
  `0.30*time + 0.05*recency`. Comment now matches code (code weights are
  the intentional tuning — do not "fix" them back).

### RC-5 — Cache hash ignored the label name (minor)
- `hashBlocks` hashed `id|date|start|end|label|category|status` — attaching
  an activity label to an existing block did not change the hash, so the
  model would not rebuild until the next page load.

## 3. Fixes applied (change log)

### `resources/views/dashboard.blade.php` — Prediction-table module
1. **New identity helpers** (after `activityKey`):
   - `REASON_MODIFIER_TOKENS` — pure session qualifiers (`session`, `time`,
     `today`, `morning`, `evening`, `night`, `hours`, `hour`, `minutes`,
     `mins`, …). Never activity words.
   - `canonicalReason(label)` — lowercases, collapses whitespace, drops
     modifier tokens; falls back to the raw text if nothing survives
     (so "study" alone is never erased).
   - `activityKeyOf(block)` — **canonical identity**: `customLabelName`
     when present, else `canonicalReason(label)`. This is the single
     identity function for the whole module.
2. **`buildModel`** keys on `activityKeyOf(b)`; `labelDisplay[k]` prefers
   the label name; blocks with a label but empty reason now train the
   model (first filter relaxed from requiring `b.label`).
3. **`state.totalWeight`** accumulates Σ decay weights; `rankCandidates`
   computes `freqTotal = totalWeight` (with a safe fallback to
   `max(1, totalBlocks)` for pre-fix cached state) and
   `freq = freq[k] / freqTotal` → a proper 0..1 share distribution.
4. **Logged rows** use `activityKeyOf(logged)` for both the row key and
   the Markov chain anchor (`prevKey`), so chaining/feedback/dismiss all
   speak the model's canonical language. Display still shows the user's
   real reason text with the "Logged" chip (unchanged UX).
5. **Feedback entries** now carry `canonicalKey` (new field); the ranking
   lookup prefers `e.key` and falls back to `activityKey(predicted.label)`
   for older stored entries. All three `recordFeedback` call sites pass
   `canonicalKey: slot.predicted?.key || slot.key || null`.
6. **`hashBlocks`** includes `customLabelName` so label edits rebuild the
   model immediately.
7. **Header comment** weights corrected to match code (0.35/0.30/0.15/0.15/0.05).

### `tests/Feature/DashboardPredictionTest.php`
- Existing source-anchor assertions kept (all still true).
- Added three tests pinning the new behavior: identity helpers, freq
  normalization (incl. `not->toContain` on the old broken denominator),
  and feedback canonical-key wiring.

### Server side
- **No change required.** `TimeBlockSyncService::serializeBlock` already
  emits `customLabelId`/`customLabelName`; hydration merges them into
  `chrono.timeBlocks.v1` before the predictor initializes (verified —
  layout hydration runs before page scripts, and the predictor forces a
  model rebuild on every page load).

## 4. Explicitly NOT broken (do not "fix" these)

- **`GoalProbabilityService`** — correct sigmoid model over
  consistency/recent-activity/pace/time-buffer with extension penalty.
  The user-facing complaint maps to the dashboard Predictions table, not
  goal probability.
- **Hydration / model freshness** — localStorage holds the full server
  history before the predictor initializes; the predictor deliberately
  drops the cached hash on load and rebuilds. No race exists.
- **"Logged" rows showing entered data** — intentional reality-check
  design (the table anchors predictions against what actually happened;
  a "Logged" chip distinguishes them from predictions).
- **Scoring weights 0.35/0.30/0.15/0.15/0.05** — intentional; only the
  stale comment was wrong.
- **Schedule diversity / repeat / dismiss penalties** — intentional
  anti-collapse mechanisms; untouched.

## 5. Verification

- [x] Manual hunk-by-hunk review of every edit (no Node/PHP on this machine —
      `node --check` unavailable locally; predictor script block extracted and
      confirmed pure JS, lines 4159–5373, zero Blade directives inside).
- [x] Grep-verified: only the three intended `activityKey(` uses remain
      (two inside `activityKeyOf`, one legacy feedback fallback); no stale
      `activityKey(b.label)` / `activityKey(realLabel)` model keys.
- [x] Existing `DashboardPredictionTest` anchors re-verified present
      (`block${slots.length === 1 ?` @4923, `const predictedMinutes = pick` @4744).
- [ ] CI: `php artisan test` (DashboardPredictionTest + full suite) — runs on
      push to `main` / PR.
- [ ] Manual browser check (needs a logged-in browser):
  1. Log ≥2 days with a stable routine (some blocks with an activity
     label, some without).
  2. Predictions for future slots should now repeat the routine's
     activities at the routine's usual times — **not** mirror the most
     recent entries.
  3. 👎 a prediction → next render demotes it for that slotKey; 👍 boosts.
  4. × dismiss → activity demoted ~6h.
  5. "Use" → form prefilled; saving the block chains the next prediction
     off the real activity.

## 6. Rework-avoidance notes

- Identity must ALWAYS go through `activityKeyOf` — never call
  `activityKey(b.label)` directly for model keys (only the
  `buildFeedbackIndex` legacy fallback uses `activityKey` on a stored
  display label).
- If you add a new per-block signal to `buildModel`, decay-weight it and
  add it to `totalWeight` if it feeds `freq`.
- Feedback entries must keep writing `canonicalKey`; removing it breaks
  the 👍/👎 learning loop for canonical identities.
- `DashboardPredictionTest` asserts exact source strings (existing
  pattern, flagged as brittle in `bugs.md` P3 #2). If you rename
  `freqTotal`/`activityKeyOf`, update the test anchors in the same commit.
- Do not re-add `e()` inside Blade `{{ }}` (double-escape) — see the
  `add-to-revision.blade.php` fix for the pattern.