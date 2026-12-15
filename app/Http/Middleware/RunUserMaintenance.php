<?php

namespace App\Http\Middleware;

use App\Services\DeferredMaintenance;
use App\Services\GoalLifecycleService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RunUserMaintenance
{
    public function __construct(
        private GoalLifecycleService $lifecycle,
        private DeferredMaintenance $maintenance,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Check again after the controller so a successful login also counts
        // as authenticated activity. Log sync and normal page visits qualify.
        $response = $next($request);
        $user = $request->user();

        if ($user && ($user->status ?? 'active') === 'active') {
            $key = 'maintenance:goals:'.$user->id.':'.now()->format('Y-m-d-H');
            $this->maintenance->afterResponse(
                $key,
                7200,
                fn () => $this->lifecycle->markOverdue($user),
            );
        }

        return $response;
    }
}
