<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

class DeferredMaintenance
{
    /** Run at most once per cache-key window, after the HTTP response. */
    public function afterResponse(string $key, int $ttlSeconds, Closure $task): void
    {
        try {
            if (! Cache::add($key, true, $ttlSeconds)) return;
        } catch (Throwable $e) {
            report($e);
            return;
        }

        app()->terminating(function () use ($key, $task) {
            try {
                $task();
            } catch (Throwable $e) {
                // Allow the next user/admin request to retry a failed task.
                Cache::forget($key);
                report($e);
            }
        });
    }
}
