<?php

namespace Modules\Workflow\Support;

use App\Support\CurrentTenant;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Workflow\Exceptions\WorkflowAuthorizationException;
use Modules\Workflow\Models\WorkflowInstance;
use Modules\Workflow\Models\WorkflowStep;

class WorkflowActionGuard
{
    public function assertActiveTenantUser(User $user, int|string $tenantId, bool $allowGlobalSuperAdmin = false): User
    {
        $currentTenant = app(CurrentTenant::class);
        $activeTenantId = $currentTenant->id();

        if ($activeTenantId !== null && (string) $activeTenantId !== (string) $tenantId) {
            throw new WorkflowAuthorizationException('Workflow is outside the active tenant.');
        }

        $persistedUser = $user->exists && ! $user->isDirty($user->getKeyName())
            ? User::query()->whereKey($user->getKey())->where('status', 'active')->first()
            : null;

        if ($persistedUser !== null) {
            if ($allowGlobalSuperAdmin && $persistedUser->isGlobalSuperAdmin()) {
                return $persistedUser;
            }

            $tenant = Tenant::query()->find($tenantId);

            if ($tenant !== null && $currentTenant->forTenant($tenant, fn (): bool => $persistedUser->canAccessTenant($tenant))) {
                return $persistedUser;
            }
        }

        throw new WorkflowAuthorizationException('The user does not have active access to the workflow tenant.');
    }

    /**
     * @return list<string>
     */
    public function allowedAdvanceActionNames(WorkflowInstance $instance, ?WorkflowStep $currentStep): array
    {
        $configured = collect($currentStep?->action_schema ?? [])
            ->pluck('name')
            ->filter(fn (mixed $name): bool => is_string($name) && $name !== '')
            ->values()
            ->all();

        $transitionActions = collect(data_get($instance->workflow_snapshot, 'transitions', []))
            ->where('from_step_id', $instance->current_step_id)
            ->pluck('action_name')
            ->filter(fn (mixed $name): bool => is_string($name) && $name !== '')
            ->values()
            ->all();

        return array_values(array_unique(array_merge($configured, $transitionActions)));
    }

    public function isAdvanceActionAllowed(WorkflowInstance $instance, ?WorkflowStep $currentStep, string $actionName): bool
    {
        return in_array($actionName, $this->allowedAdvanceActionNames($instance, $currentStep), true);
    }

    public function assertAdvanceActionAllowed(WorkflowInstance $instance, ?WorkflowStep $currentStep, string $actionName): void
    {
        if (! $this->isAdvanceActionAllowed($instance, $currentStep, $actionName)) {
            throw new WorkflowAuthorizationException(
                "Action [{$actionName}] is not permitted for the current workflow step.",
            );
        }
    }
}
