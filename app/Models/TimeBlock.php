<?php

namespace App\Models;

use App\Models\Scopes\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TimeBlock extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'external_id',
        'start_time',
        'end_time',
        'duration_seconds',
        'reason',
        'source',
        'category',
        'custom_label_id',
        'custom_label_name',
        'category_manual',
        'split_migrated',
        'ambiguity_pending',
        'auto_filled',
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
            'start_time' => 'datetime',
            'end_time' => 'datetime',
            'duration_seconds' => 'integer',
            'auto_filled' => 'boolean',
            'category_manual' => 'boolean',
            'custom_label_id' => 'integer',
            'split_migrated' => 'boolean',
            'ambiguity_pending' => 'boolean',
            'reason' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new BelongsToUser());
    }

    public function activityLabel()
    {
        return $this->belongsTo(ActivityLabel::class, 'custom_label_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
