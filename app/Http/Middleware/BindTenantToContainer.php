<?php

namespace App\Http\Middleware;

use App\Events\TenantSwitched;
use App\Support\CurrentTenant;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bind the active Filament tenant into the container so non-Filament
 * code paths (jobs dispatched mid-request, observers, services) see it
 * via the CurrentTenant resolver.
 */
class BindTenantToContainer
{
    public function __construct(protected CurrentTenant $currentTenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = null;

        if (class_exists(Filament::class)) {
            try {
                $tenant = Filament::getTenant();
            } catch (\Throwable) {
                // no tenant context available
            }
        }

        if ($tenant === null) {
            return $next($request);
        }

        $previousTenantId = $this->currentTenant->id();
        $newTenantId = $tenant->getKey();
        $userId = auth()->id();
        $sessionKey = $userId !== null && $request->hasSession() ? 'foundationos.last_tenant.'.$userId : null;

        if ($sessionKey !== null) {
            $previousTenantId = $request->session()->get($sessionKey, $previousTenantId);
        }

        return $this->currentTenant->forTenant($tenant, function () use ($request, $next, $previousTenantId, $newTenantId, $userId, $sessionKey): Response {
            try {
                if ($previousTenantId !== $newTenantId) {
                    event(new TenantSwitched(
                        newTenantId: $newTenantId,
                        previousTenantId: $previousTenantId,
                        userId: $userId,
                    ));
                }
            } catch (\Throwable) {
                // Preserve existing best-effort tenant-switch audit behavior.
            }

            if ($sessionKey !== null) {
                $request->session()->put($sessionKey, $newTenantId);
            }

            return $next($request);
        });
    }
}
