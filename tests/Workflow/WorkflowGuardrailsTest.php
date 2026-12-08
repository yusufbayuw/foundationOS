<?php

namespace Tests\Workflow;

use App\Support\CurrentTenant;
use Filament\Facades\Filament;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Campus\Models\Thesis;
use Modules\Core\Models\Organization;
use Modules\Core\Models\SubscriptionPlan;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\TenantRole;
use Modules\Core\Models\User;
use Modules\Core\Models\UserTenantRole;
use Modules\Employee\Models\LeaveRequest;
use Modules\Employee\Models\SalarySlip;
use Modules\Finance\Filament\Resources\Budgets\Pages\ViewBudget;
use Modules\Finance\Filament\Resources\Budgets\RelationManagers\WorkflowInstancesRelationManager;
use Modules\Finance\Models\Budget;
use Modules\Finance\Models\ChartOfAccount;
use Modules\Inventory\Enums\StockAdjustmentReason;
use Modules\Inventory\Models\StockAdjustment;
use Modules\Inventory\Models\Warehouse;
use Modules\Procurement\Models\PurchaseOrder;
use Modules\Procurement\Models\PurchaseRequisition;
use Modules\School\Models\StudentGrade;
use Modules\Workflow\Contracts\WorkflowAssigneeResolver;
use Modules\Workflow\Contracts\WorkflowDynamicAssigneeResolver;
use Modules\Workflow\Contracts\WorkflowInstanceStarter;
use Modules\Workflow\Enums\WorkflowDefinitionStatus;
use Modules\Workflow\Events\WorkflowStarted;
use Modules\Workflow\Exceptions\WorkflowAuthorizationException;
use Modules\Workflow\Exceptions\WorkflowConfigurationException;
use Modules\Workflow\Listeners\RunWorkflowAutomatedActions;
use Modules\Workflow\Models\Workflow;
use Modules\Workflow\Models\WorkflowInstance;
use Modules\Workflow\Models\WorkflowStep;
use Modules\Workflow\Services\WorkflowAutomatedActionRunner;
use Tests\TestCase;

class WorkflowGuardrailsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_custom_resolver_must_be_whitelisted_and_can_resolve_users(): void
    {
        [$tenant, $organization, $requester] = $this->makeTenantContext();
        $resolverTarget = $this->makeTenantUser($tenant, $organization, 'Resolver Target');
        $workflow = $this->makeWorkflow($tenant, $organization, $requester);

        config()->set('workflow.allowed_assignee_resolvers', [TestWorkflowDynamicResolver::class]);

        $step = WorkflowStep::query()->create([
            'workflow_id' => $workflow->id,
            'uuid' => (string) Str::uuid(),
            'code' => 'custom_route',
            'name' => 'Custom Route',
            'step_type' => 'approval',
            'assignee_type' => 'resolver',
            'assignee_value' => TestWorkflowDynamicResolver::class,
            'assignee_config' => ['user_id' => $resolverTarget->id],
            'form_schema' => [],
            'action_schema' => [],
            'is_initial' => true,
            'sort_order' => 1,
        ]);

        $requisition = $this->makePurchaseRequisition($tenant, $requester, 5000000);
        $instance = app(WorkflowInstanceStarter::class)->start($workflow, $requester, $requisition->workflowContext(), $requisition, $requester);

        $resolvedUsers = app(WorkflowAssigneeResolver::class)->resolveUsers($instance, $step);

        $this->assertCount(1, $resolvedUsers);
        $this->assertTrue($resolvedUsers->first()->is($resolverTarget));

        // Existing FQCN records and newly created workflow instances remain readable.
        $this->assertSame(PurchaseRequisition::class, $instance->subject_type);
        $this->assertTrue($instance->fresh(['subject'])->subject->is($requisition));
        $this->assertTrue($instance->fresh()->subject->is($requisition));
        $this->assertTrue($requisition->workflowInstances()->whereKey($instance->id)->exists());
        $this->assertSame('submitted', $requisition->fresh()->status);
        $this->assertTrue(Relation::requiresMorphMap());

        foreach ([PurchaseRequisition::class, LeaveRequest::class, SalarySlip::class, StudentGrade::class, Thesis::class, Budget::class, StockAdjustment::class, PurchaseOrder::class] as $subjectClass) {
            $this->assertSame($subjectClass, Model::getActualClassNameForMorph($subjectClass));
        }

        foreach (['budget' => Budget::class, 'stock_adjustment' => StockAdjustment::class, 'purchase_order' => PurchaseOrder::class] as $alias => $subjectClass) {
            $this->assertSame($subjectClass, Model::getActualClassNameForMorph($alias));
            $this->assertSame($alias, (new $subjectClass)->getMorphClass());
        }

        // Registered subject types still require a matching definition and tenant.
        $foreignUser = User::factory()->create();
        $foreignTenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'foreign-'.Str::lower(Str::random(6)),
            'name' => 'Foreign Tenant',
            'subscription_plan_id' => $tenant->subscription_plan_id,
            'created_by' => $foreignUser->id,
        ]);
        $foreignRequisition = $this->makePurchaseRequisition($foreignTenant, $foreignUser, 5000000);
        $reassignedSubject = clone $foreignRequisition;
        $reassignedSubject->tenant_id = $tenant->id;
        $instanceCount = WorkflowInstance::query()->count();
        $starter = app(WorkflowInstanceStarter::class);

        foreach ([
            [$foreignRequisition, WorkflowAuthorizationException::class, 'Workflow subject is outside the workflow tenant or is not persisted.'],
            [$organization, WorkflowConfigurationException::class, 'Workflow subject does not match the definition.'],
            [$requisition->replicate(), WorkflowAuthorizationException::class, 'Workflow subject is outside the workflow tenant or is not persisted.'],
            [$reassignedSubject, WorkflowAuthorizationException::class, 'Workflow subject is outside the workflow tenant or is not persisted.'],
        ] as [$invalidSubject, $exceptionClass, $message]) {
            try {
                $starter->start($workflow, $requester, [], $invalidSubject, $requester);
                $this->fail('An invalid workflow subject was accepted.');
            } catch (WorkflowAuthorizationException|WorkflowConfigurationException $exception) {
                $this->assertInstanceOf($exceptionClass, $exception);
                $this->assertSame($message, $exception->getMessage());
            }
            $this->assertSame($instanceCount, WorkflowInstance::query()->count());
        }

        try {
            app(CurrentTenant::class)->forTenant($foreignTenant, fn () => $starter->start($workflow, $requester, [], $requisition, $requester));
            $this->fail('A workflow from another active tenant was accepted.');
        } catch (WorkflowAuthorizationException $exception) {
            $this->assertSame('Workflow is outside the active tenant.', $exception->getMessage());
        }
        $this->assertSame($instanceCount, WorkflowInstance::query()->count());
        $this->assertSame('draft', $foreignRequisition->fresh()->status);

        // Queued automation binds the persisted event tenant, even when a
        // reused worker/synchronous dispatch has another tenant and team.
        $observed = [];
        $runner = $this->createMock(WorkflowAutomatedActionRunner::class);
        $runner->expects($this->once())->method('run')->willReturnCallback(
            function (WorkflowInstance $actual, string $trigger, array $context) use (&$observed): void {
                $observed = [app(CurrentTenant::class)->id(), (int) getPermissionsTeamId(), $actual->getKey(), $trigger, $context['actor_id']];
            },
        );
        $previousTeamId = getPermissionsTeamId();

        try {
            setPermissionsTeamId($foreignTenant->id);
            app(CurrentTenant::class)->forTenant($foreignTenant, function () use ($runner, $instance, $requester, $foreignTenant): void {
                (new RunWorkflowAutomatedActions($runner))->handle(new WorkflowStarted($instance, $requester));

                $this->assertSame($foreignTenant->id, app(CurrentTenant::class)->id());
                $this->assertSame($foreignTenant->id, (int) getPermissionsTeamId());
            });
        } finally {
            setPermissionsTeamId($previousTeamId);
        }

        $this->assertSame([$tenant->id, $tenant->id, $instance->id, 'started', $requester->id], $observed);

        // Unknown model classes must not get a persisted workflow instance.
        $unregistered = SubscriptionPlan::query()->findOrFail($tenant->subscription_plan_id);
        $count = WorkflowInstance::query()->count();
        try {
            app(WorkflowInstanceStarter::class)->start($workflow, $requester, [], $unregistered, $requester);
            $this->fail('An unregistered workflow subject was accepted.');
        } catch (WorkflowConfigurationException $exception) {
            $this->assertSame('Workflow subject type is not registered.', $exception->getMessage());
        }
        $this->assertSame($count, WorkflowInstance::query()->count());

        $this->expectException(ClassMorphViolationException::class);
        Model::getActualClassNameForMorph(SubscriptionPlan::class);
    }

    public function test_budget_and_stock_adjustment_show_both_workflow_subject_encodings(): void
    {
        [$tenant, $organization, $requester] = $this->makeTenantContext();
        $account = ChartOfAccount::query()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'code' => '5000',
            'name' => 'Expense',
        ]);
        $budget = Budget::query()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'chart_of_account_id' => $account->id,
            'fiscal_year' => '2026',
            'name' => 'Test Budget',
            'code' => 'BUD-001',
            'allocated_amount' => 100000,
            'remaining_amount' => 100000,
        ]);
        $warehouse = Warehouse::query()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'code' => 'WH-001',
            'name' => 'Test Warehouse',
        ]);
        $adjustment = StockAdjustment::query()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'warehouse_id' => $warehouse->id,
            'adjustment_number' => 'ADJ-001',
            'reason' => StockAdjustmentReason::CountVariance,
        ]);

        $definition = $this->makeWorkflow($tenant, $organization, $requester);
        $foreignTenant = Tenant::factory()->create();
        $foreignDefinition = $definition->replicate();
        $foreignDefinition->forceFill([
            'tenant_id' => $foreignTenant->id,
            'organization_id' => null,
            'code' => 'foreign-history',
        ])->save();

        foreach ([$budget, $adjustment] as $subject) {
            $workflow = $definition->replicate();
            $workflow->forceFill([
                'code' => $subject->getMorphClass().'-history',
                'subject_type' => $subject::class,
            ])->save();

            $attributes = [
                'tenant_id' => $tenant->id,
                'organization_id' => $organization->id,
                'workflow_id' => $workflow->id,
                'workflow_version' => 1,
                'workflow_snapshot' => ['workflow' => ['id' => $workflow->id]],
                'requester_id' => $requester->id,
                'subject_id' => $subject->getKey(),
                'started_at' => now(),
            ];

            $legacy = WorkflowInstance::query()->create($attributes + [
                'subject_type' => $subject->getMorphClass(),
                'status' => 'running',
            ]);
            $current = WorkflowInstance::query()->create($attributes + [
                'subject_type' => $subject::class,
                'status' => 'completed',
            ]);
            // Same numeric subject ID is not sufficient to identify the model.
            WorkflowInstance::query()->create($attributes + [
                'subject_type' => PurchaseRequisition::class,
            ]);
            WorkflowInstance::withoutTenantScope()->create(array_replace($attributes, [
                'tenant_id' => $foreignTenant->id,
                'organization_id' => null,
                'workflow_id' => $foreignDefinition->id,
                'subject_type' => $subject::class,
            ]));

            app(CurrentTenant::class)->forTenant($tenant, function () use ($subject, $legacy, $current): void {
                $expected = [$legacy->id, $current->id];
                $this->assertEqualsCanonicalizing($expected, $subject->workflowInstances()->pluck('id')->all());
                $this->assertEqualsCanonicalizing($expected, $subject->fresh(['workflowInstances'])->workflowInstances->modelKeys());
                $this->assertSame(2, (int) $subject::query()->withCount('workflowInstances')->findOrFail($subject->getKey())->workflow_instances_count);
                $this->assertTrue($legacy->fresh(['subject'])->subject->is($subject));
                $this->assertTrue($current->fresh(['subject'])->subject->is($subject));

                $unsaved = $subject->workflowInstances()->make();
                $this->assertSame($subject->getKey(), $unsaved->subject_id);
                $this->assertSame($subject->getMorphClass(), $unsaved->subject_type);

                if ($subject instanceof Budget) {
                    $actor = User::factory()->superAdmin()->create();
                    Filament::setCurrentPanel('admin');
                    $this->actingAs($actor);
                    Filament::setTenant($subject->tenant);

                    try {
                        Livewire::withoutLazyLoading()->test(WorkflowInstancesRelationManager::class, [
                            'ownerRecord' => $subject,
                            'pageClass' => ViewBudget::class,
                        ])
                            ->assertCanSeeTableRecords([$legacy, $current])
                            ->assertTableActionExists('view');

                        // Only the legacy-encoded instance is running. The
                        // existing action must open it instead of offering a restart.
                        Livewire::test(ViewBudget::class, ['record' => $subject->getRouteKey()])
                            ->assertActionVisible('openWorkflow')
                            ->assertActionHidden('startWorkflow');
                    } finally {
                        Filament::setTenant(null);
                    }
                }
            });
        }
    }

    public function test_procurement_setup_command_rejects_approver_outside_tenant_scope(): void
    {
        [$tenant, $organization, $requester] = $this->makeTenantContext();
        $manager = $this->makeTenantUser($tenant, $organization, 'Tenant Manager');
        $outsider = User::query()->create([
            'name' => 'Outside Finance',
            'email' => 'outside-finance-'.Str::lower(Str::random(6)).'@example.com',
            'password' => 'password',
        ]);

        $this->artisan('fos:workflow:setup-procurement-pilot', [
            'tenant' => $tenant->id,
            '--organization' => $organization->id,
            '--manager' => $manager->id,
            '--finance' => $outsider->id,
        ])->assertFailed();
    }

    protected function makeWorkflow(Tenant $tenant, Organization $organization, User $actor): Workflow
    {
        return Workflow::query()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'code' => 'workflow-guardrails',
            'name' => 'Workflow Guardrails',
            'module' => 'Workflow',
            'subject_type' => PurchaseRequisition::class,
            'trigger_mode' => 'manual',
            'version' => 1,
            'status' => WorkflowDefinitionStatus::Active,
            'is_active' => true,
            'published_at' => now(),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
    }

    protected function makePurchaseRequisition(Tenant $tenant, User $requester, float $amount): PurchaseRequisition
    {
        return PurchaseRequisition::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $requester->id,
            'requested_by' => $requester->id,
            'request_number' => 'PR-'.strtoupper(Str::random(8)),
            'request_date' => now()->toDateString(),
            'required_date' => now()->addDays(5)->toDateString(),
            'priority' => 'medium',
            'justification' => 'Workflow guardrails procurement request.',
            'total_items' => 2,
            'total_estimated_amount' => $amount,
            'status' => 'draft',
        ]);
    }

    protected function makeTenantContext(): array
    {
        $plan = SubscriptionPlan::query()->create([
            'code' => 'workflow-guardrails-plan',
            'name' => 'Workflow Guardrails Plan',
            'included_modules' => ['core', 'workflow', 'procurement'],
        ]);

        $requester = User::query()->create([
            'name' => 'Workflow Guardrails Requester',
            'email' => 'workflow-guardrails-'.Str::lower(Str::random(6)).'@example.com',
            'password' => 'password',
        ]);

        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'tenant-guardrails-'.Str::lower(Str::random(5)),
            'name' => 'Workflow Guardrails Tenant',
            'subscription_plan_id' => $plan->id,
            'created_by' => $requester->id,
        ]);

        $organization = Organization::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'org-guardrails-'.Str::lower(Str::random(4)),
            'name' => 'Workflow Guardrails Organization',
        ]);

        $role = TenantRole::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Workflow Tenant User',
            'slug' => 'workflow-tenant-user',
            'permissions' => ['*'],
            'is_default' => true,
        ]);

        UserTenantRole::query()->create([
            'user_id' => $requester->id,
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'tenant_role_id' => $role->id,
            'assigned_by' => $requester->id,
            'assigned_at' => now(),
            'is_primary' => true,
        ]);

        return [$tenant, $organization, $requester];
    }

    protected function makeTenantUser(Tenant $tenant, Organization $organization, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::lower(Str::random(6)).'@example.com',
            'password' => 'password',
        ]);

        $role = TenantRole::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'slug' => 'tenant-member',
        ], [
            'name' => 'Tenant Member',
            'permissions' => ['*'],
            'is_default' => false,
        ]);

        UserTenantRole::query()->create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'tenant_role_id' => $role->id,
            'assigned_by' => $user->id,
            'assigned_at' => now(),
            'is_primary' => false,
        ]);

        return $user;
    }
}

class TestWorkflowDynamicResolver implements WorkflowDynamicAssigneeResolver
{
    public function resolve(WorkflowInstance $instance, WorkflowStep $step): Collection
    {
        $userId = (int) data_get($step->assignee_config, 'user_id');
        $user = User::query()->find($userId);

        return $user ? collect([$user]) : collect();
    }
}
