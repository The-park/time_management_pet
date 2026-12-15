<?php

namespace App\Http\Middleware;

use App\Mail\UserDataBackupMail;
use App\Models\DataExportLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpFoundation\Response;

/** Claims one automatic backup per user/local day and sends it after the response. */
class TriggerDailyBackup
{
    private bool $claimed = false;

    public function handle(Request $request, Closure $next): Response
    {
        $this->claimed = false;
        $user = $request->user();
        if ($user
            && $request->isMethod('GET')
            && $user->backup_email_enabled
            && $user->backup_auto_daily
            && ! empty($user->backup_email_address)
        ) {
            try {
                $this->maybeSchedule($user);
            } catch (\Throwable $e) {
                if ($this->claimed) {
                    $user->forceFill(['backup_auto_last_attempt_at' => null])->saveQuietly();
                }
                report($e);
            }
        }

        return $next($request);
    }

    private function maybeSchedule(User $user): void
    {
        $tz = $user->timezone ?: 'UTC';
        $nowLocal = CarbonImmutable::now($tz);
        $todayLocal = $nowLocal->startOfDay();
        $lastAttempt = $user->backup_auto_last_attempt_at?->setTimezone($tz);
        if ($lastAttempt && $lastAttempt->greaterThanOrEqualTo($todayLocal)) return;

        $signup = CarbonImmutable::parse($user->created_at ?? now());
        $rangeStart = $signup;
        $rangeEnd = $nowLocal->subDay()->endOfDay()->utc();
        if ($rangeEnd->lessThan($signup->startOfDay())) return;

        // This conditional write is the claim. Only one request can change
        // an absent/old attempt marker to the current attempt timestamp.
        $claimed = User::withoutGlobalScopes()
            ->whereKey($user->id)
            ->where(function ($query) use ($todayLocal) {
                $query->whereNull('backup_auto_last_attempt_at')
                    ->orWhere('backup_auto_last_attempt_at', '<', $todayLocal->copy()->utc());
            })
            ->update(['backup_auto_last_attempt_at' => now()]);
        if ($claimed !== 1) return;
        $this->claimed = true;
        $user->backup_auto_last_attempt_at = now();

        $log = DataExportLog::create([
            'user_id' => $user->id,
            'email' => $user->backup_email_address,
            'export_type' => DataExportLog::TYPE_AUTO_DAILY,
            'range_start' => $rangeStart->toDateString(),
            'range_end' => $rangeEnd->toDateString(),
            'status' => DataExportLog::STATUS_QUEUED,
        ]);

        app()->terminating(function () use ($user, $log, $rangeStart, $rangeEnd) {
            $this->deliver($user, $log, $rangeStart, $rangeEnd);
        });
    }

    private function deliver(User $user, DataExportLog $log, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $transportAccepted = false;
        try {
            $mailable = new UserDataBackupMail(
                $user,
                $log->id,
                $start,
                $end,
                DataExportLog::TYPE_AUTO_DAILY,
            );
            Mail::to($user->backup_email_address)->send($mailable);
            $transportAccepted = true;

            // Mark delivery before post-processing. A failure in the audit or
            // export code must never cause an accepted email to be sent again.
            $user->forceFill([
                'backup_auto_last_sent_at' => now(),
                'backup_last_sent_at' => now(),
            ])->save();
            $user->increment('backup_count');
            $mailable->markSent();
        } catch (\Throwable $e) {
            if ($transportAccepted) {
                $log->forceFill([
                    'status' => DataExportLog::STATUS_SENT,
                    'failure_reason' => 'Post-send warning: '.substr($e->getMessage(), 0, 950),
                ])->saveQuietly();
                $user->forceFill([
                    'backup_auto_last_sent_at' => now(),
                    'backup_last_sent_at' => now(),
                ])->saveQuietly();
                Log::warning('Backup was accepted by mail transport but post-processing failed', [
                    'user_id' => $user->id,
                    'log_id' => $log->id,
                    'error' => $e->getMessage(),
                ]);
                return;
            }

            $log->forceFill([
                'status' => DataExportLog::STATUS_FAILED,
                'failure_reason' => substr($e->getMessage(), 0, 1000),
            ])->save();
            $user->forceFill(['backup_auto_last_attempt_at' => null])->saveQuietly();
            Log::error('Automatic user-data backup failed', [
                'user_id' => $user->id,
                'log_id' => $log->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
