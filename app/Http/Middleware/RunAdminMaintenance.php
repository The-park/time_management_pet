<?php

namespace App\Http\Middleware;

use App\Services\AdminAuditPruner;
use App\Services\DeferredMaintenance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RunAdminMaintenance
{
    public function __construct(
        private AdminAuditPruner $pruner,
        private DeferredMaintenance $maintenance,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Admin logins and admin data views both trigger the once-daily prune.
        if ($request->user('admin')) {
            $this->maintenance->afterResponse(
                'maintenance:admin-audit-prune:'.now()->toDateString(),
                90000,
                fn () => $this->pruner->prune(90),
            );
        }

        return $response;
    }
}
