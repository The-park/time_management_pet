<?php

namespace App\Http\Controllers;

use App\Mail\UserDataBackupMail;
use App\Models\DataExportLog;
use App\Services\BackupRestoreService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * User-facing email-backup endpoints.
 *
 * Every action here re-checks the admin gate (`backup_email_enabled`)
 * defensively, in addition to the route middleware. That way a stale
 * tab or a routing mistake can't bypass the admin's toggle.
 */
class BackupController extends Controller
{
    /**
     * Manual send. Two modes:
     *   - 'complete' → signup_date → today (`manual_complete`)
     *   - 'range'    → user-chosen from/to (`manual_range`)
     *
     * The mailable is sent synchronously (same path Fortify uses for
     * password-reset mail), so the export + SMTP round-trip happen inside
     * this request and no queue worker is required. SMTP failures flip the
     * log row to 'failed' and surface a toast — never a bare 500.
     */
    public function send(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user, 401);

        if (! $user->backup_email_enabled) {
            return back()->with('toast', 'Email backup is not enabled on your account. Ask an admin to turn it on.');
        }

        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'mode'  => ['required', Rule::in(['complete', 'range'])],
            'from'  => ['nullable', 'date', 'required_if:mode,range'],
            'to'    => ['nullable', 'date', 'required_if:mode,range', 'after_or_equal:from'],
        ]);

        $signup = CarbonImmutable::parse($user->created_at ?? now());
        $today  = CarbonImmutable::now();

        if ($data['mode'] === 'complete') {
            $start = $signup;
            $end   = $today;
            $type  = DataExportLog::TYPE_MANUAL_COMPLETE;
        } else {
            $start = CarbonImmutable::parse($data['from']);
            $end   = CarbonImmutable::parse($data['to']);
            // Don't let the user specify a future end (we have no data there).
            if ($end->greaterThan($today)) {
                $end = $today;
            }
            // Don't let them request data from before they signed up.
            if ($start->lessThan($signup)) {
                $start = $signup;
            }
            $type = DataExportLog::TYPE_MANUAL_RANGE;
        }

        if ($start->greaterThan($end)) {
            throw ValidationException::withMessages([
                'from' => 'The start date must be before or equal to the end date after adjusting for today and your signup date.',
            ]);
        }

        $log = DataExportLog::create([
            'user_id'     => $user->id,
            'email'       => $data['email'],
            'export_type' => $type,
            'range_start' => $start->toDateString(),
            'range_end'   => $end->toDateString(),
            'status'      => DataExportLog::STATUS_QUEUED,
        ]);

        // Remember the destination, but update send timestamps only after a
        // successful transport. Automatic attempts have separate markers.
        $user->forceFill([
            'backup_email_address' => $data['email'],
        ])->save();

        // Synchronous send. Same path Fortify uses for password-reset
        // + email-verification, so no queue worker is needed on the
        // server. If SMTP throws, catch it, flip the log row to
        // 'failed', and show the user a toast — never bubble a 500
        // up just because a mail server hiccup'd.
        try {
            $mailable = new UserDataBackupMail($user, $log->id, $start, $end, $type);
            Mail::to($data['email'])->send($mailable);
            $mailable->markSent();
            $user->forceFill(['backup_last_sent_at' => now()])->save();
            $user->increment('backup_count');
        } catch (\Throwable $e) {
            Log::error('UserDataBackupMail send failed', [
                'user_id' => $user->id,
                'email'   => $data['email'],
                'log_id'  => $log->id,
                'error'   => $e->getMessage(),
            ]);
            DataExportLog::where('id', $log->id)->update([
                'status'         => DataExportLog::STATUS_FAILED,
                'failure_reason' => substr($e->getMessage(), 0, 1000),
            ]);
            return back()->with(
                'toast',
                "Couldn't send backup to {$data['email']} — please try again or check the address. Admins can see the failure reason in the export log."
            );
        }

        return back()->with(
            'toast',
            'Backup emailed to '.$data['email'].'. Check your inbox.'
        );
    }

    /**
     * Update the auto-daily + saved-email config. Doesn't trigger a send.
     */
    public function updateConfig(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user, 401);

        if (! $user->backup_email_enabled) {
            return back()->with('toast', 'Email backup is not enabled on your account.');
        }

        $data = $request->validate([
            // Auto-daily requires a saved email — validation enforces both
            // sides of that contract.
            'backup_auto_daily'     => ['nullable', 'boolean'],
            'backup_email_address'  => [
                'nullable', 'string', 'email', 'max:254',
                Rule::requiredIf(fn () => filter_var($request->input('backup_auto_daily'), FILTER_VALIDATE_BOOLEAN)),
            ],
        ]);

        $user->forceFill([
            'backup_auto_daily'    => (bool) ($data['backup_auto_daily'] ?? false),
            'backup_email_address' => $data['backup_email_address'] ?? $user->backup_email_address,
        ])->save();

        $msg = $user->backup_auto_daily
            ? 'Daily auto-backup ON. We\'ll email you on first login each day.'
            : 'Daily auto-backup OFF. You can still send manually any time.';

        return back()->with('toast', $msg);
    }

    /**
     * Restore page. Only exists for accounts with the email-backup gate —
     * users without it never see the link and get bounced here too.
     */
    public function restoreForm(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user, 401);

        if (! $user->backup_email_enabled) {
            return redirect()
                ->route('settings.show')
                ->with('toast', 'Restore is only available while email backup is enabled on your account.');
        }

        return view('backup.restore');
    }

    /**
     * Re-import an emailed backup JSON file. The service enforces the
     * day-gap merge rule: existing days win, only missing days are
     * written, and nothing is ever duplicated.
     */
    public function restore(Request $request, BackupRestoreService $service): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user, 401);

        if (! $user->backup_email_enabled) {
            return back()->with('toast', 'Restore is only available while email backup is enabled on your account.');
        }

        $data = $request->validate([
            // No mimes rule on purpose: the file is never stored, only
            // parsed, and some inboxes save the attachment as .txt/.dat.
            // Size cap keeps parsing cheap; json validation happens next.
            'backup_file' => ['required', 'file', 'max:10240'],
        ]);

        $json = $request->file('backup_file')->get();
        if (! is_string($json) || trim($json) === '') {
            throw ValidationException::withMessages([
                'backup_file' => 'The uploaded file is empty. Upload the .json file exactly as it was emailed to you.',
            ]);
        }

        $payload = $service->parse($json);
        $summary = $service->restore($user, $payload);

        return back()->with('toast', $this->restoreToast($summary));
    }

    /** Human-readable summary of a restore run for the toast banner. */
    private function restoreToast(array $summary): string
    {
        $parts = [];

        if ($summary['blocks_restored'] > 0) {
            $parts[] = $summary['blocks_restored'].' time block'.($summary['blocks_restored'] === 1 ? '' : 's')
                .' across '.$summary['days_restored'].' restored day'.($summary['days_restored'] === 1 ? '' : 's');
        }
        if ($summary['labels_created'] > 0) {
            $parts[] = $summary['labels_created'].' label'.($summary['labels_created'] === 1 ? '' : 's');
        }
        if ($summary['goals_created'] > 0) {
            $parts[] = $summary['goals_created'].' goal'.($summary['goals_created'] === 1 ? '' : 's');
        }
        if ($summary['rules_created'] > 0) {
            $parts[] = $summary['rules_created'].' rule'.($summary['rules_created'] === 1 ? '' : 's');
        }
        if ($summary['revision_topics_created'] > 0) {
            $parts[] = $summary['revision_topics_created'].' revision topic'.($summary['revision_topics_created'] === 1 ? '' : 's');
        }
        if (($summary['daily_tasks_created'] ?? 0) > 0) {
            $parts[] = $summary['daily_tasks_created'].' task'.($summary['daily_tasks_created'] === 1 ? '' : 's');
        }

        if ($parts === []) {
            $note = 'Nothing was restored';
            if ($summary['blocks_skipped_existing_days'] > 0) {
                $note .= ' — every day in the file already exists on the server, and your live data always wins';
            } elseif ($summary['blocks_skipped_today'] > 0) {
                $note .= ' — the file only contained today or future days';
            }
            return $note.'.';
        }

        $msg = 'Restored '.implode(', ', $parts).'.';
        if ($summary['blocks_skipped_existing_days'] > 0) {
            $msg .= ' Days that already existed on the server were left untouched.';
        }
        if ($summary['blocks_skipped_today'] > 0) {
            $msg .= ' Today\'s blocks in the file were skipped (today is still in progress).';
        }

        return $msg;
    }
}
