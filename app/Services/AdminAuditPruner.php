<?php

namespace App\Services;

use App\Models\AdminAuditLog;

class AdminAuditPruner
{
    public function prune(int $days = 90): int
    {
        $days = max(1, $days);
        return AdminAuditLog::query()
            ->where('viewed_at', '<', now()->subDays($days))
            ->delete();
    }
}
