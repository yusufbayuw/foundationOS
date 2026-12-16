<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Enums\StockMoveType;
use Modules\Inventory\Enums\ValuationMethod;
use Modules\Inventory\Models\StockCostLayer;
use Modules\Inventory\Models\StockItem;
use Modules\Inventory\Models\StockLevel;
use Modules\Inventory\Models\StockMove;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockMoveService;
use RuntimeException;
use Tests\TestCase;

class InventoryOutboundConcurrencyTest extends TestCase
{
    public function test_concurrent_outbound_move_cannot_consume_the_same_stock_twice(): void
    {
        if (! $this->app->environment('testing')
            || DB::getDriverName() !== 'pgsql'
            || DB::getDatabaseName() !== 'foundationos_testing') {
            $this->markTestSkipped('Requires the migrated foundationos_testing PostgreSQL database.');
        }

        // Autocommit the fixtures so both connections can see them.
        $primary = DB::connection();
        $this->assertSame('foundationos_testing', $primary->scalar('select current_database()'));
        $this->assertTrue(Schema::hasTable('stock_cost_layers'), 'Run the inventory migrations on the PostgreSQL test database.');
        $this->assertSame(0, $primary->transactionLevel());
        $competitorName = 'inventory_outbound_competitor';
        $tenantUuid = (string) Str::uuid();

        // Omit synthetic model audit records while exercising the real stock service.
        Model::withoutEvents(function () use ($primary, $competitorName, $tenantUuid): void {
            try {
                $tenant = Tenant::query()->create([
                    'uuid' => $tenantUuid,
                    'code' => 'stock-lock-'.Str::random(8),
                    'name' => 'Stock lock test',
                ]);
                $warehouse = Warehouse::withoutTenantScope()->create([
                    'tenant_id' => $tenant->getKey(),
                    'code' => 'WAREHOUSE',
                    'name' => 'Warehouse',
                ]);
                $stockItem = StockItem::withoutTenantScope()->create([
                    'tenant_id' => $tenant->getKey(),
                    'code' => 'SUPPLY',
                    'name' => 'Supply',
                    'valuation_method' => ValuationMethod::Fifo,
                ]);

                $service = app(StockMoveService::class);
                $service->commitInbound($warehouse, $stockItem, 5, 10);

                $competitor = DB::connectUsing($competitorName, $primary->getConfig());
                $this->assertNotSame($primary->getPdo(), $competitor->getPdo());
                $competitor->statement("SET lock_timeout = '750ms'");

                $move = $primary->transaction(function () use ($service, $warehouse, $stockItem, $competitorName): StockMove {
                    $move = $service->commitOutbound($warehouse, $stockItem, 4);

                    // The outer transaction keeps the first move and its locks open.
                    DB::usingConnection($competitorName, function () use ($service, $warehouse, $stockItem): void {
                        try {
                            $service->commitOutbound($warehouse, $stockItem, 4);
                            $this->fail('The competing request should wait at the stock level lock.');
                        } catch (QueryException $exception) {
                            $this->assertSame('55P03', $exception->errorInfo[0]);
                            $this->assertStringContainsString('stock_levels', $exception->getSql());
                            $this->assertStringContainsString('for update', strtolower($exception->getSql()));
                        }
                    });

                    return $move;
                });

                DB::usingConnection($competitorName, function () use ($service, $warehouse, $stockItem, $move): void {
                    try {
                        $service->commitOutbound($warehouse, $stockItem, 4);
                        $this->fail('The competing request must see the stock remaining after commit.');
                    } catch (RuntimeException $exception) {
                        $this->assertSame('Insufficient stock on hand.', $exception->getMessage());
                    }

                    $this->assertSame(40.0, (float) $move->total_cost);
                    $this->assertSame([(int) $move->getKey()], StockMove::withoutTenantScope()
                        ->where('stock_item_id', $stockItem->getKey())
                        ->where('move_type', StockMoveType::Out)
                        ->pluck('id')->map(fn ($id): int => (int) $id)->all());
                    $this->assertSame(1.0, (float) StockLevel::withoutTenantScope()
                        ->where('stock_item_id', $stockItem->getKey())
                        ->sole()->quantity_on_hand);
                    $this->assertSame(1.0, (float) StockCostLayer::withoutTenantScope()
                        ->where('stock_item_id', $stockItem->getKey())
                        ->sole()->quantity_remaining);
                });
            } finally {
                DB::purge($competitorName);
                $primary->table('tenants')->where('uuid', $tenantUuid)->delete();
            }
        });
    }
}
