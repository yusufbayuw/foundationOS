<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Modules\Core\Models\Organization;
use Modules\Core\Models\SubscriptionPlan;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\TenantSetting;
use Modules\Core\Models\User;
use Modules\Finance\Models\ChartOfAccount;
use Modules\Finance\Models\JournalEntry;
use Modules\Finance\Models\Payment;
use Modules\Finance\Models\StudentInvoice;
use Modules\Finance\Services\FinanceControlService;
use RuntimeException;
use Tests\TestCase;

class FinancePaymentPostingTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_verify_payment_updates_invoice_and_creates_posted_journal(): void
    {
        [$tenant, $organization, $actor] = $this->makeFinanceContext();
        [$cashAccount, $receivableAccount] = $this->makeAccounts($tenant, $organization);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'group' => 'finance',
            'key' => 'default_receivable_account_id',
            'value' => (string) $receivableAccount->id,
            'type' => 'integer',
        ]);

        $invoice = StudentInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'invoiceable_type' => Organization::class,
            'invoiceable_id' => $organization->id,
            'invoice_number' => 'INV-'.strtoupper(Str::random(8)),
            'invoice_type' => 'student_invoice',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'amount' => 1000000,
            'discount_amount' => 0,
            'penalty_amount' => 0,
            'total_amount' => 1000000,
            'paid_amount' => 0,
            'remaining_amount' => 1000000,
            'status' => 'issued',
            'description' => 'Student invoice for finance control test.',
        ]);

        $payment = Payment::query()->create([
            'tenant_id' => $tenant->id,
            'student_invoice_id' => $invoice->id,
            'chart_of_account_id' => $cashAccount->id,
            'payment_number' => 'PAY-'.strtoupper(Str::random(8)),
            'payment_date' => now()->toDateString(),
            'amount' => 1000000,
            'payment_method' => 'bank_transfer',
            'status' => 'pending',
        ]);

        // Reject invalid receipts before invoice, ledger or verification writes.
        foreach ([0, -1] as $invalidAmount) {
            $payment->update(['amount' => $invalidAmount]);

            try {
                app(FinanceControlService::class)->verifyPayment($payment, $actor);
                $this->fail('Nonpositive payment must not be verified.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Payment amount must be greater than zero.', $exception->getMessage());
            }

            $this->assertSame('pending', $payment->fresh()->status);
            $this->assertNull($payment->fresh()->verified_at);
            $this->assertSame('issued', $invoice->fresh()->status);
            $this->assertSame('0.00', $invoice->fresh()->paid_amount);
            $this->assertSame('1000000.00', $invoice->fresh()->remaining_amount);
            $this->assertDatabaseCount('journal_entries', 0);
            $this->assertDatabaseCount('journal_entry_lines', 0);
            $this->assertDatabaseMissing('audit_logs', [
                'tenant_id' => $tenant->id,
                'auditable_type' => 'payment',
                'auditable_id' => $payment->id,
                'action' => 'finance_payment_verified',
            ]);
        }

        $payment->update(['amount' => 1000000]);
        $verified = app(FinanceControlService::class)->verifyPayment($payment, $actor, 'Validated by finance controller.');

        $invoice->refresh();

        $this->assertSame('verified', $verified->status);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame('1000000.00', number_format((float) $invoice->paid_amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->remaining_amount, 2, '.', ''));

        $journal = JournalEntry::query()
            ->where('tenant_id', $tenant->id)
            ->where('entry_number', 'PAY-'.$payment->payment_number)
            ->first();

        $this->assertNotNull($journal);
        $this->assertTrue((bool) $journal->is_posted);
        $this->assertDatabaseCount('journal_entry_lines', 2);
        $this->assertSame('1000000.00', $journal->total_debit);
        $this->assertSame('1000000.00', $journal->total_credit);
        $this->assertNotNull($journal->posted_at);
        $this->assertDatabaseHas('journal_entry_lines', [
            'journal_entry_id' => $journal->id,
            'chart_of_account_id' => $cashAccount->id,
            'debit' => 1000000,
            'credit' => 0,
        ]);
        $this->assertDatabaseHas('journal_entry_lines', [
            'journal_entry_id' => $journal->id,
            'chart_of_account_id' => $receivableAccount->id,
            'debit' => 0,
            'credit' => 1000000,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id,
            'auditable_type' => 'payment',
            'auditable_id' => $payment->id,
            'action' => 'finance_payment_verified',
        ]);
    }

    protected function makeFinanceContext(): array
    {
        $plan = SubscriptionPlan::query()->create([
            'code' => 'finance-control-plan',
            'name' => 'Finance Control Plan',
            'included_modules' => ['core', 'finance'],
        ]);

        $actor = User::query()->create([
            'name' => 'Finance Controller',
            'email' => 'finance-controller-'.Str::lower(Str::random(6)).'@example.com',
            'password' => 'password',
        ]);

        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'tenant-finance-'.Str::lower(Str::random(5)),
            'name' => 'Finance Control Tenant',
            'subscription_plan_id' => $plan->id,
            'created_by' => $actor->id,
        ]);

        $organization = Organization::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'finance-org-'.Str::lower(Str::random(4)),
            'name' => 'Finance Organization',
        ]);

        return [$tenant, $organization, $actor];
    }

    protected function makeAccounts(Tenant $tenant, Organization $organization): array
    {
        $cashAccount = ChartOfAccount::query()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'code' => '1110',
            'name' => 'Cash and Bank',
            'level' => 1,
            'type' => 'asset',
            'category' => 'cash',
            'normal_balance' => 'debit',
            'is_bank_account' => true,
            'is_active' => true,
            'is_locked' => false,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $receivableAccount = ChartOfAccount::query()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'code' => '1130',
            'name' => 'Accounts Receivable',
            'level' => 1,
            'type' => 'asset',
            'category' => 'receivable',
            'normal_balance' => 'debit',
            'is_bank_account' => false,
            'is_active' => true,
            'is_locked' => false,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        return [$cashAccount, $receivableAccount];
    }
}
