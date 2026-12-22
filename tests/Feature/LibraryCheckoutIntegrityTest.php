<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Modules\Library\Models\Book;
use Modules\Library\Models\BookCopy;
use Modules\Library\Models\Loan;
use Modules\Library\Models\Member;
use Tests\Concerns\CreatesTenantForTests;
use Tests\TestCase;

class LibraryCheckoutIntegrityTest extends TestCase
{
    use CreatesTenantForTests;
    use LazilyRefreshDatabase;

    public function test_checkout_rejects_an_available_copy_with_an_active_loan(): void
    {
        [$member, $firstCopy] = $this->prepareCheckout();

        $route = route('library.opac.circulation.checkout', ['tenant' => $member->tenant->code]);
        $request = ['member_id' => $member->id, 'book_copy_id' => $firstCopy->id];
        $this->post($route, $request)->assertRedirect();
        $this->assertSame('borrowed', $firstCopy->refresh()->status);

        $firstCopy->forceFill(['status' => 'available'])->save();

        $this->post($route, $request)->assertUnprocessable();
        $this->assertSame(1, $firstCopy->loans()->count());
        $this->assertSame('available', $firstCopy->refresh()->status);
    }

    public function test_organization_checkout_checks_actual_loans_when_member_counter_is_stale(): void
    {
        [$member, $firstCopy, $secondCopy] = $this->prepareCheckout(maxBooks: 1);
        $route = route('library.opac.organization.circulation.checkout', [
            'tenant' => $member->tenant->code,
            'organization' => $member->organization->code,
        ]);

        $this->post($route, ['member_id' => $member->id, 'book_copy_id' => $firstCopy->id])->assertRedirect();
        $loan = $member->loans()->sole();
        $this->assertInstanceOf(Loan::class, $loan);
        $this->assertSame((int) $member->organization_id, (int) $loan->organization_id);

        $member->forceFill(['current_loans_count' => 0])->save();

        $this->post($route, ['member_id' => $member->id, 'book_copy_id' => $secondCopy->id])->assertUnprocessable();

        $this->assertSame(1, $member->loans()->count());
        $this->assertSame('available', $secondCopy->refresh()->status);
    }

    public function test_organization_renewal_preserves_the_due_date_after_the_limit_is_reached(): void
    {
        $this->freezeTime();
        [$member, $copy] = $this->prepareCheckout();
        $parameters = [
            'tenant' => $member->tenant->code,
            'organization' => $member->organization->code,
        ];
        $this->post(route('library.opac.organization.circulation.checkout', $parameters), [
            'member_id' => $member->id,
            'book_copy_id' => $copy->id,
        ])->assertRedirect();

        $loan = $member->loans()->sole();
        $loan->update(['extension_count' => $loan->max_extensions - 1]);
        $expectedDueDate = $loan->due_date->copy()->addDays($member->loan_period_days)->toDateString();
        $route = route('library.opac.organization.circulation.extend', $parameters);
        $payload = ['loan_id' => $loan->id];

        $this->post($route, $payload)->assertRedirect();
        $this->post($route, $payload)->assertUnprocessable();

        $loan->refresh();
        $this->assertSame($loan->max_extensions, $loan->extension_count);
        $this->assertSame($expectedDueDate, $loan->due_date->toDateString());
    }

    public function test_organization_quick_return_replay_keeps_a_subsequent_checkout_borrowed(): void
    {
        [$member, $copy] = $this->prepareCheckout();
        $parameters = [
            'tenant' => $member->tenant->code,
            'organization' => $member->organization->code,
        ];
        $checkoutRoute = route('library.opac.organization.circulation.checkout', $parameters);
        $checkout = ['member_id' => $member->id, 'book_copy_id' => $copy->id];
        $this->post($checkoutRoute, $checkout)->assertRedirect();

        $returnedLoan = $member->loans()->sole();
        $returnRoute = route('library.opac.organization.circulation.return', $parameters);
        $return = ['loan_id' => $returnedLoan->id];
        $this->post($returnRoute, $return)->assertRedirect();

        $returnedLoan->refresh();
        $this->assertSame('returned', $returnedLoan->status);
        $this->assertSame((int) $member->user_id, (int) $returnedLoan->returned_by);
        $this->assertSame('available', $copy->refresh()->status);

        $this->post($checkoutRoute, $checkout)->assertRedirect();
        $this->post($returnRoute, $return)->assertUnprocessable();

        $activeLoan = $member->loans()->whereNull('return_date')->sole();
        $this->assertSame('borrowed', $activeLoan->status);
        $this->assertSame('borrowed', $copy->refresh()->status);
    }

    /**
     * @return array{Member, BookCopy, BookCopy}
     */
    private function prepareCheckout(int $maxBooks = 3): array
    {
        ['tenant' => $tenant, 'organization' => $organization, 'user' => $staff] =
            $this->makeTenantContext(['core', 'library']);

        $this->actingAs($staff->promoteToGlobalSuperAdmin());
        $member = Member::factory()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'user_id' => $staff->id,
            'status' => 'active',
            'max_books' => $maxBooks,
            'loan_period_days' => 7,
        ]);

        $book = Book::query()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'title' => 'Circulation test',
            'authors' => ['Test Author'],
            'is_active' => true,
        ]);

        $firstCopy = $book->copies()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'copy_number' => 'FIRST',
        ]);
        $secondCopy = $book->copies()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $organization->id,
            'copy_number' => 'SECOND',
        ]);

        return [$member, $firstCopy, $secondCopy];
    }
}
