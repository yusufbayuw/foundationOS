<?php

namespace Tests\ImportExport;

use App\Filament\Imports\ViolationTypeImporter;
use Filament\Actions\Imports\Jobs\ImportCsv;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Tests\TestCase;

class ViolationTypeImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_csv_import_accepts_only_organizations_in_the_import_tenant(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'code' => 'violation-import',
            'name' => 'Violation Import Tenant',
        ]);
        $otherTenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'code' => 'violation-import-other',
            'name' => 'Other Tenant',
        ]);
        $local = Organization::create([
            'tenant_id' => $tenant->id,
            'code' => 'violation-local',
            'name' => 'Local Organization',
        ]);
        $foreign = Organization::create([
            'tenant_id' => $otherTenant->id,
            'code' => 'violation-foreign',
            'name' => 'Other Organization',
        ]);
        $deleted = Organization::create([
            'tenant_id' => $tenant->id,
            'code' => 'violation-deleted',
            'name' => 'Archived Organization',
        ]);
        $deleted->delete();

        $rows = [
            ['code' => 'local', 'name' => 'Organization type', 'organization_id' => (string) $local->id],
            ['code' => 'tenant', 'name' => 'Tenant-wide type', 'organization_id' => ''],
            ['code' => 'foreign', 'name' => 'Other tenant type', 'organization_id' => (string) $foreign->id],
            ['code' => 'deleted', 'name' => 'Archived organization type', 'organization_id' => (string) $deleted->id],
        ];
        $import = Import::query()->create([
            'user_id' => User::factory()->create()->id,
            'file_name' => 'violation-types.csv',
            'file_path' => 'violation-types.csv',
            'importer' => ViolationTypeImporter::class,
            'total_rows' => count($rows),
        ]);

        $job = new ImportCsv(
            $import,
            $rows,
            ['code' => 'code', 'name' => 'name', 'organization_id' => 'organization_id'],
            ['tenant_id' => $tenant->id],
        );
        $job->handle();

        $this->assertSame(4, $import->processed_rows);
        $this->assertSame(2, $import->successful_rows);
        $this->assertDatabaseHas('violation_types', [
            'code' => 'local',
            'tenant_id' => $tenant->id,
            'organization_id' => $local->id,
        ]);
        $this->assertDatabaseHas('violation_types', [
            'code' => 'tenant',
            'tenant_id' => $tenant->id,
            'organization_id' => null,
        ]);
        $this->assertDatabaseMissing('violation_types', ['code' => 'foreign']);
        $this->assertDatabaseMissing('violation_types', ['code' => 'deleted']);
        $this->assertSame(
            ['The organization must belong to the import tenant.', 'The organization must belong to the import tenant.'],
            $import->failedRows()->pluck('validation_error')->all(),
        );
    }
}
