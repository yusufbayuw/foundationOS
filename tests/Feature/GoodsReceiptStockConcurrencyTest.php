<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Enums\StockMoveStatus;
use Modules\Inventory\Enums\StockMoveType;
use Modules\Inventory\Models\StockLevel;
use Modules\Inventory\Models\StockMove;
use Modules\Procurement\Events\GoodsReceiptConfirmed;
use Modules\Procurement\Models\GoodsReceipt;
use Modules\Procurement\Models\ProcurementItem;
use Modules\Procurement\Models\PurchaseOrder;
use Modules\Procurement\Models\Vendor;
use Tests\TestCase;

class GoodsReceiptStockConcurrencyTest extends TestCase
{
    public function test_concurrent_confirmation_replay_increases_stock_once(): void
    {
        if (! $this->app->environment('testing')
            || DB::getDriverName() !== 'pgsql'
            || DB::getDatabaseName() !== 'foundationos_testing') {
            $this->markTestSkipped('Requires the migrated foundationos_testing PostgreSQL database.');
        }

        $primary = DB::connection();
        $this->assertSame('foundationos_testing', $primary->scalar('select current_database()'));
        $this->assertTrue(Schema::hasTable('goods_receipt_items') && Schema::hasTable('stock_levels'));
        $this->assertSame(0, $primary->transactionLevel());

        $tenantUuid = (string) Str::uuid();
        $competitorName = 'goods_receipt_stock_competitor';

        // Commit fixtures before processing and omit synthetic model audit records.
        Model::withoutEvents(function () use ($primary, $tenantUuid, $competitorName): void {
            try {
                $tenant = Tenant::query()->create([
                    'uuid' => $tenantUuid,
                    'code' => 'receipt-lock-'.Str::random(8),
                    'name' => 'Receipt lock test',
                ]);
                $receipt = $this->createConfirmedReceipt((int) $tenant->getKey());
                $receiptLine = $receipt->items()->sole();

                $competitor = DB::connectUsing($competitorName, $primary->getConfig());
                $this->assertNotSame($primary->getPdo(), $competitor->getPdo());
                $competitor->statement("SET lock_timeout = '750ms'");

                $moveId = $primary->transaction(function () use ($receipt, $competitorName): int {
                    GoodsReceiptConfirmed::dispatch($receipt);
                    $move = StockMove::query()->where('tenant_id', $receipt->tenant_id)->sole();

                    // Keep the first posting open until the second session reaches the receipt lock.
                    DB::usingConnection($competitorName, function () use ($receipt): void {
                        try {
                            GoodsReceiptConfirmed::dispatch($receipt);
                            $this->fail('The competing confirmation should wait at the receipt lock.');
                        } catch (QueryException $exception) {
                            $this->assertSame('55P03', $exception->errorInfo[0]);
                            $this->assertStringContainsString('goods_receipts', $exception->getSql());
                            $this->assertStringContainsString('for update', strtolower($exception->getSql()));
                        }
                    });

                    return (int) $move->getKey();
                });

                DB::usingConnection($competitorName, function () use ($receipt, $receiptLine, $moveId): void {
                    GoodsReceiptConfirmed::dispatch($receipt);
                    $move = StockMove::query()->where('tenant_id', $receipt->tenant_id)->sole();

                    $this->assertSame($moveId, (int) $move->getKey());
                    $this->assertSame(StockMoveType::In, $move->move_type);
                    $this->assertSame(StockMoveStatus::Committed, $move->status);
                    $this->assertSame($receiptLine->getMorphClass(), $move->reference_type);
                    $this->assertSame((int) $receiptLine->getKey(), (int) $move->reference_id);
                    $this->assertSame(4.0, (float) $move->quantity);
                    $this->assertSame(4.0, (float) StockLevel::query()
                        ->where('warehouse_id', $move->warehouse_id)
                        ->where('stock_item_id', $move->stock_item_id)
                        ->sole()->quantity_on_hand);
                });
            } finally {
                DB::purge($competitorName);
                $primary->table('tenants')->where('uuid', $tenantUuid)->delete();
            }
        });
    }

    private function createConfirmedReceipt(int $tenantId): GoodsReceipt
    {
        $vendor = Vendor::query()->create(['tenant_id' => $tenantId, 'name' => 'Vendor']);
        $supply = ProcurementItem::query()->create(['tenant_id' => $tenantId, 'code' => 'SUPPLY', 'name' => 'Supply']);
        $order = PurchaseOrder::query()->create([
            'tenant_id' => $tenantId,
            'vendor_id' => $vendor->getKey(),
            'po_number' => 'PO-LOCK',
            'po_date' => now()->toDateString(),
        ]);
        $orderLine = $order->items()->create([
            'tenant_id' => $tenantId,
            'procurement_item_id' => $supply->getKey(),
            'quantity' => 4,
            'unit_price' => 10,
        ]);
        $receipt = GoodsReceipt::query()->create([
            'tenant_id' => $tenantId,
            'purchase_order_id' => $order->getKey(),
            'receipt_number' => 'GR-LOCK',
            'receipt_date' => now()->toDateString(),
            'status' => 'confirmed',
        ]);
        $receipt->items()->create([
            'tenant_id' => $tenantId,
            'purchase_order_item_id' => $orderLine->getKey(),
            'quantity_received' => 4,
            'quantity_accepted' => 4,
            'unit_price' => 10,
        ]);

        return $receipt;
    }
}
