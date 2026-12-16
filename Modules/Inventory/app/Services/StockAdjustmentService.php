<?php

namespace Modules\Inventory\Services;

use Illuminate\Support\Facades\DB;
use Modules\Inventory\Models\StockAdjustment;
use RuntimeException;

class StockAdjustmentService
{
    public function __construct(
        private readonly StockMoveService $stockMoveService,
    ) {}

    public function approveAndCommit(StockAdjustment $adjustment): StockAdjustment
    {
        // Keep completed workflow approval durable if stock posting needs a later retry.
        $adjustment = DB::transaction(function () use ($adjustment): StockAdjustment {
            $adjustment = $this->lockAdjustment($adjustment);

            if (! in_array($adjustment->status, ['approved', 'committed'], true)) {
                $adjustment->forceFill(['status' => 'approved'])->save();
            }

            return $adjustment;
        });

        return $adjustment->status === 'committed' ? $adjustment : $this->commit($adjustment);
    }

    public function commit(StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment): StockAdjustment {
            $adjustment = $this->lockAdjustment($adjustment);

            if ($adjustment->status === 'committed') {
                return $adjustment;
            }

            $adjustment->load(['lines.stockItem', 'warehouse']);

            if ($adjustment->lines->isEmpty()) {
                throw new RuntimeException('Stock adjustment has no lines.');
            }

            $totalImpact = 0.0;

            foreach ($adjustment->lines as $line) {
                $delta = (float) $line->quantity_delta;
                if ($delta == 0.0) {
                    continue;
                }

                $unitCost = (float) $line->unit_cost;

                if ($delta > 0) {
                    $move = $this->stockMoveService->commitInbound(
                        warehouse: $adjustment->warehouse,
                        stockItem: $line->stockItem,
                        quantity: $delta,
                        unitCost: $unitCost,
                        reference: $line,
                        notes: 'Stock adjustment '.$adjustment->adjustment_number,
                    );
                } else {
                    $move = $this->stockMoveService->commitOutbound(
                        warehouse: $adjustment->warehouse,
                        stockItem: $line->stockItem,
                        quantity: abs($delta),
                        reference: $line,
                        notes: 'Stock adjustment '.$adjustment->adjustment_number,
                    );
                }

                $line->forceFill(['line_total' => (float) $move->total_cost])->save();
                $totalImpact += (float) $move->total_cost * ($delta > 0 ? 1 : -1);
            }

            $adjustment->forceFill([
                'status' => 'committed',
                'total_value_impact' => round($totalImpact, 2),
                'approved_at' => now(),
            ])->save();

            return $adjustment->fresh(['lines']);
        });
    }

    private function lockAdjustment(StockAdjustment $adjustment): StockAdjustment
    {
        return StockAdjustment::query()
            ->whereKey($adjustment->getKey())
            ->where('tenant_id', $adjustment->tenant_id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function recalculateTotals(StockAdjustment $adjustment): void
    {
        $total = $adjustment->lines()->sum('line_total');
        $adjustment->forceFill(['total_value_impact' => $total])->save();
    }
}
