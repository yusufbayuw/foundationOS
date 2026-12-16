<?php

namespace Modules\Inventory\Listeners;

use Modules\Inventory\Models\StockAdjustment;
use Modules\Inventory\Services\StockAdjustmentService;
use Modules\Workflow\Enums\WorkflowInstanceStatus;
use Modules\Workflow\Events\WorkflowAdvanced;

class CommitStockAdjustmentOnWorkflowApproval
{
    public function __construct(
        private readonly StockAdjustmentService $adjustmentService,
    ) {}

    public function handle(WorkflowAdvanced $event): void
    {
        $instance = $event->instance->fresh(['subject']);

        if ($instance?->status !== WorkflowInstanceStatus::Completed || ! $instance->subject instanceof StockAdjustment) {
            return;
        }

        $this->adjustmentService->approveAndCommit($instance->subject);
    }
}
