<?php

namespace Modules\School\Filament\Resources\ViolationTypes\Schemas;

use App\Scopes\TenantScope;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;
use Modules\Core\Filament\Support\TenantField;
use Modules\Core\Models\Organization;
use Modules\Core\Support\FilamentUi;
use Modules\School\Models\ViolationType;

class ViolationTypeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(FilamentUi::text('General Information'))
                    ->columns(2)
                    ->schema([
                        TenantField::make()
                            ->dehydrateStateUsing(fn (?ViolationType $record): int|string|null => self::tenantId($record)),
                        Select::make('organization_id')
                            ->label(FilamentUi::field('organization_id'))
                            ->relationship(
                                'organization',
                                'name',
                                fn (Builder $query, ?ViolationType $record): Builder => $query
                                    ->withoutGlobalScope(TenantScope::class)
                                    ->withTrashed()
                                    ->where($query->qualifyColumn('tenant_id'), self::tenantId($record))
                                    ->where(self::activeOrLinkedOrganization($record)),
                            )
                            ->rules(fn (?ViolationType $record): array => [
                                'integer',
                                Rule::exists(Organization::class, 'id')
                                    ->where('tenant_id', self::tenantId($record))
                                    ->where(self::activeOrLinkedOrganization($record)),
                            ]),
                        TextInput::make('code')
                            ->label(FilamentUi::field('code'))
                            ->required(),
                        TextInput::make('name')
                            ->label(FilamentUi::field('name'))
                            ->required(),
                    ]),

                Section::make(FilamentUi::text('Classification'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('category')
                            ->label(FilamentUi::field('category')),
                        TextInput::make('severity_level')
                            ->label(FilamentUi::field('severity_level')),
                        TextInput::make('point_weight')
                            ->label(FilamentUi::field('point_weight'))
                            ->required()
                            ->numeric()
                            ->default(1),
                        Toggle::make('is_active')
                            ->label(FilamentUi::field('is_active'))
                            ->required(),
                    ]),

                Section::make(FilamentUi::text('Details & Actions'))
                    ->columns(2)
                    ->schema([
                        Textarea::make('default_sanctions')
                            ->label(FilamentUi::field('default_sanctions'))
                            ->columnSpanFull(),
                        Textarea::make('description')
                            ->label(FilamentUi::field('description'))
                            ->columnSpanFull(),
                        Textarea::make('prevention_measures')
                            ->label(FilamentUi::field('prevention_measures'))
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function activeOrLinkedOrganization(?ViolationType $record): Closure
    {
        return fn (Builder|QueryBuilder $query) => $query
            ->whereNull('organizations.deleted_at')
            ->orWhere('organizations.id', $record?->getRawOriginal('organization_id'));
    }

    private static function tenantId(?ViolationType $record): int|string|null
    {
        return $record?->tenant_id ?? Filament::getTenant()?->getKey();
    }
}
