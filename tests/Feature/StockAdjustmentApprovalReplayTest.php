<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\StockAdjustmentReason;
use Modules\Inventory\Enums\StockMoveStatus;
use Modules\Inventory\Enums\StockMoveType;
use Modules\Inventory\Listeners\CommitStockAdjustmentOnWorkflowApproval;
use Modules\Inventory\Models\StockAdjustment;
use Modules\Inventory\Models\StockAdjustmentLine;
use Modules\Inventory\Models\StockItem;
use Modules\Inventory\Models\StockLevel;
use Modules\Inventory\Models\StockMove;
use Modules\Inventory\Models\Warehouse;
use Modules\Workflow\Enums\WorkflowInstanceStatus;
use Modules\Workflow\Events\WorkflowAdvanced;
use Modules\Workflow\Models\Workflow;
use Modules\Workflow\Models\WorkflowInstance;
use Modules\Workflow\Models\WorkflowTransition;
use RuntimeException;
use Tests\TestCase;

class StockAdjustmentApprovalReplayTest extends TestCase
{
    public function test_completed_approval_retains_approval_on_failure_and_posts_stock_once(): void
    {
        $driver = DB::getDriverName();
        $database = match ($driver) {
            'pgsql' => 'foundationos_testing',
            'mysql' => 'foundationos_migration_ci',
            default => null,
        };

        if (! $this->app->environment('testing') || $database === null || DB::getDatabaseName() !== $database) {
            $this->markTestSkipped('Requires the migrated PostgreSQL or MariaDB CI database.');
        }

        $postgres = $driver === 'pgsql';
        $primary = DB::connection();
        $this->assertSame($database, $primary->scalar($postgres ? 'select current_database()' : 'select database()'));
        $this->assertTrue(Schema::hasTable('stock_adjustment_lines') && Schema::hasTable('workflow_instances'));
        $this->assertSame(0, $primary->transactionLevel());

        $uuid = (string) Str::uuid();
        $email = 'stock-replay-'.$uuid.'@example.test';
        $competitorName = 'stock_adjustment_approval_competitor';

        // Keep the committed fixtures visible on both connections without persisting test audit events.
        Model::withoutEvents(function () use ($primary, $postgres, $uuid, $email, $competitorName): void {
            $competitor = null;

            try {
                [$event, $adjustment, $line] = $this->createApprovalFixture($uuid, $email);
                $listener = app(CommitStockAdjustmentOnWorkflowApproval::class);

                try {
                    $listener->handle($event);
                    $this->fail('An outbound adjustment with no stock should fail.');
                } catch (RuntimeException $exception) {
                    $this->assertSame('Insufficient stock on hand.', $exception->getMessage());
                }
                $this->assertSame('approved', $adjustment->refresh()->status);
                $this->assertSame(0, StockMove::query()->where('tenant_id', $adjustment->tenant_id)->count());
                $this->assertSame(0, StockLevel::query()->where('tenant_id', $adjustment->tenant_id)->count());

                $line->forceFill(['quantity_delta' => 5, 'unit_cost' => 2])->save();
                $config = $primary->getConfig();
                $config['name'] = $competitorName;
                $competitor = DB::connectUsing($competitorName, $config);
                $this->assertSame($competitorName, $competitor->getName());
                $this->assertNotSame($primary->getPdo(), $competitor->getPdo());

                if ($postgres) {
                    $competitor->statement("SET lock_timeout = '750ms'");
                } else {
                    $competitor->statement('SET SESSION innodb_lock_wait_timeout = 1');
                    $competitor->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                }

                $moveId = $primary->transaction(function () use ($event, $adjustment, $listener, $competitor, $competitorName, $postgres): int {
                    $listener->handle($event);
                    $move = StockMove::query()->where('tenant_id', $adjustment->tenant_id)->sole();

                    DB::usingConnection($competitorName, function () use ($event, $listener, $postgres): void {
                        try {
                            $listener->handle($event);
                            $this->fail('The competing approval must wait at the adjustment lock.');
                        } catch (QueryException $exception) {
                            $this->assertSame($postgres ? '55P03' : 'HY000', $exception->errorInfo[0]);
                            if (! $postgres) {
                                $this->assertSame(1205, (int) $exception->errorInfo[1]);
                            }
                            $this->assertStringContainsString('stock_adjustments', $exception->getSql());
                            $this->assertStringContainsString('for update', strtolower($exception->getSql()));
                        }
                    });

                    if (! $postgres) {
                        $competitor->beginTransaction();
                        $this->assertSame('approved', $competitor->table('stock_adjustments')->where('id', $adjustment->id)->value('status'));
                    }

                    return (int) $move->getKey();
                });

                DB::usingConnection($competitorName, function () use ($event, $listener, $adjustment, $line, $competitor, $postgres, $moveId): void {
                    $competitor->enableQueryLog();
                    try {
                        $listener->handle($event);
                    } finally {
                        $competitor->disableQueryLog();
                    }
                    $this->assertTrue(collect($competitor->getQueryLog())->contains(
                        fn (array $query): bool => str_contains($query['query'], 'stock_adjustments')
                            && str_contains(strtolower($query['query']), 'for update'),
                    ));
                    $competitor->flushQueryLog();

                    if (! $postgres) {
                        $this->assertSame('approved', $competitor->table('stock_adjustments')->where('id', $adjustment->id)->value('status'));
                        $competitor->commit();
                    }

                    $posted = StockAdjustment::query()->findOrFail($adjustment->id);
                    $move = StockMove::query()->where('tenant_id', $adjustment->tenant_id)->sole();
                    $this->assertSame('committed', $posted->status);
                    $this->assertSame(10.0, (float) $posted->total_value_impact);
                    $this->assertSame($moveId, (int) $move->id);
                    $this->assertSame(StockMoveType::In, $move->move_type);
                    $this->assertSame(StockMoveStatus::Committed, $move->status);
                    $this->assertSame($line->getMorphClass(), $move->reference_type);
                    $this->assertSame((int) $line->id, (int) $move->reference_id);
                    $this->assertSame(5.0, (float) StockLevel::query()->where('tenant_id', $adjustment->tenant_id)->sole()->quantity_on_hand);
                });
            } finally {
                if ($competitor && $competitor->transactionLevel() > 0) {
                    $competitor->rollBack(0);
                }
                DB::purge($competitorName);

                $tenantId = $primary->table('tenants')->where('uuid', $uuid)->value('id');
                if ($tenantId !== null) {
                    $primary->table('workflow_instances')->where('tenant_id', $tenantId)->delete();
                    $primary->table('workflows')->where('tenant_id', $tenantId)->delete();
                    $primary->table('tenants')->where('uuid', $uuid)->delete();
                }
                $primary->table('users')->where('email', $email)->delete();
            }
        });
    }

    /** @return array{WorkflowAdvanced, StockAdjustment, StockAdjustmentLine} */
    private function createApprovalFixture(string $uuid, string $email): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => $uuid,
            'code' => 'stock-replay-'.Str::random(8),
            'name' => 'Stock approval scenario',
        ]);
        $user = User::factory()->create(['email' => $email]);
        $warehouse = Warehouse::query()->create(['tenant_id' => $tenant->id, 'code' => 'WAREHOUSE', 'name' => 'Warehouse']);
        $item = StockItem::query()->create(['tenant_id' => $tenant->id, 'code' => 'ITEM', 'name' => 'Inventory item']);
        $adjustment = StockAdjustment::query()->create([
            'tenant_id' => $tenant->id,
            'warehouse_id' => $warehouse->id,
            'adjustment_number' => 'SA-REPLAY',
            'reason' => StockAdjustmentReason::CountVariance,
            'status' => 'submitted',
        ]);
        $line = $adjustment->lines()->create([
            'tenant_id' => $tenant->id,
            'stock_item_id' => $item->id,
            'quantity_delta' => -1,
        ]);
        $workflow = Workflow::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'stock-adjustment-approval',
            'name' => 'Stock approval',
            'subject_type' => StockAdjustment::class,
        ]);
        $instance = WorkflowInstance::query()->create([
            'tenant_id' => $tenant->id,
            'workflow_id' => $workflow->id,
            'workflow_version' => 1,
            'workflow_snapshot' => ['workflow' => ['id' => $workflow->id]],
            'requester_id' => $user->id,
            'subject_type' => $adjustment->getMorphClass(),
            'subject_id' => $adjustment->id,
            'status' => WorkflowInstanceStatus::Completed,
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        return [new WorkflowAdvanced($instance, new WorkflowTransition, $user), $adjustment, $line];
    }
}
