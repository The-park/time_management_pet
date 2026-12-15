<?php

namespace App\Mail;

use App\Models\DataExportLog;
use App\Models\User;
use App\Services\DataExportService;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Synchronous mailable that builds the JSON export and ships it to
 * the user's nominated address. Mirrors how Fortify's password-reset
 * + verify-email notifications send (also synchronous) so deployments
 * without a queue worker (`php artisan queue:work`) still get the
 * mail out.
 *
 * Previously implemented `ShouldQueue` which put the job in the
 * database `jobs` table where it sat indefinitely on servers without
 * a running queue worker — the visible symptom was "POST /backup/send
 * returns 302 but the mail never arrives". Synchronous send keeps the
 * implementation simple and matches the working password-reset flow.
 *
 * The controller is responsible for creating the DataExportLog row +
 * the eager `backup_last_sent_at` / `backup_count` updates. If the
 * SMTP send throws, the controller catches it, flips the log to
 * 'failed', and shows a toast to the user.
 */
class UserDataBackupMail extends Mailable
{
    use SerializesModels;

    public User $user;
    public int $logId;
    public ?string $rangeStartIso;
    public ?string $rangeEndIso;
    public string $exportType;

    /** Values populated once by prepareExport(). */
    private ?array $preparedPayload = null;
    private ?string $preparedJson = null;
    private ?string $preparedFilename = null;
    private int $cachedBlocksCount = 0;
    private int $cachedGoalsCount = 0;
    private int $cachedRulesCount = 0;
    private array $cachedRules = [];
    private string $cachedRangeStart = '';
    private string $cachedRangeEnd = '';

    public function __construct(
        User $user,
        int $logId,
        ?CarbonImmutable $rangeStart,
        ?CarbonImmutable $rangeEnd,
        string $exportType,
    ) {
        $this->user          = $user;
        $this->logId         = $logId;
        $this->rangeStartIso = $rangeStart?->toIso8601String();
        $this->rangeEndIso   = $rangeEnd?->toIso8601String();
        $this->exportType    = $exportType;
    }

    public function envelope(): Envelope
    {
        $appName = config('app.name', 'Time Management Pet');
        return new Envelope(
            subject: "Your {$appName} data backup",
            tags: ['user-data-backup'],
            metadata: [
                'user_id'    => (string) $this->user->id,
                'export_log' => (string) $this->logId,
                'type'       => $this->exportType,
            ],
        );
    }

    public function content(): Content
    {
        $this->prepareExport();

        return new Content(
            view: 'emails.user-data-backup',
            with: [
                'user'        => $this->user,
                'exportType'  => $this->exportType,
                'rangeStart'  => $this->cachedRangeStart,
                'rangeEnd'    => $this->cachedRangeEnd,
                'blocksCount' => $this->cachedBlocksCount,
                'goalsCount'  => $this->cachedGoalsCount,
                'rulesCount'  => $this->cachedRulesCount,
                'rules'       => $this->cachedRules,
            ],
        );
    }

    /** Use the same memoized export as content(), regardless of hydration order. */
    public function attachments(): array
    {
        $this->prepareExport();

        return [
            Attachment::fromData(fn () => $this->preparedJson, $this->preparedFilename)
                ->as($this->preparedFilename)
                ->withMime('application/json'),
        ];
    }

    private function prepareExport(): void
    {
        if ($this->preparedPayload !== null) return;

        $service = app(DataExportService::class);
        $start = $this->rangeStartIso ? CarbonImmutable::parse($this->rangeStartIso) : null;
        $end = $this->rangeEndIso ? CarbonImmutable::parse($this->rangeEndIso) : null;
        $this->preparedPayload = $service->build($this->user, $start, $end);
        $this->preparedJson = $service->toJson($this->preparedPayload);
        $this->preparedFilename = $service->filename($this->preparedPayload);

        $this->cachedBlocksCount = (int) ($this->preparedPayload['meta']['blocks_count'] ?? 0);
        $this->cachedGoalsCount = (int) ($this->preparedPayload['meta']['goals_count'] ?? 0);
        $this->cachedRulesCount = (int) ($this->preparedPayload['meta']['rules_count'] ?? 0);
        $this->cachedRules = collect($this->preparedPayload['rules'] ?? [])
            ->filter(fn ($rule) => (bool) ($rule['is_active'] ?? false))
            ->sortBy('sort_order')
            ->take(12)
            ->values()
            ->all();
        $this->cachedRangeStart = (string) ($this->preparedPayload['meta']['range_start'] ?? '');
        $this->cachedRangeEnd = (string) ($this->preparedPayload['meta']['range_end'] ?? '');
    }

    /** Called by the sender only after the transport accepts the message. */
    public function markSent(): void
    {
        $this->prepareExport();
        DataExportLog::where('id', $this->logId)->update([
            'blocks_count' => $this->cachedBlocksCount,
            'goals_count' => $this->cachedGoalsCount,
            'status' => DataExportLog::STATUS_SENT,
        ]);
    }

    /**
     * Final-failure hook. Runs after the queue exhausts retries.
     */
    public function failed(\Throwable $exception): void
    {
        DataExportLog::where('id', $this->logId)->update([
            'status'         => DataExportLog::STATUS_FAILED,
            'failure_reason' => substr($exception->getMessage(), 0, 1000),
        ]);
        Log::error('UserDataBackupMail failed', [
            'user_id'   => $this->user->id,
            'log_id'    => $this->logId,
            'message'   => $exception->getMessage(),
        ]);
    }
}
