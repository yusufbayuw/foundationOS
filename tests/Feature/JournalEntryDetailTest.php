<?php

namespace Tests\Feature;

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Finance\Filament\Resources\JournalEntries\JournalEntryResource;
use Modules\Finance\Filament\Resources\JournalEntries\Pages\ViewJournalEntry;
use Modules\Finance\Filament\Resources\JournalEntries\RelationManagers\LinesRelationManager;
use Modules\Finance\Filament\Resources\JournalEntryLines\JournalEntryLineResource;
use Modules\Finance\Models\ChartOfAccount;
use Modules\Finance\Models\JournalEntry;
use Modules\Finance\Services\FinanceControlService;
use RuntimeException;
use Tests\TestCase;

class JournalEntryDetailTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_detail_page_displays_lines_and_only_posts_a_balanced_journal(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'code' => 'journal-detail-test',
            'name' => 'Journal Detail Test',
        ]);
        $organization = Organization::create([
            'tenant_id' => $tenant->id,
            'code' => 'journal-detail-org',
            'name' => 'Journal Detail Organization',
        ]);
        $actor = User::factory()->superAdmin()->create();
        $journal = JournalEntry::query()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'entry_number' => 'JE-DETAIL-TEST',
            'date' => now()->toDateString(),
            'description' => 'Draft journal for detail test',
            'total_debit' => 0,
            'total_credit' => 0,
            'is_balanced' => false,
            'is_posted' => false,
        ]);

        Filament::setCurrentPanel('admin');
        $this->actingAs($actor);
        Filament::setTenant($tenant);

        Livewire::test(ViewJournalEntry::class, ['record' => $journal->getRouteKey()])
            ->assertStatus(200)
            ->assertActionVisible('postJournal')
            ->callAction('postJournal')
            ->assertNotified('Failed to post journal entry.');

        $this->assertFalse($journal->refresh()->is_posted);

        foreach ([['1000', 'Cash', 50, 0], ['2000', 'Liability', 0, 50]] as [$code, $name, $debit, $credit]) {
            $account = ChartOfAccount::query()->create([
                'tenant_id' => $tenant->id,
                'organization_id' => $organization->id,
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

        $staleJournal = $journal->fresh();
        $staleLine = $journal->lines()->where('debit', '>', 0)->firstOrFail();
        $staleLine->update(['description' => 'Editable draft']);
        $this->assertTrue(JournalEntryLineResource::canEdit($staleLine));
        $removed = $journal->lines()->create([
            'tenant_id' => $tenant->id,
            'chart_of_account_id' => $staleLine->chart_of_account_id,
            'debit' => 0,
            'credit' => 0,
        ]);
        $removed->delete();

        $foreignTenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'code' => 'journal-detail-foreign',
            'name' => 'Foreign Tenant',
        ]);
        $foreignOrg = Organization::create([
            'tenant_id' => $foreignTenant->id,
            'code' => 'journal-detail-foreign-org',
            'name' => 'Foreign Organization',
        ]);
        $foreignAccount = ChartOfAccount::withoutTenantScope()->create([
            'tenant_id' => $foreignTenant->id,
            'organization_id' => $foreignOrg->id,
            'code' => '1000',
            'name' => 'Foreign Cash',
        ]);

        try {
            $journal->lines()->create([
                'tenant_id' => $tenant->id,
                'chart_of_account_id' => $foreignAccount->id,
                'debit' => 1,
                'credit' => 0,
            ]);
            $this->fail('A foreign account must not be accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('same tenant', $exception->getMessage());
        }

        $this->assertSame(2, $journal->lines()->count());
        DB::table('journal_entry_lines')->where('id', $staleLine->id)->update(['chart_of_account_id' => $foreignAccount->id]);

        try {
            app(FinanceControlService::class)->postJournalEntry($journal, $actor);
            $this->fail('A historical foreign account must not be posted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('journal tenant', $exception->getMessage());
        }

        $this->assertFalse($journal->fresh()->is_posted);
        DB::table('journal_entry_lines')->where('id', $staleLine->id)->update(['chart_of_account_id' => $staleLine->chart_of_account_id]);

        // A legacy malformed line might have balanced totals despite being invalid.
        DB::table('journal_entry_lines')->where('id', $staleLine->id)->update(['debit' => 50, 'credit' => 50]);
        $otherLine = $journal->lines()->where('id', '!=', $staleLine->id)->firstOrFail();
        DB::table('journal_entry_lines')->where('id', $otherLine->id)->update(['debit' => 50, 'credit' => 50]);

        try {
            app(FinanceControlService::class)->postJournalEntry($journal, $actor);
            $this->fail('Balanced totals must not authorize malformed ledger lines.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('exactly one side', $exception->getMessage());
        }

        $this->assertFalse($journal->fresh()->is_posted);
        DB::table('journal_entry_lines')->where('id', $staleLine->id)->update(['credit' => 0]);
        DB::table('journal_entry_lines')->where('id', $otherLine->id)->update(['debit' => 0]);

        Livewire::withoutLazyLoading()->test(LinesRelationManager::class, ['ownerRecord' => $journal, 'pageClass' => ViewJournalEntry::class])
            ->assertCanSeeTableRecords($journal->lines()->get());

        Livewire::test(ViewJournalEntry::class, ['record' => $journal->getRouteKey()])
            ->callAction('postJournal')
            ->assertNotified('Journal entry posted.');

        $this->assertTrue($journal->refresh()->is_posted);
        $this->assertSame('50.00', $journal->total_debit);
        $this->assertSame('50.00', $journal->total_credit);

        $staleLine->unsetRelation('journalEntry');
        $this->assertFalse(JournalEntryResource::canDelete($journal));
        $this->assertFalse(JournalEntryLineResource::canEdit($staleLine));
        $this->assertFalse(JournalEntryLineResource::canDelete($staleLine));

        $draft = $journal->replicate();
        $draft->forceFill([
            'entry_number' => 'JE-DETAIL-OTHER-DRAFT',
            'is_posted' => false,
            'posted_at' => null,
            'posted_by' => null,
            'is_balanced' => false,
        ])->save();

        $attempts = [
            [fn () => $staleJournal->update(['description' => 'Tampered header']), 'cannot be edited'],
            [fn () => $staleJournal->delete(), 'cannot be deleted'],
            [fn () => $journal->fresh()->forceDelete(), 'cannot be deleted'],
            [fn () => $staleLine->fresh()->update(['debit' => 99]), 'draft journal'],
            [fn () => $staleLine->fresh()->update(['journal_entry_id' => $draft->id]), 'draft journal'],
            [fn () => $staleLine->fresh()->delete(), 'draft journal'],
            [fn () => $staleLine->fresh()->forceDelete(), 'draft journal'],
            [fn () => $removed->restore(), 'draft journal'],
            [fn () => $journal->lines()->create([
                'tenant_id' => $tenant->id,
                'chart_of_account_id' => $staleLine->chart_of_account_id,
                'debit' => 1,
                'credit' => 0,
            ]), 'draft journal'],
        ];

        foreach ($attempts as [$attempt, $message]) {
            try {
                $attempt();
                $this->fail('A posted journal mutation was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }

        $this->assertSame('Draft journal for detail test', $journal->fresh()->description);
        $this->assertSame(2, $journal->lines()->count());
        $this->assertSame('50.00', $staleLine->fresh()->debit);
        $this->assertSame(0, $draft->lines()->count());

        $reversed = app(FinanceControlService::class)->reverseJournalEntry($journal, $actor, 'Existing reversal action');
        $this->assertTrue($reversed->is_reversed);
        $this->assertSame('Existing reversal action', $reversed->reversal_reason);
        $this->assertSame(2, $reversed->lines()->count());
    }
}
