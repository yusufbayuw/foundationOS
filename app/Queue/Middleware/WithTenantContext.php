<?php

namespace App\Queue\Middleware;

use App\Support\CurrentTenant;
use Closure;

/**
 * Job middleware that binds CurrentTenant around the wrapped job's handle()
 * and restores the previous tenant and permission team afterwards.
 */
class WithTenantContext
{
    public function __construct(public int|string|null $tenantId, private bool $bindNullTenant = false) {}

    public function handle(object $job, Closure $next): mixed
    {
        if ($this->tenantId === null && ! $this->bindNullTenant) {
            return $next($job);
        }

        $previousTeamId = getPermissionsTeamId();
        $user = auth()->hasUser() ? auth()->user() : null;

        return app(CurrentTenant::class)->forTenant($this->tenantId, function () use ($job, $next, $previousTeamId, $user): mixed {
            try {
                setPermissionsTeamId($this->tenantId);
                $user?->unsetRelation('roles')->unsetRelation('permissions');

                return $next($job);
            } finally {
                setPermissionsTeamId($previousTeamId);
                $user?->unsetRelation('roles')->unsetRelation('permissions');
            }
        });
    }
}
