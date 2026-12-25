# Tasks Feature Tracker (Daily To-Dos · Yearly Goals · Encryption · Backup · Mobile Time Fix)

> **Purpose of this file:** track every requested point so nothing gets
> reworked or forgotten. Each point has an ID (T1–T9), a status, and the
> exact files that implement it. Update the `Status` column when work
> happens; never start a point that is already `DONE` without reading its
> notes first.

_Last updated: 24-Dec-2026._

## Enhanced requirements (the original ask, clarified)

| ID | Requirement (as asked) | Enhanced / clarified interpretation |
|----|------------------------|--------------------------------------|
| T1 | "Daily things/tasks to do" | A dedicated Tasks page (`/tasks`) with a daily to-do list: title, optional details, optional due date (defaults to today). Add / complete / reopen / delete. |
| T2 | "if on that day it was not completed then roll over to next day (with rolled over from x date)" | Idempotent rollover sweep on every Tasks-page load: pending daily tasks with `due_date` in the past get `due_date` moved to today, `rolled_from` pinned to the **first** missed day (badge: "↻ Rolled over from Mar 3, 2026"), `rollover_count` incremented per miss. Completed/future tasks never roll. |
| T3 | "if user make it complete as for discription" | Completing stamps `completed_at` (user's timezone "today"); idempotent (double-tap keeps original timestamp); Reopen returns the task to pending and clears `completed_at`. |
| T4 | "created 2 tasks and completed same day → display them along same day; if user tomorrow checked today's logs" | (a) Tasks page groups completed daily tasks **by completion day**. (b) The history day report (`/history/day/{date}`) gains a "Tasks completed this day" section — reviewing any day's logs shows everything finished that day, including rollover badges. |
| T5 | "yearly things to do — user will list 10 things to do in the year and its necessary things" | **REVISED 24-Dec-2026 (see A10): UNCAPPED.** Yearly list per calendar year — the user lists **as many necessary things as they want** and works through / completes them. Optional target date, "past target" warning, progress bar "x/total done" (total = whatever the user listed). |
| T6 | "created the design accordingly" | Matches the app's design language: `chrono-panel` cards, slate/orange/cyan palette, `font-display` uppercase headers, stat tiles in the page header, nav + footer links. |
| T7 | "make everything encrypted as daily logs and add them in backup mail file" | `title`/`description` use Laravel's `encrypted` cast — identical protection to `TimeBlock.reason` (daily logs). Backup schema bumped **v5 → v6** with a `daily_tasks` section (whole list exported regardless of block range, like the revision ladder); restore dedupes on kind+title+due_date+year, live data wins, pre-v6 files unaffected. Restore toast mentions restored tasks. |
| T8 | "phone view … time inputs only show numbers, no ':'" | Root cause: `inputmode="numeric"` keyboards have neither `:` nor A/M/P letters, and `time12.js` required a colon separator. Fix (3 parts): (1) removed `inputmode="numeric"` from all 9 time inputs so phones show the full keyboard; (2) parser now accepts digits-only times ("930pm" → 9:30 PM, "9pm" → 9:00 PM); (3) auto-colon insertion while typing pure digits ("930" → "9:30"). |
| T9 | "add the enhanced points into a file and keep tracking" | This file. |

## Status board

| ID | Point | Status | Implemented in |
|----|-------|--------|----------------|
| T1 | Daily to-dos | ✅ DONE | migration `2026_12_24_000001_create_daily_tasks_table.php`, `app/Models/DailyTask.php`, `app/Services/TaskService.php`, `app/Http/Controllers/TaskController.php`, `routes/web.php` (`/tasks`), `resources/views/tasks/index.blade.php` |
| T2 | Rollover + "from X date" badge | ✅ DONE | `TaskService::applyRolloverPolicy()`, badge in `tasks/index.blade.php` + `history/day.blade.php` |
| T3 | Complete / reopen semantics | ✅ DONE | `TaskService::complete()/reopen()`, `TaskController::complete()/reopen()` |
| T4 | Same-day grouping + history logs | ✅ DONE | `TaskController::index()` (`$completedByDay`), `HistoryController::day()` (`completedTasks`), `history/day.blade.php` section |
| T5 | Yearly list, **uncapped** (revised — was cap 10) | ✅ DONE | `TaskService::createYearly()`, yearly column in `tasks/index.blade.php` (progress = done ÷ listed total) |
| T6 | Design | ✅ DONE | `tasks/index.blade.php`, nav/footer links in `layouts/app.blade.php` |
| T7 | Encryption + backup mail | ✅ DONE | `encrypted` casts on `DailyTask`, `DataExportService` (schema v6), `BackupRestoreService::restoreDailyTasks()`, `BackupController::restoreToast()` |
| T8 | Mobile time keyboard | ⚠️ DONE (code) — **needs `npm run build`** | `resources/js/time12.js` (digits-only parse + auto-colon), removed `inputmode="numeric"` in `dashboard.blade.php` (×5), `auth/register.blade.php` (×2), `settings.blade.php` (×2) |
| T9 | Tracker file | ✅ DONE | this file |
## Key design decisions (read before touching any of this)

1. **One table, two kinds.** `daily_tasks.kind` ∈ {daily, yearly}. Yearly
   rows use `year` (+ optional `due_date` as target). Separate tables would
   duplicate the controller/service/backup plumbing for zero benefit.
2. **`rolled_from` keeps the FIRST missed date**, `rollover_count` counts
   misses. Never overwrite `rolled_from` once set — the badge must always
   tell the original story.
3. **Rollover sweep is pull-based and idempotent** (runs on Tasks-page
   load, like the revision missed-review policies). No scheduler/cron
   needed; safe to run repeatedly.
4. **Encrypted columns are `text`, not `string`** — ciphertext is longer
   than plaintext. Dedupe/restore keys are computed on decrypted values in
   PHP, never in SQL.
5. **Backup schema is v6.** `daily_tasks` is optional on restore
   (`$payload['daily_tasks'] ?? []`) so pre-v6 files still import.
   `DataExportService::SCHEMA_VERSION` must stay in sync with anything
   that reads it.
6. **Yearly lists are UNCAPPED** (revised 24-Dec-2026, A10 — the old
   10-item cap and `DailyTask::YEARLY_LIMIT` are gone for good). Do not
   re-add a cap; progress is computed as completed ÷ listed-total in
   `tasks/index.blade.php`.
7. **Time inputs:** never re-add `inputmode="numeric"` to `data-time12`
   inputs. Phones need `:` and AM/PM letters. The digits-only fallback in
   `time12.js` exists so numeric-style typing still works.

## Verification status

- [x] Code-level review (PHP runtime is NOT installed on this PC — per
      project rule, no `php artisan test` / `php -l` here).
- [ ] **Run on a PHP machine:** `php artisan migrate && php artisan test --filter=TaskFeatureTest`
      (`tests/Feature/TaskFeatureTest.php` covers T1–T5, T7 + tenant isolation).
- [ ] **Run where Node exists:** `npm run build` (T8's `time12.js` changes
      only reach phones after the Vite bundle is rebuilt and committed).
- [ ] Manual smoke: /tasks add → complete → next-day rollover badge →
      history day section → backup email contains `daily_tasks`.

## Code audit log (24-Dec-2026, post-feature full-codebase review)

Static audit performed after the feature commit (no PHP/Node runtime on
this PC, so: cross-reference scripts + manual review). Findings & fixes:

| # | Finding | Severity | Resolution |
|---|---------|----------|------------|
| A1 | Yearly-cap error used the shared `title` key → the "list is full" message rendered under BOTH the daily and yearly forms (same POST endpoint, two forms) | Low (UX) | **FIXED**: error now uses a dedicated `yearly_title` key (`TaskService::createYearly`), yearly form renders `@error('yearly_title')`, test asserts the new key |
| A2 | `route('user-password.update')` in `profile/index.blade.php` looked undefined | False alarm | No fix needed: Fortify `Features::updatePasswords()` (enabled in `config/fortify.php`) registers that exact route name |
| A3 | `admin.*` route names "missing" from views | False alarm | Defined via the `->name('admin.')` route-group prefix in `routes/web.php` |
| A4 | `route('token')` in reset-password view "missing" | False alarm | It's `$request->route('token')` — a route PARAMETER, not a route name |
| A5 | Routes ↔ controller methods, service `use` refs, `@include` targets, view files | — | All verified OK by cross-reference script |
| A6 | Revision-ladder merge state on this branch (base = origin/main #70) | — | Verified intact: comparator fix, `sortDueTopics` wiring, `whereDate` test fixes all present |
| A7 | Admin day view vs new `history.day` `$completedTasks` variable | — | No coupling: `admin/users/day.blade.php` extends `layouts.admin`, not `history.day` |
| A8 | Backup mail pipeline with the new `daily_tasks` section | — | `UserDataBackupMail` uses `build()`/`toJson()` generically — new section flows through automatically; `DataExportLog` only tracks blocks/goals counts, unaffected |
| A9 | `time12.js` digits-only parser edge cases | — | Verified: "0090pm"→null, "1230am"→12:30 AM, "9pm"→9:00 PM, "930pm"→9:30 PM |
| A11 | CI run (GitHub Actions) after the tasks feature: 5 failures | Mixed | **ALL FIXED**: (1) `ActivityLabelTest` hardcoded schema 5 → now asserts `DataExportService::SCHEMA_VERSION`; (2) `BackupRulesExportTest` source check `SCHEMA_VERSION = 5` → version-agnostic `toContain('public const SCHEMA_VERSION')`; (3) **real pre-existing bug**: `HistoryController::day()` passed a mutable `Illuminate\Support\Carbon` (`created_at?->copy()`) to `SleepScheduleService::overlapSeconds()` (demands `CarbonImmutable`) → 500 on today's page for signup-day users; fixed with `CarbonImmutable::instance(...)`; (4) backup test created a second user with a duplicate email (UNIQUE index) → deletes the original first — **follow-up fix**: `User` uses SoftDeletes, so plain `delete()` kept the row (and email) around; the test now uses `forceDelete()`; (5) tenant-isolation test used the helper's default title which equals the add-form **placeholder** text → false `assertDontSee` failure; now uses a unique canary title |
| A12 | CI (Pest) follow-up: `preserveCreatedAt()` union type rejected `DailyTask` — TypeError during backup restore | Test/service bug | **FIXED**: added `DailyTask` to the `preserveCreatedAt()` union type hint in `BackupRestoreService` (the method was written before tasks existed; the restore path calls it for every restorable entity) |
| A10 | **Requirement revision (user, 24-Dec-2026): yearly list must NOT be capped at 10** — "i will list as many as i want and i will look them than work on them/complete them accordingly" | Requirement change | **DONE**: removed `DailyTask::YEARLY_LIMIT`, the cap check in `TaskService::createYearly()` (and the now-dead `yearlyCount()` helper + `ValidationException` import + `yearly_title` error key from A1), controller no longer passes `yearlyLimit`/`yearlyDone`; view computes progress from listed total ("x/total done", progress bar = done ÷ total); tests: cap test replaced by `test_yearly_list_accepts_as_many_items_as_the_user_wants` (15 items all accepted), progress test asserts "0/1 done" |

## Candidates for later (NOT committed — do not build without asking)

- Dashboard card showing today's open/rolled tasks.
- Task → time-block linking (log time against a task).
- Weekly view of rolled-over tasks.