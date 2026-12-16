<?php

namespace App\Filament\Imports;

use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Modules\Core\Models\Organization;
use Modules\School\Models\ViolationType;

class ViolationTypeImporter extends BaseModelImporter
{
    protected static ?string $model = ViolationType::class;

    protected function beforeSave(): void
    {
        parent::beforeSave();

        $record = $this->getRecord();
        $organizationId = $record?->getAttribute('organization_id');

        if ($record === null || $organizationId === null) {
            return;
        }

        $organizationId = filter_var(
            preg_replace('/^0+(?=[0-9])/', '', (string) $organizationId),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        if ($organizationId === false || ! Organization::withoutTenantScope()
            ->whereKey($organizationId)
            ->where('tenant_id', $record->getAttribute('tenant_id'))
            ->exists()) {
            throw new RowImportFailedException('The organization must belong to the import tenant.');
        }

        $record->setAttribute('organization_id', $organizationId);
    }
}
