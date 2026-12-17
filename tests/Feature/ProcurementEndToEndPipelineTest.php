<?php

namespace Tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Core\Models\Organization;
use Modules\Core\Models\SubscriptionPlan;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Finance\Models\ChartOfAccount;
use Modules\Finance\Models\JournalEntry;
use Modules\Finance\Services\FinanceControlService;
use Modules\Procurement\Events\GoodsReceiptConfirmed;
use Modules\Procurement\Exceptions\ThreeWayMatchException;
use Modules\Procurement\Models\GoodsReceipt;
use Modules\Procurement\Models\PurchaseOrder;
use Modules\Procurement\Models\PurchaseOrderItem;
use Modules\Procurement\Models\Vendor;
use Modules\Procurement\Models\VendorBill;
use Modules\Procurement\Services\GoodsReceiptAutoCreationService;
use Modules\Procurement\Services\VendorBillAutoCreationService;
use RuntimeException;
use Tests\TestCase;

class ProcurementEndToEndPipelineTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_partial_receipt_marks_po_partial_then_full_receipt_marks_received(): void
    {
        [$tenant, $po] = $this->makePoWithItems([
            ['Monitor', 4, 5_000_000],
            ['Keyboard', 6, 1_000_000],
        ]);

        $poItems = $po->items;

        // Partial: receive only 2 of 4 monitors, none of the keyboards.
        $partialReceipt = app(GoodsReceiptAutoCreationService::class)->receive(
            $po,
            quantities: [
                $poItems[0]->id => 2,
                $poItems[1]->id => 0,
            ],
            receivedBy: null,
        );

        $this->assertSame('confirmed', $partialReceipt->status);
        $this->assertSame(1, $partialReceipt->items()->count());
        $this->assertSame(2, (int) $partialReceipt->items->first()->quantity_accepted);
        $this->assertEqualsWithDelta(10_000_000.0, (float) $partialReceipt->items->first()->total_amount, 0.01);
        $this->assertSame('partial', $po->fresh()->status);
        $this->assertSame(2, (int) $poItems[0]->fresh()->quantity_received);

        // Receive the rest: 2 more monitors + all 6 keyboards.
        $finalReceipt = app(GoodsReceiptAutoCreationService::class)->receive(
            $po,
            quantities: [
                $poItems[0]->id => 2,
                $poItems[1]->id => 6,
            ],
        );

        $this->assertSame('confirmed', $finalReceipt->status);
        $this->assertSame(2, $finalReceipt->items()->count());
        $this->assertEqualsWithDelta(16_000_000.0, (float) $finalReceipt->items->sum('total_amount'), 0.01);
        $this->assertSame('received', $po->fresh()->status);
        $this->assertSame(4, (int) $poItems[0]->fresh()->quantity_received);
        $this->assertSame(6, (int) $poItems[1]->fresh()->quantity_received);
    }

    public function test_fully_received_purchase_order_cannot_create_an_empty_second_receipt(): void
    {
        [, $po] = $this->makePoWithItems([['Monitor', 2, 5_000_000]]);

        $service = app(GoodsReceiptAutoCreationService::class);
        $service->receive($po);

        try {
            $service->receive($po);
            $this->fail('Expected rejection when no units remain on the PO.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('at least one item', $exception->getMessage());
        }

        $this->assertSame(1, GoodsReceipt::withoutTenantScope()
            ->where('purchase_order_id', $po->id)
            ->count());
    }

    public function test_closed_order_with_remaining_quantity_does_not_create_or_confirm_a_receipt(): void
    {
        [, $po] = $this->makePoWithItems([['Monitor', 2, 5_000_000]]);
        $service = app(GoodsReceiptAutoCreationService::class);
        $service->close($po->fresh());

        Event::fake([GoodsReceiptConfirmed::class]);

        try {
            $service->receive($po);
            $this->fail('Expected rejection for a closed purchase order.');
        } catch (DomainException $exception) {
            $this->assertSame('Closed purchase orders cannot receive goods.', $exception->getMessage());
        }

        $this->assertSame('closed', $po->fresh()->status);
        $this->assertSame(0, (int) $po->items()->sole()->quantity_received);
        $this->assertSame(0, $po->goodsReceipts()->count());
        Event::assertNotDispatched(GoodsReceiptConfirmed::class);
    }

    public function test_vendor_bill_journal_stays_draft_until_balanced_lines_are_added(): void
    {
        [$tenant, $po] = $this->makePoWithItems([
            ['Monitor', 3, 5_000_000],
        ]);

        $receipt = app(GoodsReceiptAutoCreationService::class)->receive($po);
        $bill = app(VendorBillAutoCreationService::class)->createFromGoodsReceipt($receipt);

        $this->assertNotNull($bill->journal_entry_id);
        $this->assertSame(15_000_000.0, (float) $bill->total_amount);
        $this->assertSame(1, $bill->items()->count());

        $journal = JournalEntry::withoutTenantScope()->find($bill->journal_entry_id);
        $this->assertNotNull($journal);
        $this->assertSame((int) $tenant->id, (int) $journal->tenant_id);
        $this->assertFalse($journal->is_balanced);
        $this->assertFalse($journal->is_posted);
        $this->assertSame('0.00', $journal->total_debit);
        $this->assertSame('0.00', $journal->total_credit);
        $this->assertSame(0, $journal->lines()->count());

        $journal->forceFill([
            'total_debit' => $bill->total_amount,
            'total_credit' => $bill->total_amount,
            'is_balanced' => true,
        ])->save();

        $actor = User::factory()->create();
        $service = app(FinanceControlService::class);

        try {
            $service->postJournalEntry($journal, $actor);
            $this->fail('A journal without ledger lines must not be posted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('at least two lines', $exception->getMessage());
        }

        $this->assertEquals($journal->getAttributes(), $journal->fresh()->getAttributes());

        foreach ([['5100', 'Expense', $bill->total_amount, 0], ['2100', 'Payable', 0, $bill->total_amount]] as [$code, $name, $debit, $credit]) {
            $account = ChartOfAccount::query()->create([
                'tenant_id' => $tenant->id,
                'organization_id' => $journal->organization_id,
                'code' => $code,
                'name' => $name,
            ]);

            $journal->lines()->create([
                'tenant_id' => $tenant->id,
                'chart_of_account_id' => $account->id,
                'debit' => $debit,
                'credit' => $credit,
            ]);
        }

        $posted = $service->postJournalEntry($journal, $actor);

        $this->assertTrue($posted->is_balanced);
        $this->assertTrue($posted->is_posted);
        $this->assertSame($actor->id, $posted->posted_by);
        $this->assertCount(2, $posted->lines);
        $this->assertSame('15000000.00', $posted->total_debit);
        $this->assertSame('15000000.00', $posted->total_credit);
    }

    public function test_three_way_mismatch_is_rejected_with_clear_errors(): void
    {
        [, $po] = $this->makePoWithItems([
            ['Monitor', 2, 5_000_000],
        ]);

        $receipt = app(GoodsReceiptAutoCreationService::class)->receive($po);

        try {
            app(VendorBillAutoCreationService::class)->createFromGoodsReceipt(
                $receipt,
                billLines: [[
                    'purchase_order_item_id' => $po->items->first()->id,
                    'quantity' => 5, // received only 2
                    'unit_price' => 5_000_000,
                ]],
            );
            $this->fail('Expected ThreeWayMatchException');
        } catch (ThreeWayMatchException $e) {
            $this->assertNotEmpty($e->errors);
            $this->assertStringContainsString('exceeds received quantity', implode(' ', $e->errors));
        }

        $this->assertSame(0, VendorBill::withoutTenantScope()->count());
    }

    public function test_three_way_mismatch_rejects_price_outside_tolerance(): void
    {
        [$tenant, $po] = $this->makePoWithItems([
            ['Server', 1, 50_000_000],
        ]);
        $receipt = app(GoodsReceiptAutoCreationService::class)->receive($po);

        try {
            app(VendorBillAutoCreationService::class)->createFromGoodsReceipt(
                $receipt,
                billLines: [[
                    'purchase_order_item_id' => $po->items->first()->id,
                    'quantity' => 1,
                    'unit_price' => 60_000_000, // 20% above PO price
                ]],
            );
            $this->fail('The price mismatch must reject the invoice.');
        } catch (ThreeWayMatchException $exception) {
            $this->assertNotEmpty($exception->errors);
        }

        $this->assertSame(0, VendorBill::withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->count());
    }

    /**
     * @param  array<int, array{0:string,1:int,2:int|float}>  $itemSpecs
     * @return array{0:Tenant,1:PurchaseOrder}
     */
    protected function makePoWithItems(array $itemSpecs): array
    {
        $plan = SubscriptionPlan::firstOrCreate(
            ['code' => 'e2e-proc-test'],
            ['name' => 'E2E', 'included_modules' => ['core', 'procurement', 'finance']],
        );

        $rand = Str::random(4);

        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'code' => "e2e-{$rand}",
            'name' => 'E2E Tenant',
            'subscription_plan_id' => $plan->id,
        ]);

        Organization::create([
            'tenant_id' => $tenant->id,
            'code' => "e2e-org-{$rand}",
            'name' => 'E2E Org',
        ]);

        $vendor = Vendor::withoutTenantScope()->create([
            'tenant_id' => $tenant->id,
            'name' => 'E2E Vendor',
        ]);

        $po = PurchaseOrder::query()->create([
            'tenant_id' => $tenant->id,
            'vendor_id' => $vendor->id,
            'po_number' => "PO-{$rand}",
            'po_date' => now()->toDateString(),
            'status' => 'draft',
            'currency' => 'IDR',
            'exchange_rate' => 1,
        ]);

        foreach ($itemSpecs as [$desc, $qty, $price]) {
            PurchaseOrderItem::query()->create([
                'tenant_id' => $tenant->id,
                'purchase_order_id' => $po->id,
                'description' => $desc,
                'quantity' => $qty,
                'unit_price' => $price,
                'line_total' => $qty * $price,
                'unit_of_measure' => 'unit',
            ]);
        }

        return [$tenant, $po->fresh(['items'])];
    }
}
