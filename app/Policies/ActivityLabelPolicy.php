<?php

namespace App\Policies;

use App\Models\ActivityLabel;
use App\Models\User;

class ActivityLabelPolicy
{
    public function view(User $user, ActivityLabel $label): bool
    {
        return $user->id === $label->user_id;
    }

    public function update(User $user, ActivityLabel $label): bool
    {
        return $user->id === $label->user_id && $user->status === 'active';
    }

    public function delete(User $user, ActivityLabel $label): bool
    {
        return $user->id === $label->user_id && $user->status === 'active';
    }
}
