# Design Improvements — Audit & Progress Tracker

> Companion to `tests/.design_improvements.md` (the audit spec). This file lists every
> required change and tracks completion status so work is never redone.
> **Update the checkboxes as tiers complete. Do not re-implement `[x]` items.**
>
> Stack: Laravel + Blade · Tailwind CSS v4 · Alpine.js · Vite · `node --test` JS tests.
> Constraint: no PHP runtime on this machine — verification is `npm run build` +
> `npm run test:js` + code-level review. Business logic / API contracts untouched.

---

## Phase 2 — Audit Summary

### Already good (do not touch)
- Centralized tokens: `--app-*` (app shell), `--landing-*` (landing) in `resources/css/app.css`.
- 60–30–10 broadly respected in shell: bg `#f5f7fa` (60) / white surfaces (30) / teal `#0f766e` accent (10).
- Global `prefers-reduced-motion` kill-switches for `.app-shell` and `.landing-shell`.
- Focus-visible rings, WCAG-AA contrast test (`tests/js/contrast-design-system.test.mjs`).
- Toast slide in/out animations; landing page already polished.
- Live password validation + gated submit (`resources/js/password-strength.js`, `time12.js`).

### Violations & gaps (to fix)
| # | Issue | Where |
|---|-------|-------|
| V1 | Decorative multi-color gradient heroes (accent overuse on non-CTA surfaces) | `tasks/index`, `rules/index`, `quotes/index` |
| V2 | Off-brand accent colors (`bg-blue-500`, `text-blue-300`) instead of brand teal | `auth/login`, `auth/register` |
| V3 | Native `confirm()` on all destructive actions (abrupt; micro-interaction 07 missing) | tasks ×2, rules row, quotes row, revisions ×2, goals/show (+ admin — out of scope) |
| V4 | No live input feedback on create forms (submit-only validation) | tasks, rules, quotes forms |
| V5 | Sub-44px tap targets (20×20 check/✕ buttons) | `tasks/index` check/delete; `quotes`/`rules` icon buttons |
| V6 | Abrupt empty states (plain text, no transition) | tasks ×2, quotes ×2, rules ×2 |
| V7 | Progress bar animates `width` (not compositor-friendly) | `tasks/index` yearly bar |
| V8 | No global 150ms hover/press feedback on buttons/links | app shell-wide |

### Documented N/A for this codebase (no re-investigation needed)
- ~~**01 Theme switching (click-origin reveal):** no dark/light toggle existed.~~ ✅ **IMPLEMENTED in pass 2 (T10–T13 below)** — full night mode with click-origin View Transitions reveal.
- **02 Progress connectors:** no multi-step wizard/stepper exists.
- **03 Skeleton loaders:** all content is server-rendered (no async fetch-then-render regions); nothing to skeletonize without changing data flow (guardrail).
- **05 Elastic overscroll:** native only — added `overscroll-behavior: contain` to scrollable panels; custom spring physics rejected (would need a JS scroll library).
- **06 Swipe actions / 08 Floating toolbars / 10 Multi-selection stacking:** require client-side list state + business-logic rewrites (guardrail: don't alter logic).
- **09 Particle feedback:** task/goal completion triggers full page reloads (form POST), so a burst is unobservable; deferred rather than fake it.

---

## Phase 3 — Change List & Status

### Priority 1 — Color & Spacing Foundation
- [x] **T1** Calm decorative heroes → clean `chrono-panel` headers: `tasks/index.blade.php`, `rules/index.blade.php`, `quotes/index.blade.php` (radial gradients + blur blobs stripped; rules "Add rule" button is now solid `--app-accent`; rules row palette coding kept — it is functional).
- [x] **T2** Auth accent alignment: `auth/login.blade.php`, `auth/register.blade.php` — `bg-blue-500`/`text-blue-300` replaced with `--app-accent` / `--app-accent-dark` tokens + white text.

### Priority 2 — Immediate Input & Hover Feedback
- [x] **T3** New `resources/js/form-feedback.js`: opt-in `<form data-live-validate>` → soft success tint (`.field-ok`) on required fields while typing + live char counters (`.char-counter`, warms near limit). Never blocks submit, never shows errors. Imported in `resources/js/app.js`. Applied to: tasks daily form, tasks yearly form, rules store form, quotes store form, register form. (Password fields skipped — owned by `password-strength.js`.)
- [x] **T4** Global 150ms transition for `.app-shell button, .app-shell a` appended to `resources/css/app.css` ("DESIGN POLISH LAYER" section).

### Priority 3 — Loading & Empty States
- [x] **T5** `.chrono-empty` fade+rise animation (240ms) in CSS; applied to empty states in tasks (×2), quotes (×2), rules (×2). Tasks empty states upgraded to dashed-border panels.
- [x] **T6** Compositor-friendly progress: `.chrono-bar` scaleX sweep keyframe; tasks yearly bar converted from `width:%` + `transition-all` to `width:100%; transform:scaleX(pct)` (animates on first paint, no layout thrash).

### Priority 4 — Signature Micro-interactions
- [x] **T7** New `resources/js/hold-confirm.js` (imported in `app.js`): opt-in `data-hold-confirm` on destructive forms → 1.2s progressive fill (transform-only), release = cancel + toast hint, keyboard hold (Space/Enter) supported, no-JS fallback preserved via `onsubmit="return this.dataset.holdConfirmed === '1' || confirm(…)"`. Applied to: tasks daily + yearly delete, `rules/partials/row`, `quotes/partials/row`, `revisions/index`, `revisions/show`, `goals/show`. (Admin console keeps native confirm — internal tool, out of scope.)
- [x] **T8** Tap targets: `.tap-expand` utility (::after 44×44 hit area under `@media (pointer: coarse)`, zero layout shift); applied to tasks ✓/✕ buttons and quotes/rules row delete buttons.
- [x] **T9** `overscroll-behavior: contain` on `.admin-sidebar`.

---

## Pass 2 — Night Mode & Further Polish (added on request)

### Priority 4 — Night Mode (micro-interaction 01, now applicable)
- [x] **T10** New `resources/js/theme.js` (imported first in `app.js`): persisted preference (`localStorage "chrono.theme.v1"` = `dark|light`), follows `prefers-color-scheme` while no explicit choice exists (and on system change), cross-tab sync via `storage` event, dynamic `<meta name="theme-color">`, and the **click-origin circular reveal** via `document.startViewTransition()` + `clip-path: circle()` anchored to `event.clientX/Y` (480ms, `cubic-bezier(0.22,1,0.36,1)`), with instant-swap fallback for unsupported browsers and `prefers-reduced-motion`.
- [x] **T11** FOUC-free boot script (`chrono.theme.v1` → `system → <html data-theme="dark">`) added to the `<head>` of all 4 layouts: `app`, `guest`, `admin`, `admin-guest`. Verified the `layout-hydration.test.mjs` script-slice contract is untouched (marker + first IIFE after it intact).
- [x] **T12** Full dark theme in `app.css` ("NIGHT MODE" section, ~210 lines, all `[data-theme="dark"]`-scoped so no-JS users never get a half theme):
  - Token overrides for `body.app-shell` (incl. all `--chrono-*`) and `body.landing-shell` + `color-scheme: dark` for native controls.
  - Dark ramp: page `#0b1220` < inset `#101a2e` < surface `#152036` < raised `#243247` < chrome `#2c3a52`; accent `#2dd4bf`, accent-dark `#5eead4`, soft `#11332e`.
  - Dark counterparts for every forced light-mode class remap (slate text/bg, semantic emerald/rose/amber/sky/cyan/teal/violet/orange text, tinted backgrounds) — rules already using `var(--app-*)` resolve automatically.
  - Chrome: sticky headers, thead, inputs/selects/textareas (recessed `#0f1a30` fill, `#334155` border), placeholders, panel shadows, modal via `--chrono-bg`, brighter focus rings.
  - **CTA ink flip:** bright-teal buttons (auth, rules add, nav CTA, chrono-blue) carry dark ink `#052e2b` in dark mode — white would fail AA; verified all 12 key dark pairs ≥ 4.5:1.
  - Landing hardcodes (principle panel, preview card bars/borders, countdown widget inputs) + goal-report rails/heads + admin rose accents.
  - Avoided every hex on the contrast test's forbidden list (`#0d1420|#121d2d|#101925|#172230|#112237|#233147|#263449`) — verified by script.
- [x] **T13** Toggle button (sun/moon SVG swap via CSS, `data-theme-toggle`, dynamic aria-label/title) placed in: app nav (auth + guest branches), landing nav, guest card (fixed top-right), admin sidebar + admin mobile header, admin-guest (fixed top-right). Styles: `.theme-toggle` (34×34, currentColor-mixed border, teal hover) in both shells.

### Pass-2 verification
- [x] Python mirror of `contrast-design-system.test.mjs`: **ALL CHECKS PASSED** (light assertions intact, no forbidden hexes, CSS braces balanced).
- [x] Dark-palette AA spot-checks: 12/12 pairs ≥ 4.5:1 (ink/muted/7 semantic colors on surface, accent on bg, dark ink on accent CTA).
- [x] Layout contract checks: hydration marker/script slice intact; toggle counts (app 2, guest 1, admin 2, admin-guest 1) and boot scripts (1 each) verified.
- [~] `npm run build` / `npm run test:js` — still **BLOCKED: no Node.js on this machine**. ⚠️ Run `npm run build` (+ optionally `npm run test:js`) on a machine with Node before deploying; `public/build` must be regenerated for both pass 1 and pass 2 changes.
- Note: `errors/layout.blade.php` is intentionally excluded — it is self-contained with its own always-dark chrono theme and no `app-shell` class, so it renders identically in both modes.

## Phase 4 — Verification Log
- [~] `npm run build` — **BLOCKED: Node.js is not installed on this machine** (no node/npm in user or machine PATH; `node_modules` was copied from another machine). Per project rules, nothing was installed. ⚠️ **Action required:** on a machine with Node, run `npm run build` once to regenerate `public/build` assets — the current built CSS/JS predate these changes.
- [x] `tests/js/contrast-design-system.test.mjs` assertions replicated in Python and **PASSED** (contrast pairs ≥4.5:1, all CSS regex assertions, no forbidden dark hexes, goal tiers intact, flying-quote palette intact). Plus CSS brace-balance check passed and all 7 new polish-layer utilities confirmed present.
- [~] `npm run test:js` (full suite) — same Node blocker. The other 5 test files read `layouts/app.blade.php` (untouched), time-block sync, activity labels, history copy, and study efficiency (all untouched) — no expected impact. Re-run when Node is available.
- [x] Code-level review: no business logic / routes / controllers touched; reduced-motion covered by the existing global `!important` kill-switches (they precede and override the new layer); new colors only from the approved AA palette (`#047857`, `#854d0e`, `#b45309`, `rgba(190,18,60,0.22)`); all edited Blade structures re-read and verified balanced.
- [x] Responsive sanity: new utilities are additive — `tap-expand` hit areas only exist on coarse pointers, hold fill is absolutely positioned, empty-state/progress changes preserve layout box sizes at 375/768/1440.