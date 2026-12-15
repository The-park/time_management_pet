<?php

namespace App\Services;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

class DeferredMaintenance
{
    /** Claim at most once per key window using an atomic database timestamp. */
    public function afterResponse(string $key, int $ttlSeconds, Closure $task): void
    {
        try {
            if (! $this->claim($key, $ttlSeconds)) return;
        } catch (Throwable $e) {
            report($e);
            return;
        }

        app()->terminating(function () use ($key, $task) {
            try {
                $task();
            } catch (Throwable $e) {
                // Failed work becomes eligible on the next user/admin request.
                DB::table('maintenance_states')->where('key', $key)->delete();
                report($e);
            }
        });
    }

    private function claim(string $key, int $ttlSeconds): bool
    {
        $threshold = now()->subSeconds($ttlSeconds);
        $claimed = DB::table('maintenance_states')
            ->where('key', $key)
            ->where('last_run_at', '<=', $threshold)
            ->update([
                'last_run_at' => now(),
                'updated_at' => now(),
            ]);
        if ($claimed === 1) return true;

        try {
            return DB::table('maintenance_states')->insert([
                'key' => $key,
                'last_run_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException) {
            // Another request inserted or already holds the current window.
            return false;
        }
    }
}
