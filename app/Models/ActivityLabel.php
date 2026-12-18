<?php

namespace App\Models;

use App\Models\Scopes\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ActivityLabel extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'category',
        'focus_area',
        'color',
        'is_archived',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'is_archived' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new BelongsToUser());
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_archived', false);
    }

    public function timeBlocks(): HasMany
    {
        return $this->hasMany(TimeBlock::class, 'custom_label_id');
    }
}
