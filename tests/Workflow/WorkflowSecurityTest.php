<?php

namespace Tests\Workflow;

use App\Support\CurrentTenant;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Core\Models\Organization;
use Modules\Core\Models\SubscriptionPlan;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\TenantRole;
use Modules\Core\Models\User;
use Modules\Core\Models\UserTenantRole;
use Modules\Workflow\Contracts\WorkflowEngine;
use Modules\Workflow\Contracts\WorkflowInstanceStarter;
use Modules\Workflow\Enums\WorkflowAssignmentStatus;
use Modules\Workflow\Enums\WorkflowAutomationActionType;
use Modules\Workflow\Enums\WorkflowInstanceStatus;
use Modules\Workflow\Exceptions\WorkflowAuthorizationException;
use Modules\Workflow\Models\Workflow;
use Modules\Workflow\Models\WorkflowInstance;
use Modules\Workflow\Models\WorkflowStep;
use Modules\Workflow\Models\WorkflowTransition;
use Modules\Workflow\Notifications\InternalWorkflowNotification;
use Modules\Workflow\Services\WorkflowAutomatedActionRunner;
use Tests\Support\AllowlistedWorkflowAutomationTestJob;
use Tests\TestCase;

class WorkflowSecurityTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AllowlistedWorkflowAutomationTestJob::reset();
    }

    public function test_engine_rejects_advance_action_not_allowed_for_current_step(): void
    {
        [$tenant, $organization, $user] = $this->makeTenantContext();
        $workflow = $this->makeWorkflow($tenant, $organization, $user);
        $instance = app(WorkflowInstanceStarter::class)->start($workflow, $user);

        $this->expectException(WorkflowAuthorizationException::class);
        $this->expectExceptionMessage('Action [escalate] is not permitted');

        app(WorkflowEngine::class)->advance(
            $instance->fresh(),
            'escalate',
            ['approval_note' => 'Attempting an unauthorized action name.'],
            $user,
        );
    }

    public function test_workflow_actions_require_current_tenant_membership(): void
    {
        [$tenant, $organization, $user] = $this->makeTenantContext();
        $workflow = $this->makeWorkflow($tenant, $organization, $user);
        $foreignTenant = Tenant::factory()->create();
        $foreignUser = User::factory()->create();
        $otherMember = User::factory()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $starter = app(WorkflowInstanceStarter::class);
        $engine = app(WorkflowEngine::class);

        app(CurrentTenant::class)->forTenant($tenant, function () use ($tenant, $workflow, $user, $foreignUser, $otherMember, $superAdmin, $starter, $engine, $foreignTenant): void {
            $membership = $user->userTenantRoles()->where('tenant_id', $tenant->id)->firstOrFail();
            $otherMembership = $membership->replicate();
            $otherMembership->forceFill(['user_id' => $otherMember->id, 'is_primary' => false])->save();

            $assertDenied = function (callable $operation): void {
                try {
                    $operation();
                    $this->fail('An unauthorized workflow mutation was accepted.');
                } catch (WorkflowAuthorizationException $exception) {
                    $this->assertSame('The user does not have active access to the workflow tenant.', $exception->getMessage());
                }
            };

            $assertDenied(fn () => $starter->start($workflow, $foreignUser));
            $assertDenied(fn () => $starter->start($workflow, $user, startedBy: $foreignUser));
            $this->assertSame(0, WorkflowInstance::query()->count());

            $instance = $starter->start($workflow, $user);
            $assignment = $instance->assignments()->firstOrFail();
            $logCount = $instance->logs()->count();
            $actionData = ['approval_note' => 'Valid approval note.'];

            $assertDenied(fn () => $engine->reassign($assignment, $user, $foreignUser));
            $assertDenied(fn () => $engine->reassign($assignment, $user, $superAdmin));

            app(CurrentTenant::class)->forTenant($foreignTenant, function () use ($engine, $assignment, $user, $otherMember): void {
                try {
                    $engine->reassign($assignment, $user, $otherMember);
                    $this->fail('A workflow outside the active tenant was reassigned.');
                } catch (ModelNotFoundException $exception) {
                    $this->assertSame(WorkflowInstance::class, $exception->getModel());
                }
            });

            // A persisted pending assignment is not permission after expiry.
            $membership->update(['expires_at' => now()->subMinute()]);
            $assertDenied(fn () => $engine->advance($instance, 'approve', $actionData, $user));
            $assertDenied(fn () => $engine->cancel($instance, $user));
            $assertDenied(fn () => $engine->returnToStep($instance, (int) $instance->current_step_id, $actionData, $user));
            $assertDenied(fn () => $starter->start($workflow, $user));

            // A stale model's claimed admin flag must not bypass database authorization.
            $staleAdmin = clone $user;
            $staleAdmin->forceFill(['is_super_admin' => true]);
            $assertDenied(fn () => $engine->cancel($instance, $staleAdmin));

            $membership->update(['expires_at' => null]);
            $user->update(['status' => 'inactive']);
            $assertDenied(fn () => $engine->advance($instance, 'approve', $actionData, $user));
            $user->update(['status' => 'active']);

            $this->assertSame(WorkflowInstanceStatus::Running, $instance->fresh()->status);
            $this->assertSame(WorkflowAssignmentStatus::Pending, $assignment->fresh()->status);
            $this->assertSame(1, $instance->assignments()->count());
            $this->assertSame($logCount, $instance->logs()->count());
            $this->assertSame(1, WorkflowInstance::query()->count());

            // Keep the existing reassignment and approval path for real tenant members.
            $replacement = $engine->reassign($assignment, $user, $otherMember);
            $this->assertSame($otherMember->id, $replacement->assigned_to_id);
            $this->assertSame(WorkflowAssignmentStatus::Cancelled, $assignment->fresh()->status);
            $reassignmentLogCount = $instance->logs()->count();

            try {
                $engine->reassign($assignment, $otherMember, $user);
                $this->fail('A cancelled workflow assignment was reassigned.');
            } catch (WorkflowAuthorizationException $exception) {
                $this->assertSame('Only a pending workflow assignment can be reassigned.', $exception->getMessage());
            }

            $this->assertSame(WorkflowAssignmentStatus::Cancelled, $assignment->fresh()->status);
            $this->assertSame(2, $instance->assignments()->count());
            $this->assertSame($reassignmentLogCount, $instance->logs()->count());

            $completed = $engine->advance($instance, 'approve', $actionData, $otherMember);
            $this->assertSame(WorkflowInstanceStatus::Completed, $completed->status);

            // Preserve the explicit existing global-superadmin engine exception.
            $adminInstance = $starter->start($workflow, $superAdmin);
            $this->assertSame(WorkflowInstanceStatus::Cancelled, $engine->cancel($adminInstance, $superAdmin)->status);

            $this->assertSame($tenant->id, app(CurrentTenant::class)->id());
            $this->assertFalse(app(CurrentTenant::class)->forTenant($foreignTenant, fn (): bool => WorkflowInstance::query()->whereKey($instance->id)->exists()));
        });
    }

    public function test_automation_dispatch_job_is_blocked_when_not_allowlisted(): void
    {
        Bus::fake([AllowlistedWorkflowAutomationTestJob::class]);

        [$tenant, $organization, $user] = $this->makeTenantContext();
        $instance = $this->makeInstanceWithAutomation($tenant, $organization, $user, [
            'job_class' => AllowlistedWorkflowAutomationTestJob::class,
        ]);

        config()->set('workflow.allowed_automation_jobs', []);

        app(WorkflowAutomatedActionRunner::class)->run($instance, 'started', [
            'trigger_event' => 'started',
        ]);

        Bus::assertNotDispatched(AllowlistedWorkflowAutomationTestJob::class);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id,
            'action' => 'workflow_automation_skipped',
            'status' => 'failed',
        ]);
    }

    public function test_automation_dispatch_job_runs_only_for_allowlisted_classes(): void
    {
        Bus::fake([AllowlistedWorkflowAutomationTestJob::class]);

        [$tenant, $organization, $user] = $this->makeTenantContext();
        $instance = $this->makeInstanceWithAutomation($tenant, $organization, $user, [
            'job_class' => AllowlistedWorkflowAutomationTestJob::class,
            'payload' => ['source' => 'security-test'],
        ]);

        config()->set('workflow.allowed_automation_jobs', [
            AllowlistedWorkflowAutomationTestJob::class,
        ]);

        app(WorkflowAutomatedActionRunner::class)->run($instance, 'started', [
            'trigger_event' => 'started',
        ]);

        Bus::assertDispatched(AllowlistedWorkflowAutomationTestJob::class);
    }

    public function test_automation_notification_only_targets_tenant_members(): void
    {
        Notification::fake();

        [$tenant, $organization, $user] = $this->makeTenantContext();
        $foreignUser = User::factory()->create();

        $instance = $this->makeInstanceWithAutomation($tenant, $organization, $user, [
            'user_ids' => [$user->id, $foreignUser->id],
            'title' => 'Security scoped notification',
            'body' => 'Only tenant members should receive this.',
        ], WorkflowAutomationActionType::InternalNotification->value);

        app(WorkflowAutomatedActionRunner::class)->run($instance, 'started', [
            'trigger_event' => 'started',
        ]);

        $tenantMember = User::query()->find($user->id);
        $foreignMember = User::query()->find($foreignUser->id);

        Notification::assertSentTo($tenantMember, InternalWorkflowNotification::class);
        Notification::assertNotSentTo($foreignMember, InternalWorkflowNotification::class);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function makeInstanceWithAutomation(
        Tenant $tenant,
        Organization $organization,
        User $user,
        array $config,
        string $actionType = 'dispatch_job',
    ): WorkflowInstance {
        $workflow = $this->makeWorkflow($tenant, $organization, $user);
        $instance = app(WorkflowInstanceStarter::class)->start($workflow, $user);
        $snapshot = $instance->workflow_snapshot ?? [];

        $snapshot['automated_actions'] = [[
            'action_type' => $actionType,
            'trigger_event' => 'started',
            'is_active' => true,
            'sort_order' => 1,
            'config' => $config,
        ]];

        $instance->forceFill(['workflow_snapshot' => $snapshot])->save();

        return $instance->fresh();
    }

    protected function makeWorkflow(Tenant $tenant, Organization $organization, User $user): Workflow
    {
        $workflow = Workflow::create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'code' => 'security-flow-'.Str::random(4),
            'name' => 'Security Flow',
            'module' => 'Procurement',
            'subject_type' => 'Modules\\Procurement\\Models\\PurchaseRequisition',
            'trigger_mode' => 'manual',
            'version' => 1,
            'status' => 'active',
            'is_active' => true,
            'published_at' => now(),
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);

        $start = WorkflowStep::create([
            'workflow_id' => $workflow->id,
            'uuid' => (string) Str::uuid(),
            'code' => 'manager_approval',
            'name' => 'Manager Approval',
            'step_type' => 'approval',
            'assignee_type' => 'user',
            'assignee_value' => (string) $user->id,
            'form_schema' => [
                [
                    'name' => 'approval_note',
                    'label' => 'Approval Note',
                    'type' => 'textarea',
                    'required' => true,
                    'validation' => ['min:10'],
                ],
            ],
            'action_schema' => [
                ['name' => 'approve', 'label' => 'Approve'],
            ],
            'is_initial' => true,
            'is_terminal' => false,
            'sort_order' => 1,
        ]);

        $end = WorkflowStep::create([
            'workflow_id' => $workflow->id,
            'uuid' => (string) Str::uuid(),
            'code' => 'completed',
            'name' => 'Completed',
            'step_type' => 'end',
            'is_terminal' => true,
            'sort_order' => 2,
        ]);

        WorkflowTransition::create([
            'workflow_id' => $workflow->id,
            'from_step_id' => $start->id,
            'to_step_id' => $end->id,
            'action_name' => 'approve',
            'rule_type' => 'json_logic',
            'priority' => 10,
            'is_default' => true,
        ]);

        return $workflow;
    }

    /**
     * @return array{0: Tenant, 1: Organization, 2: User}
     */
    protected function makeTenantContext(): array
    {
        $plan = SubscriptionPlan::create([
            'code' => 'security-plan',
            'name' => 'Security Plan',
            'included_modules' => ['core', 'workflow'],
        ]);

        $user = User::factory()->create();

        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'code' => 'tenant-security-'.Str::random(4),
            'name' => 'Security Tenant',
            'subscription_plan_id' => $plan->id,
            'created_by' => $user->id,
        ]);

        $organization = Organization::create([
            'tenant_id' => $tenant->id,
            'code' => 'org-security',
            'name' => 'Security Organization',
        ]);

        $tenantRole = TenantRole::create([
            'tenant_id' => $tenant->id,
            'name' => 'Member',
            'slug' => 'member',
            'permissions' => ['*'],
            'is_default' => true,
        ]);

        UserTenantRole::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'tenant_role_id' => $tenantRole->id,
            'assigned_by' => $user->id,
            'is_primary' => true,
        ]);

        return [$tenant, $organization, $user];
    }
}
