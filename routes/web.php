<?php

use App\Http\Controllers\Admin\AdminAuditController;
use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminDomainController;
use App\Http\Controllers\Admin\AdminQuoteController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AdministratorController;
use App\Http\Controllers\ActivityClassifierController;
use App\Http\Controllers\ActivityLabelController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GoalController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\RevisionController;
use App\Http\Controllers\RuleController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TimeBlockSyncController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;

// Dashboard is the public homepage. Authenticated users get personalised
// data; guests see the same UI but only the Custom countdown is interactive,
// every other action prompts them to sign in.
// The TriggerDailyBackup middleware fires the daily auto-backup mail on
// the user's first dashboard visit of the day (no cron required).
Route::get('/', [DashboardController::class, '__invoke'])
    ->middleware(\App\Http\Middleware\TriggerDailyBackup::class)
    ->name('dashboard');

// Backwards-compat: anything still pointing at /dashboard lands on /.
Route::redirect('/dashboard', '/');

// Contact / bug-report. Public route — guests can file bug reports too.
Route::get('/contact', [ContactController::class, 'show'])->name('contact.show');
Route::post('/contact', [ContactController::class, 'store'])
    ->middleware('throttle:contact-form')
    ->name('contact.store');

// Fortify does not attach these two named limiters by default. Register the
// same controller endpoints here so the intended throttles are effective.
Route::post('/register', [RegisteredUserController::class, 'store'])
    ->middleware(['guest:web', 'throttle:register'])
    ->name('register.store');
Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
    ->middleware(['guest:web', 'throttle:password-reset'])
    ->name('password.email');

Route::prefix('admin')->name('admin.')->middleware(\App\Http\Middleware\RunAdminMaintenance::class)->group(function () {
    Route::get('login', [AdminAuthController::class, 'showLoginForm'])->name('login');
    Route::post('login', [AdminAuthController::class, 'login'])->name('login.store');
    Route::post('logout', [AdminAuthController::class, 'logout'])->name('logout');

    Route::middleware(['auth:admin'])->group(function () {
        Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');

        Route::get('users', [AdminUserController::class, 'index'])->name('users.index');
        Route::post('users/bulk', [AdminUserController::class, 'bulk'])->name('users.bulk');
        Route::get('users/{id}', [AdminUserController::class, 'show'])->whereNumber('id')->name('users.show');
        Route::get('users/{id}/day/{date}', [AdminUserController::class, 'day'])
            ->whereNumber('id')
            ->where('date', '\d{4}-\d{2}-\d{2}')
            ->name('users.day');
        Route::get('users/{id}/edit', [AdminUserController::class, 'edit'])->whereNumber('id')->name('users.edit');
        Route::put('users/{id}', [AdminUserController::class, 'update'])->whereNumber('id')->name('users.update');
        Route::post('users/{id}/suspend', [AdminUserController::class, 'suspend'])->whereNumber('id')->name('users.suspend');
        Route::post('users/{id}/unsuspend', [AdminUserController::class, 'unsuspend'])->whereNumber('id')->name('users.unsuspend');
        Route::post('users/{id}/verify-email', [AdminUserController::class, 'verifyEmail'])->whereNumber('id')->name('users.verify-email');
        Route::post('users/{id}/resend-verification', [AdminUserController::class, 'resendVerification'])->whereNumber('id')->name('users.resend-verification');
        Route::post('users/{id}/send-password-reset', [AdminUserController::class, 'sendPasswordReset'])->whereNumber('id')->name('users.send-password-reset');
        Route::delete('users/{id}', [AdminUserController::class, 'destroy'])->whereNumber('id')->name('users.destroy');
        Route::post('users/{id}/restore', [AdminUserController::class, 'restore'])->whereNumber('id')->name('users.restore');
        Route::delete('users/{id}/force', [AdminUserController::class, 'forceDestroy'])->whereNumber('id')->name('users.force-destroy');

        Route::get('administrators', [AdministratorController::class, 'index'])->name('administrators.index');
        Route::get('administrators/create', [AdministratorController::class, 'create'])->name('administrators.create');
        Route::post('administrators', [AdministratorController::class, 'store'])->name('administrators.store');
        Route::get('administrators/{id}/edit', [AdministratorController::class, 'edit'])->whereNumber('id')->name('administrators.edit');
        Route::put('administrators/{id}', [AdministratorController::class, 'update'])->whereNumber('id')->name('administrators.update');
        Route::delete('administrators/{id}', [AdministratorController::class, 'destroy'])->whereNumber('id')->name('administrators.destroy');

        Route::get('audit', [AdminAuditController::class, 'index'])->name('audit.index');
        Route::post('audit/prune', [AdminAuditController::class, 'prune'])->name('audit.prune');

        Route::get('domains', [AdminDomainController::class, 'index'])->name('domains.index');
        Route::post('domains', [AdminDomainController::class, 'store'])->name('domains.store');
        Route::post('domains/refresh', [AdminDomainController::class, 'refresh'])->name('domains.refresh');
        Route::delete('domains/{id}', [AdminDomainController::class, 'destroy'])->whereNumber('id')->name('domains.destroy');

        Route::get('quotes', [AdminQuoteController::class, 'index'])->name('quotes.index');
        Route::get('quotes/create', [AdminQuoteController::class, 'create'])->name('quotes.create');
        Route::post('quotes', [AdminQuoteController::class, 'store'])->name('quotes.store');
        Route::get('quotes/{id}/edit', [AdminQuoteController::class, 'edit'])->whereNumber('id')->name('quotes.edit');
        Route::put('quotes/{id}', [AdminQuoteController::class, 'update'])->whereNumber('id')->name('quotes.update');
        Route::post('quotes/{id}/toggle', [AdminQuoteController::class, 'toggleActive'])->whereNumber('id')->name('quotes.toggle');
        Route::delete('quotes/{id}', [AdminQuoteController::class, 'destroy'])->whereNumber('id')->name('quotes.destroy');
    });
});

Route::middleware(['auth'])->group(function () {
    Route::get('/history', [HistoryController::class, 'index'])->name('history.index');
    Route::get('/history/day/{date}', [HistoryController::class, 'day'])
        ->where('date', '\d{4}-\d{2}-\d{2}')
        ->name('history.day');
});

Route::middleware(['auth'])->group(function () {
    Route::get('/time-blocks/snapshot', [TimeBlockSyncController::class, 'snapshot'])->name('time-blocks.snapshot');
    Route::post('/time-blocks/sync', [TimeBlockSyncController::class, 'sync'])
        ->middleware('throttle:60,1')
        ->name('time-blocks.sync');

    Route::get('/labels', [ActivityLabelController::class, 'index'])->name('labels.index');
    Route::post('/labels', [ActivityLabelController::class, 'store'])->name('labels.store');
    Route::get('/labels/{activityLabel}/edit', [ActivityLabelController::class, 'edit'])->name('labels.edit');
    Route::put('/labels/{activityLabel}', [ActivityLabelController::class, 'update'])->name('labels.update');
    Route::post('/labels/{activityLabel}/archive', [ActivityLabelController::class, 'archive'])->name('labels.archive');
    Route::post('/labels/{activityLabel}/unarchive', [ActivityLabelController::class, 'unarchive'])->name('labels.unarchive');

    Route::get('/goals', [GoalController::class, 'index'])->name('goals.index');
    Route::get('/goals/create', [GoalController::class, 'create'])->name('goals.create');
    Route::post('/goals', [GoalController::class, 'store'])->name('goals.store');
    Route::get('/goals/{goal}', [GoalController::class, 'show'])->whereNumber('goal')->name('goals.show');
    Route::get('/goals/{goal}/edit', [GoalController::class, 'edit'])->whereNumber('goal')->name('goals.edit');
    Route::put('/goals/{goal}', [GoalController::class, 'update'])->whereNumber('goal')->name('goals.update');
    Route::post('/goals/{goal}/extend', [GoalController::class, 'extend'])->whereNumber('goal')->name('goals.extend');
    Route::post('/goals/{goal}/keywords', [GoalController::class, 'addKeyword'])->whereNumber('goal')->name('goals.keywords.add');
    Route::post('/goals/{goal}/complete', [GoalController::class, 'complete'])->whereNumber('goal')->name('goals.complete');
    Route::post('/goals/{goal}/abandon', [GoalController::class, 'abandon'])->whereNumber('goal')->name('goals.abandon');
    Route::get('/goals/{goal}/logs', [GoalController::class, 'logs'])->whereNumber('goal')->name('goals.logs');
    Route::delete('/goals/{goal}', [GoalController::class, 'destroy'])->whereNumber('goal')->name('goals.destroy');

    // Revision Ladder — spaced-repetition review (repetitive-feature.md).
    // Capture happens from logged time blocks (dashboard / history widgets);
    // these routes serve the deck browser, inline reviews, and the missed-
    // review actions (snooze / pause / resume / relearn / undo).
    Route::get('/revisions', [RevisionController::class, 'index'])->name('revisions.index');
    Route::post('/revisions/capture', [RevisionController::class, 'capture'])
        ->middleware('throttle:120,1')
        ->name('revisions.capture');
    Route::post('/revisions/snooze', [RevisionController::class, 'snooze'])->name('revisions.snooze');
    Route::get('/revisions/{revisionTopic}', [RevisionController::class, 'show'])->whereNumber('revisionTopic')->name('revisions.show');
    Route::post('/revisions/{revisionTopic}/review', [RevisionController::class, 'review'])->whereNumber('revisionTopic')->name('revisions.review');
    Route::post('/revisions/{revisionTopic}/undo', [RevisionController::class, 'undo'])->whereNumber('revisionTopic')->name('revisions.undo');
    Route::post('/revisions/{revisionTopic}/pause', [RevisionController::class, 'pause'])->whereNumber('revisionTopic')->name('revisions.pause');
    Route::post('/revisions/{revisionTopic}/resume', [RevisionController::class, 'resume'])->whereNumber('revisionTopic')->name('revisions.resume');
    Route::post('/revisions/{revisionTopic}/relearn', [RevisionController::class, 'relearn'])->whereNumber('revisionTopic')->name('revisions.relearn');
    Route::post('/revisions/{revisionTopic}/ladder', [RevisionController::class, 'updateLadder'])->whereNumber('revisionTopic')->name('revisions.ladder');
    Route::delete('/revisions/{revisionTopic}', [RevisionController::class, 'destroy'])->whereNumber('revisionTopic')->name('revisions.destroy');

    // Daily & Yearly to-do tasks (TASKS_FEATURE_TRACKER.md). Daily tasks
    // roll over when missed; completed ones surface on that day's history
    // report. Route-model binding is tenant-scoped by the model's global
    // scope, so another user's task id 404s.
    Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
    Route::post('/tasks', [TaskController::class, 'store'])
        ->middleware('throttle:120,1')
        ->name('tasks.store');
    Route::post('/tasks/{task}/complete', [TaskController::class, 'complete'])->whereNumber('task')->name('tasks.complete');
    Route::post('/tasks/{task}/reopen', [TaskController::class, 'reopen'])->whereNumber('task')->name('tasks.reopen');
    Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->whereNumber('task')->name('tasks.destroy');

    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::get('/settings', [SettingsController::class, 'show'])->name('settings.show');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::delete('/settings/account', [SettingsController::class, 'destroyAccount'])->name('account.destroy');

    // Email-backup feature. The admin gate (users.backup_email_enabled)
    // is re-checked inside the controller — the route just enforces
    // login + throttling. Throttle 5/hour to keep abuse cheap.
    Route::post('/backup/send', [BackupController::class, 'send'])
        ->middleware('throttle:backup-send')
        ->name('backup.send');
    Route::put('/backup/config', [BackupController::class, 'updateConfig'])
        ->name('backup.config');

    // Restore-from-backup-file. The controller re-checks the admin gate
    // (backup_email_enabled) so users without the feature never see the
    // page or the settings link, even with a stale tab open.
    Route::get('/backup/restore', [BackupController::class, 'restoreForm'])
        ->name('backup.restore');
    Route::post('/backup/restore', [BackupController::class, 'restore'])
        ->middleware('throttle:60,1')
        ->name('backup.restore.store');

    // Naive Bayes activity classifier — local, no external API.
    // POST /classify           → predict productive vs unproductive
    // POST /classify/feedback  → record a user correction & retrain
    Route::post('/classify',          [ActivityClassifierController::class, 'classify'])->name('classify');
    Route::post('/classify/feedback', [ActivityClassifierController::class, 'feedback'])->name('classify.feedback');

    Route::get('/quotes/random', [QuoteController::class, 'random'])->name('quotes.random');
    Route::get('/quotes', [QuoteController::class, 'index'])->name('quotes.index');
    Route::post('/quotes', [QuoteController::class, 'store'])->name('quotes.store');
    Route::put('/quotes/{quote}', [QuoteController::class, 'update'])->whereNumber('quote')->name('quotes.update');
    Route::post('/quotes/{quote}/toggle', [QuoteController::class, 'toggleActive'])->whereNumber('quote')->name('quotes.toggle');
    Route::delete('/quotes/{quote}', [QuoteController::class, 'destroy'])->whereNumber('quote')->name('quotes.destroy');

    Route::get('/rules', [RuleController::class, 'index'])->name('rules.index');
    Route::post('/rules', [RuleController::class, 'store'])->name('rules.store');
    Route::post('/rules/reorder', [RuleController::class, 'reorder'])->name('rules.reorder');
    Route::put('/rules/{rule}', [RuleController::class, 'update'])->whereNumber('rule')->name('rules.update');
    Route::post('/rules/{rule}/toggle', [RuleController::class, 'toggleActive'])->whereNumber('rule')->name('rules.toggle');
    Route::delete('/rules/{rule}', [RuleController::class, 'destroy'])->whereNumber('rule')->name('rules.destroy');
});
