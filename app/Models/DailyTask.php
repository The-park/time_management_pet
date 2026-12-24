<?php

namespace App\Models;

use App\Models\Scopes\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A daily to-do or a yearly "necessary thing" (TASKS_FEATURE_TRACKER.md).
 *
 * One row per task, discriminated by `kind`:
 *  - daily:  due_date-driven; TaskService rolls missed tasks forward and
 *            stamps `rolled_from` with the first missed day.
 *  - yearly: belongs to a calendar-year list (uncapped — list as many
 *    necessary things as you want, then work through them).
 *
 * `title` / `description` are encrypted at rest (same cast as
 * TimeBlock.reason) — task text is private user data, same as daily logs.
 */
class DailyTask extends Model
{
    use HasFactory;

    public const KIND_DAILY = 'daily';
    public const KIND_YEARLY = 'yearly';

    public const KINDS = [self::KIND_DAILY, self::KIND_YEARLY];

    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_COMPLETED];

    // NOTE: yearly lists are deliberately UNCAPPED (requirement revision,
    // 24-Dec-2026 — TASKS_FEATURE_TRACKER.md A10): the user lists as many
    // necessary things as they want for the year and works through them.

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'kind',
        'title',
        'description',
        'due_date',
        'status',
        'completed_at',
        'rolled_from',
        'rollover_count',
        'year',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'title' => 'encrypted',
            'description' => 'encrypted',
            'due_date' => 'date',
            'completed_at' => 'datetime',
            'rolled_from' => 'date',
            'rollover_count' => 'integer',
            'year' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new BelongsToUser());
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeDaily(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_DAILY);
    }

    public function scopeYearly(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_YEARLY);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_COMPLETED);
    }

    /**
     * True when this pending daily task was missed at least once — the UI
     * renders the "↻ rolled over from <date>" badge from this (tracker T2).
     */
    public function isRolledOver(): bool
    {
        return $this->kind === self::KIND_DAILY
            && $this->rolled_from !== null;
    }
}