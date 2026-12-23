<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Library\Models\Book;
use Modules\Library\Models\Loan;
use Modules\Library\Models\Member;
use Tests\TestCase;

class LibraryCheckoutConcurrencyTest extends TestCase
{
    public function test_competing_checkouts_wait_for_copy_and_member_before_writing(): void
    {
        $primary = DB::connection();
        $database = 'foundationos_testing';

        if (! $this->app->environment('testing') || $primary->getDriverName() !== 'pgsql'
            || $primary->getDatabaseName() !== $database) {
            $this->markTestSkipped('Requires the migrated PostgreSQL CI database.');
        }

        $this->assertSame($database, $primary->scalar('select current_database()'));
        $this->assertSame(0, $primary->transactionLevel());
        $this->assertTrue(Schema::hasTable('loans') && Schema::hasTable('book_copies'));

        $uuid = (string) Str::uuid();
        $competitorName = 'library_checkout_competitor';
        $emails = ['library-staff-'.$uuid.'@example.test', 'library-member-'.$uuid.'@example.test'];

        Model::withoutEvents(function () use ($primary, $uuid, $competitorName, $emails): void {
            try {
                $tenant = Tenant::query()->create([
                    'uuid' => $uuid,
                    'code' => 'library-'.Str::random(8),
                    'name' => 'Circulation test tenant',
                ]);
                $staff = User::factory()->create(['email' => $emails[0]])->promoteToGlobalSuperAdmin();
                $otherUser = User::factory()->create(['email' => $emails[1]]);

                $member = Member::factory()->create([
                    'tenant_id' => $tenant->id,
                    'user_id' => $staff->id,
                    'status' => 'active',
                    'max_books' => 1,
                ]);
                $otherMember = Member::factory()->create([
                    'tenant_id' => $tenant->id,
                    'user_id' => $otherUser->id,
                    'status' => 'active',
                ]);

                $book = Book::query()->create([
                    'tenant_id' => $tenant->id,
                    'title' => 'Two circulation desks',
                    'authors' => ['Test Author'],
                    'is_active' => true,
                ]);
                $copy = $book->copies()->create(['tenant_id' => $tenant->id, 'copy_number' => 'WINNER']);
                $otherCopy = $book->copies()->create(['tenant_id' => $tenant->id, 'copy_number' => 'AVAILABLE']);

                $config = $primary->getConfig();
                $config['name'] = $competitorName;
                $competitor = DB::connectUsing($competitorName, $config);
                $this->assertSame($competitorName, $competitor->getName());
                $this->assertNotSame($primary->scalar('select pg_backend_pid()'), $competitor->scalar('select pg_backend_pid()'));
                $competitor->statement("SET lock_timeout = '750ms'");

                $route = route('library.opac.circulation.checkout', ['tenant' => $tenant->code]);
                $checkout = ['member_id' => $member->id, 'book_copy_id' => $copy->id];
                $competing = [
                    'book_copies' => ['member_id' => $otherMember->id, 'book_copy_id' => $copy->id],
                    'members' => ['member_id' => $member->id, 'book_copy_id' => $otherCopy->id],
                ];
                $this->actingAs($staff)->withoutExceptionHandling();

                $primary->transaction(function () use ($competitorName, $route, $checkout, $competing): void {
                    $this->post($route, $checkout)->assertRedirect();

                    DB::usingConnection($competitorName, function () use ($route, $competing): void {
                        foreach ($competing as $table => $payload) {
                            try {
                                $this->post($route, $payload);
                                $this->fail('The competing checkout should wait for the '.$table.' lock.');
                            } catch (QueryException $exception) {
                                $this->assertSame('55P03', $exception->errorInfo[0]);
                                $this->assertStringContainsString('"'.$table.'"', $exception->getSql());
                                $this->assertStringContainsString('for update', strtolower($exception->getSql()));
                            }
                        }
                    });
                });

                $this->withExceptionHandling();
                DB::usingConnection($competitorName, function () use ($route, $competing): void {
                    foreach ($competing as $payload) {
                        $this->post($route, $payload)->assertUnprocessable();
                    }
                });

                $loan = Loan::withoutTenantScope()->where('tenant_id', $tenant->id)->sole();
                $this->assertSame((int) $member->id, (int) $loan->member_id);
                $this->assertSame((int) $copy->id, (int) $loan->book_copy_id);
                $this->assertSame('borrowed', $copy->refresh()->status);
                $this->assertSame('available', $otherCopy->refresh()->status);
            } finally {
                DB::purge($competitorName);
                $primary->table('tenants')->where('uuid', $uuid)->delete();
                $primary->table('users')->whereIn('email', $emails)->delete();
            }
        });
    }
}
