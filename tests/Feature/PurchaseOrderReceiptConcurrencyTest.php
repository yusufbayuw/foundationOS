<?php

namespace Tests\Feature;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Models\StockLevel;
use Modules\Inventory\Models\StockMove;
use Modules\Procurement\Models\ProcurementItem;
use Modules\Procurement\Models\PurchaseOrder;
use Modules\Procurement\Models\Vendor;
use Modules\Procurement\Services\GoodsReceiptAutoCreationService;
use Tests\TestCase;

class PurchaseOrderReceiptConcurrencyTest extends TestCase
{
    public function test_competing_receive_rechecks_the_purchase_order_before_posting(): void
    {
        $primary = DB::connection();

        if (! $this->app->environment('testing') || $primary->getDriverName() !== 'pgsql'
            || $primary->getDatabaseName() !== 'foundationos_testing') {
            $this->markTestSkipped('Requires the migrated PostgreSQL CI database.');
        }

        $this->assertSame('foundationos_testing', $primary->scalar('select current_database()'));
        $this->assertTrue(Schema::hasTable('goods_receipts') && Schema::hasTable('stock_moves'));
        $this->assertSame(0, $primary->transactionLevel());

        $tenantUuid = (string) Str::uuid();
        $competitorName = 'purchase_order_receipt_competitor';

        Model::withoutEvents(function () use ($primary, $tenantUuid, $competitorName): void {
            try {
                $tenant = Tenant::query()->create([
                    'uuid' => $tenantUuid,
                    'code' => 'po-receipt-'.Str::random(8),
                    'name' => 'Purchase order receipt contention test',
                ]);
                $tenantId = (int) $tenant->getKey();
                $vendor = Vendor::query()->create(['tenant_id' => $tenantId, 'name' => 'Vendor']);
                $supply = ProcurementItem::query()->create([
                    'tenant_id' => $tenantId,
                    'code' => 'SUPPLY',
                    'name' => 'Supply',
                ]);
                $order = PurchaseOrder::query()->create([
                    'tenant_id' => $tenantId,
                    'vendor_id' => $vendor->getKey(),
                    'po_number' => 'PO-RECEIPT-LOCK',
                    'po_date' => now()->toDateString(),
                    'status' => 'approved',
                ]);
                $orderLine = $order->items()->create([
                    'tenant_id' => $tenantId,
                    'procurement_item_id' => $supply->getKey(),
                    'quantity' => 4,
                    'unit_price' => 10,
                ]);

                $config = $primary->getConfig();
                $config['name'] = $competitorName;
                $competitor = DB::connectUsing($competitorName, $config);
                $this->assertSame($competitorName, $competitor->getName());
                $this->assertNotSame($primary->scalar('select pg_backend_pid()'), $competitor->scalar('select pg_backend_pid()'));
                $competitor->statement("SET lock_timeout = '750ms'");
                $service = app(GoodsReceiptAutoCreationService::class);

                $receiptId = $primary->transaction(function () use ($order, $competitorName, $service): int {
                    $receipt = $service->receive($order);

                    DB::usingConnection($competitorName, function () use ($order, $service): void {
                        try {
                            $service->receive($order);
                            $this->fail('Expected the competing receipt to wait at the purchase-order lock.');
                        } catch (QueryException $exception) {
                            $this->assertSame('55P03', $exception->errorInfo[0]);
                            $this->assertStringContainsString('purchase_orders', $exception->getSql());
                            $this->assertStringContainsString('for update', strtolower($exception->getSql()));
                        }
                    });

                    return (int) $receipt->getKey();
                });

                DB::usingConnection($competitorName, function () use ($order, $service): void {
                    try {
                        $service->receive($order);
                        $this->fail('Expected the retry to see the fulfilled purchase order.');
                    } catch (DomainException $exception) {
                        $this->assertSame('Goods receipt must contain at least one item with remaining quantity.', $exception->getMessage());
                    }
                });

                $receipt = $order->goodsReceipts()->sole();
                $this->assertSame($receiptId, (int) $receipt->getKey());
                $this->assertSame('received', $order->refresh()->status);
                $this->assertSame(4, (int) $orderLine->refresh()->quantity_received);
                $receiptLine = $receipt->items()->sole();
                $this->assertSame(4, $receiptLine->quantity_accepted);
                $move = StockMove::query()->where('tenant_id', $tenantId)->sole();
                $this->assertSame($receiptLine->getMorphClass(), $move->reference_type);
                $this->assertSame((int) $receiptLine->getKey(), (int) $move->reference_id);
                $this->assertSame(4.0, (float) $move->quantity);
                $this->assertSame(4.0, (float) StockLevel::query()->where('tenant_id', $tenantId)->sole()->quantity_on_hand);
            } finally {
                DB::purge($competitorName);
                $primary->table('tenants')->where('uuid', $tenantUuid)->delete();
            }
        });
    }
}
