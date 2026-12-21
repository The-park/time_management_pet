<?php

namespace App\Models;

use App\Models\Scopes\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable audit row for one Revision Ladder decision (repetitive-feature.md §6).
 *
 * Covers user ratings (got_it / fuzzy / forgot) plus system-generated entries
 * ('system_downgrade' from the missed-review policy, 'relearn' from the
 * one-click reset). Nothing ever updates or deletes these except the topic
 * cascade — history stays honest.
 */
class RevisionReview extends Model
{
    use HasFactory;

    public const RATING_GOT_IT = 'got_it';
    public const RATING_FUZZY = 'fuzzy';
    public const RATING_FORGOT = 'forgot';
    public const RATING_SYSTEM_DOWNGRADE = 'system_downgrade';
    public const RATING_RELEARN = 'relearn';

    public const RATINGS = [
        self::RATING_GOT_IT,
        self::RATING_FUZZY,
        self::RATING_FORGOT,
        self::RATING_SYSTEM_DOWNGRADE,
        self::RATING_RELEARN,
    ];

    protected $fillable = [
        'revision_topic_id',
        'user_id',
        'reviewed_at',
        'rating',
        'from_step',
        'to_step',
        'next_due',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'revision_topic_id' => 'integer',
            'user_id' => 'integer',
            'reviewed_at' => 'datetime',
            'from_step' => 'integer',
            'to_step' => 'integer',
            'next_due' => 'date',
            'note' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new BelongsToUser());
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(RevisionTopic::class, 'revision_topic_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}