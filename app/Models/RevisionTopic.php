<?php

namespace App\Models;

use App\Models\Scopes\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One reviewable study topic on the Revision Ladder (repetitive-feature.md).
 *
 * Topics are captured from logged time blocks ("Add to revision"), climb a
 * per-topic interval ladder, and graduate after the final step. Tenant-isolated
 * via the same BelongsToUser global scope every other user model uses.
 */
class RevisionTopic extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_GRADUATED = 'graduated';
    public const STATUS_NEEDS_RELEARN = 'needs_relearn';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_GRADUATED,
        self::STATUS_NEEDS_RELEARN,
    ];

    /** Statuses that appear in the daily due queue. */
    public const QUEUEABLE_STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_NEEDS_RELEARN,
    ];

    protected $fillable = [
        'user_id',
        'deck',
        'title',
        'description',
        'source_time_block_id',
        'ladder',
        'step_index',
        'fuzzy_streak',
        'next_due_date',
        'last_reviewed_at',
        'overdue_days',
        'status',
        'paused_until',
        'graduated_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'source_time_block_id' => 'integer',
            'description' => 'encrypted',
            'ladder' => 'array',
            'step_index' => 'integer',
            'fuzzy_streak' => 'integer',
            'next_due_date' => 'date',
            'last_reviewed_at' => 'datetime',
            'overdue_days' => 'integer',
            'paused_until' => 'date',
            'graduated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new BelongsToUser());

        // Reviews die with their topic regardless of FK cascade support
        // (SQLite foreign_keys pragma varies by connection).
        static::deleted(function (RevisionTopic $topic) {
            RevisionReview::withoutGlobalScopes()
                ->where('revision_topic_id', $topic->id)
                ->delete();
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sourceTimeBlock(): BelongsTo
    {
        return $this->belongsTo(TimeBlock::class, 'source_time_block_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(RevisionReview::class)
            ->orderByDesc('reviewed_at')
            ->orderByDesc('id');
    }

    /** Topics whose next_due_date is on or before the given date (queueable statuses only). */
    public function scopeDueOn(Builder $query, string $date): Builder
    {
        return $query
            ->whereIn('status', self::QUEUEABLE_STATUSES)
            ->whereNotNull('next_due_date')
            ->whereDate('next_due_date', '<=', $date);
    }

    public function scopeActiveStatus(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeGraduated(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_GRADUATED);
    }
}