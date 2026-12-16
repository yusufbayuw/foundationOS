<?php

namespace Tests\Tenant;

use App\Models\Permission;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Modules\Core\Filament\Resources\Organizations\Pages\EditOrganization;
use Modules\Core\Filament\Resources\Organizations\RelationManagers\ViolationTypesRelationManager as OrganizationViolationTypesRelationManager;
use Modules\Core\Filament\Resources\Tenants\Pages\EditTenant;
use Modules\Core\Filament\Resources\Tenants\RelationManagers\ViolationTypesRelationManager as TenantViolationTypesRelationManager;
use Modules\Core\Models\Organization;
use Modules\Core\Models\User;
use Modules\School\Filament\Resources\ViolationTypes\Pages\CreateViolationType;
use Modules\School\Filament\Resources\ViolationTypes\Pages\EditViolationType;
use Modules\School\Models\ViolationType;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BootstrapsFilamentAdmin;
use Tests\Concerns\CreatesTenantForTests;
use Tests\TestCase;

class ViolationTypeOwnershipTest extends TestCase
{
    use BootstrapsFilamentAdmin;
    use CreatesTenantForTests;
    use LazilyRefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownFilamentAdmin();

        parent::tearDown();
    }

    public function test_create_uses_the_active_tenant_and_requires_a_matching_organization_when_selected(): void
    {
        $other = $this->makeTenantContext();
        $active = $this->bootstrapFilamentAdmin(['core', 'school']);

        $form = Livewire::test(CreateViolationType::class)
            ->fillForm([
                'tenant_id' => $other['tenant']->id,
                'organization_id' => $other['organization']->id,
                'code' => 'TEST-TYPE',
                'name' => 'Test Violation Type',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['organization_id']);

        $this->assertDatabaseMissing('violation_types', ['code' => 'TEST-TYPE']);

        $form->set('data.organization_id', $active['organization']->id)
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('violation_types', [
            'code' => 'TEST-TYPE',
            'tenant_id' => $active['tenant']->id,
            'organization_id' => $active['organization']->id,
        ]);
    }

    public function test_edit_keeps_the_existing_tenant_and_can_clear_the_organization(): void
    {
        $other = $this->makeTenantContext();
        $active = $this->bootstrapFilamentAdmin(['core', 'school']);
        $record = ViolationType::query()->create([
            'tenant_id' => $active['tenant']->id,
            'organization_id' => $active['organization']->id,
            'code' => 'TEST-TYPE',
            'name' => 'Test Violation Type',
        ]);

        $form = Livewire::test(EditViolationType::class, ['record' => $record->getRouteKey()])
            ->fillForm([
                'tenant_id' => $other['tenant']->id,
                'organization_id' => $other['organization']->id,
                'name' => 'Updated Violation Type',
            ])
            ->call('save')
            ->assertHasFormErrors(['organization_id']);

        $record->refresh();
        $this->assertSame('Test Violation Type', $record->name);
        $this->assertSame($active['organization']->id, $record->organization_id);

        $form->set('data.organization_id', null)
            ->call('save')
            ->assertHasNoFormErrors();

        $record->refresh();
        $this->assertSame($active['tenant']->id, $record->tenant_id);
        $this->assertNull($record->organization_id);
        $this->assertSame('Updated Violation Type', $record->name);
    }

    public function test_edit_can_keep_only_its_already_linked_archived_organization(): void
    {
        $active = $this->bootstrapFilamentAdmin(['core', 'school']);
        $linked = $active['organization'];
        $linked->update(['name' => 'Linked archived school']);

        $replacement = Organization::query()->create([
            'tenant_id' => $active['tenant']->id,
            'code' => 'active-replacement',
            'name' => 'Active replacement school',
        ]);
        $unlinked = Organization::query()->create([
            'tenant_id' => $active['tenant']->id,
            'code' => 'unlinked-archived',
            'name' => 'Unlinked archived school',
        ]);
        $record = ViolationType::query()->create([
            'tenant_id' => $active['tenant']->id,
            'organization_id' => $linked->id,
            'code' => 'HISTORICAL-TYPE',
            'name' => 'Historical violation type',
        ]);

        $linked->delete();
        $unlinked->delete();

        $edit = Livewire::test(EditViolationType::class, ['record' => $record->getRouteKey()])
            ->assertSee('Linked archived school')
            ->assertDontSee('Unlinked archived school')
            ->fillForm(['name' => 'Updated historical type'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('violation_types', [
            'id' => $record->id,
            'name' => 'Updated historical type',
            'organization_id' => $linked->id,
        ]);

        $edit->set('data.organization_id', $unlinked->id)
            ->call('save')
            ->assertHasFormErrors(['organization_id']);
        $edit->set('data.organization_id', $replacement->id)
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertEquals($replacement->id, $record->refresh()->organization_id);

        Livewire::test(CreateViolationType::class)
            ->assertDontSee('Linked archived school')
            ->fillForm([
                'organization_id' => $linked->id,
                'code' => 'NEW-HISTORICAL-TYPE',
                'name' => 'New historical violation type',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['organization_id']);
        $this->assertDatabaseMissing('violation_types', ['code' => 'NEW-HISTORICAL-TYPE']);
    }

    public function test_authorized_tenant_user_can_create_and_edit_only_owned_violation_types(): void
    {
        $other = $this->makeTenantContext();
        $foreign = ViolationType::query()->create([
            'tenant_id' => $other['tenant']->id,
            'organization_id' => $other['organization']->id,
            'code' => 'FOREIGN-TYPE',
            'name' => 'Foreign Violation Type',
        ]);
        $active = $this->bootstrapFilamentAdmin(['core', 'school']);
        $actor = User::query()->findOrFail($active['tenant']->created_by);

        $this->assertFalse($actor->isGlobalSuperAdmin());
        $this->assertTrue($actor->canAccessTenant($active['tenant']));
        $this->assertFalse($actor->canAccessTenant($other['tenant']));

        $registrar = app(PermissionRegistrar::class);
        $previousTeam = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($active['tenant']->id);

        try {
            foreach (['ViewAny:ViolationType', 'View:ViolationType', 'Create:ViolationType', 'Update:ViolationType'] as $ability) {
                $actor->givePermissionTo(Permission::firstOrCreate([
                    'name' => $ability,
                    'guard_name' => 'web',
                ]));
            }
            $registrar->forgetCachedPermissions();
            $this->actingAs($actor);
            $this->assertTrue($actor->can('Create:ViolationType'));
            $this->assertTrue($actor->can('Update:ViolationType'));

            $form = Livewire::test(CreateViolationType::class)
                ->fillForm([
                    'tenant_id' => $other['tenant']->id,
                    'organization_id' => $other['organization']->id,
                    'code' => 'TENANT-TYPE',
                    'name' => 'Tenant Violation Type',
                    'is_active' => true,
                ])
                ->call('create')
                ->assertHasFormErrors(['organization_id']);

            $this->assertDatabaseMissing('violation_types', ['code' => 'TENANT-TYPE']);

            $form->set('data.organization_id', $active['organization']->id)
                ->call('create')
                ->assertHasNoFormErrors();

            $record = ViolationType::query()->where('code', 'TENANT-TYPE')->sole();
            $this->assertEquals($active['tenant']->id, $record->tenant_id);
            $this->assertEquals($active['organization']->id, $record->organization_id);

            $edit = Livewire::test(EditViolationType::class, ['record' => $record->getRouteKey()])
                ->fillForm([
                    'tenant_id' => $other['tenant']->id,
                    'organization_id' => $other['organization']->id,
                    'name' => 'Updated Tenant Type',
                ])
                ->call('save')
                ->assertHasFormErrors(['organization_id']);

            $this->assertDatabaseHas('violation_types', [
                'id' => $record->id,
                'name' => 'Tenant Violation Type',
                'organization_id' => $active['organization']->id,
                'tenant_id' => $active['tenant']->id,
            ]);

            $edit->set('data.organization_id', null)
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertDatabaseHas('violation_types', [
                'id' => $record->id,
                'name' => 'Updated Tenant Type',
                'organization_id' => null,
                'tenant_id' => $active['tenant']->id,
            ]);

            Livewire::test(EditViolationType::class, ['record' => $foreign->getRouteKey()])
                ->assertStatus(404);

            $this->assertDatabaseHas('violation_types', [
                'id' => $foreign->id,
                'name' => 'Foreign Violation Type',
                'tenant_id' => $other['tenant']->id,
                'organization_id' => $other['organization']->id,
            ]);
        } finally {
            $registrar->setPermissionsTeamId($previousTeam);
            $registrar->forgetCachedPermissions();
        }
    }

    public function test_global_admin_can_edit_violation_types_through_core_relation_managers(): void
    {
        $other = $this->makeTenantContext();
        $active = $this->bootstrapFilamentAdmin(['core', 'school']);
        $record = ViolationType::query()->create([
            'tenant_id' => $active['tenant']->id,
            'organization_id' => $active['organization']->id,
            'code' => 'RELATION-TYPE',
            'name' => 'Relation Type',
        ]);

        foreach ([
            [TenantViolationTypesRelationManager::class, EditTenant::class, $active['tenant']],
            [OrganizationViolationTypesRelationManager::class, EditOrganization::class, $active['organization']],
        ] as $index => [$manager, $page, $owner]) {
            $before = $record->name;
            $after = 'Updated Relation Type '.$index;
            $action = TestAction::make('edit')->table($record);
            $component = Livewire::test($manager, [
                'ownerRecord' => $owner,
                'pageClass' => $page,
            ])->assertCanSeeTableRecords([$record]);

            $component->callAction($action, data: [
                'tenant_id' => $other['tenant']->id,
                'organization_id' => $other['organization']->id,
                'name' => $after,
            ])->assertHasFormErrors(['organization_id']);

            $this->assertDatabaseHas('violation_types', [
                'id' => $record->id,
                'name' => $before,
                'tenant_id' => $active['tenant']->id,
                'organization_id' => $active['organization']->id,
            ]);

            $component->fillForm([
                'organization_id' => $active['organization']->id,
            ])->callMountedAction()
                ->assertHasNoFormErrors();

            $record->refresh();
            $this->assertSame($after, $record->name);
            $this->assertEquals($active['tenant']->id, $record->tenant_id);
            $this->assertEquals($active['organization']->id, $record->organization_id);
        }
    }
}
