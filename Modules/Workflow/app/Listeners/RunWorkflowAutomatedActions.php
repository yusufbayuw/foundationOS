<?php

namespace Modules\Workflow\Listeners;

use App\Exceptions\MissingTenantContextException;
use App\Queue\Middleware\WithTenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Workflow\Enums\WorkflowInstanceStatus;
use Modules\Workflow\Events\WorkflowAdvanced;
use Modules\Workflow\Events\WorkflowCancelled;
use Modules\Workflow\Events\WorkflowReturned;
use Modules\Workflow\Events\WorkflowSlaBreached;
use Modules\Workflow\Events\WorkflowStarted;
use Modules\Workflow\Models\WorkflowInstance;
use Modules\Workflow\Services\WorkflowAutomatedActionRunner;
use Throwable;

class RunWorkflowAutomatedActions implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly WorkflowAutomatedActionRunner $runner) {}

    public function handle(object $event): void
    {
        // Bind from the event at execution time, including already queued
        // listeners. Setting a tenant property inside handle() is too late.
        $instance = $event->instance ?? null;
        $tenantId = $instance instanceof WorkflowInstance ? $instance->getAttribute('tenant_id') : null;

        if (! $instance instanceof WorkflowInstance || ! $instance->exists || ! is_numeric($tenantId) || (int) $tenantId <= 0) {
            throw new MissingTenantContextException(WorkflowInstance::class);
        }

        (new WithTenantContext((int) $tenantId))->handle($event, function () use ($event): void {
            try {
                $this->runForEvent($event);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    protected function runForEvent(object $event): void
    {
        $instance = WorkflowInstance::query()->findOrFail($event->instance->getKey());

        match (true) {
            $event instanceof WorkflowStarted => $this->runner->run($instance, 'started', [
                'actor_id' => $event->actor->getKey(),
                'trigger_event' => 'started',
            ]),
            $event instanceof WorkflowAdvanced => $this->runAdvanced($instance, $event),
            $event instanceof WorkflowCancelled => $this->runner->run($instance, 'cancelled', [
                'actor_id' => $event->actor->getKey(),
                'trigger_event' => 'cancelled',
            ]),
            $event instanceof WorkflowReturned => $this->runner->run($instance, 'returned', [
                'actor_id' => $event->actor->getKey(),
                'trigger_event' => 'returned',
            ]),
            $event instanceof WorkflowSlaBreached => $this->runner->run($instance, 'sla_breached', [
                'trigger_event' => 'sla_breached',
            ]),
            default => null,
        };
    }

    protected function runAdvanced($instance, WorkflowAdvanced $event): void
    {
        $baseContext = [
            'actor_id' => $event->actor->getKey(),
            'transition_id' => $event->transition->getKey(),
        ];

        $this->runner->run($instance, 'advanced', $baseContext + ['trigger_event' => 'advanced']);

        if ($instance->status === WorkflowInstanceStatus::Completed) {
            $this->runner->run($instance, 'completed', $baseContext + ['trigger_event' => 'completed']);
        }

        if ($instance->status === WorkflowInstanceStatus::Rejected) {
            $this->runner->run($instance, 'rejected', $baseContext + ['trigger_event' => 'rejected']);
        }
    }
}
