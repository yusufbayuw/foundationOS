<?php

namespace Modules\Inventory\Services;

use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\StockMoveStatus;
use Modules\Inventory\Enums\StockMoveType;
use Modules\Inventory\Models\StockMove;
use Modules\Procurement\Models\GoodsReceipt;

class GoodsReceiptStockService
{
    public function __construct(
        private readonly WarehouseResolver $warehouseResolver,
        private readonly StockItemResolver $stockItemResolver,
        private readonly StockMoveService $stockMoveService,
    ) {}

    /**
     * @return array<int, StockMove>
     */
    public function receiveFromGoodsReceipt(GoodsReceipt $receipt): array
    {
        return DB::transaction(function () use ($receipt): array {
            $receipt = GoodsReceipt::query()
                ->whereKey($receipt->getKey())
                ->where('tenant_id', $receipt->tenant_id)
                ->lockForUpdate()
                ->first();

            if ($receipt?->status !== 'confirmed') {
                return [];
            }

            $receipt->load('purchaseOrder');
            $warehouse = null;
            $moves = [];

            foreach ($receipt->items()->pluck('id') as $lineId) {
                $line = $receipt->items()->whereKey($lineId)->lockForUpdate()->first();

                if (! $line || $line->stock_posted || $line->quantity_accepted <= 0) {
                    continue;
                }

                // Receipts posted before this marker was added still have movement history.
                $previouslyPosted = StockMove::withoutTenantScope()
                    ->withTrashed()
                    ->where('tenant_id', $line->tenant_id)
                    ->where('reference_type', $line->getMorphClass())
                    ->where('reference_id', $line->getKey())
                    ->where('move_type', StockMoveType::In)
                    ->where('status', StockMoveStatus::Committed)
                    ->exists();

                if ($previouslyPosted) {
                    $line->forceFill(['stock_posted' => true])->save();

                    continue;
                }

                $poItem = $line->purchaseOrderItem;
                $procurementItem = $poItem?->procurementItem;

                if (! $procurementItem) {
                    continue;
                }

                $warehouse ??= $this->warehouseResolver->defaultForTenant(
                    (int) $receipt->tenant_id,
                    $receipt->purchaseOrder?->organization_id,
                );
                $stockItem = $this->stockItemResolver->findOrCreateFromProcurementItem($procurementItem);

                $moves[] = $this->stockMoveService->commitInbound(
                    warehouse: $warehouse,
                    stockItem: $stockItem,
                    quantity: (int) $line->quantity_accepted,
                    unitCost: (float) ($line->unit_price ?? $poItem->unit_price ?? 0),
                    reference: $line,
                    notes: 'Auto stock-in from goods receipt',
                );

                $line->forceFill(['stock_posted' => true])->save();
            }

            return $moves;
        });
    }
}
