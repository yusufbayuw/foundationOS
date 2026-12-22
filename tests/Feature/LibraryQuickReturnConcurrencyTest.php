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
use Modules\Library\Models\Member;
use Tests\TestCase;

class LibraryQuickReturnConcurrencyTest extends TestCase
{
    public function test_competing_quick_return_waits_for_the_loan_and_keeps_the_winning_staff_member(): void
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

        $this->freezeTime();
        $uuid = (string) Str::uuid();
        $emails = ['return-first-'.$uuid.'@example.test', 'return-second-'.$uuid.'@example.test'];
        $competitorName = 'library_quick_return_competitor';

        Model::withoutEvents(function () use ($primary, $uuid, $emails, $competitorName): void {
            try {
                $tenant = Tenant::query()->create([
                    'uuid' => $uuid,
                    'code' => 'return-'.Str::random(8),
                    'name' => 'Quick return test tenant',
                ]);
                $firstStaff = User::factory()->create(['email' => $emails[0]])->promoteToGlobalSuperAdmin();
                $secondStaff = User::factory()->create(['email' => $emails[1]])->promoteToGlobalSuperAdmin();
                $member = Member::factory()->create([
                    'tenant_id' => $tenant->id,
                    'user_id' => $firstStaff->id,
                    'status' => 'active',
                ]);
                $book = Book::query()->create([
                    'tenant_id' => $tenant->id,
                    'title' => 'Quick return test book',
                    'authors' => ['Test Author'],
                    'is_active' => true,
                ]);
                $copy = $book->copies()->create([
                    'tenant_id' => $tenant->id,
                    'copy_number' => 'RETURN',
                ]);
                $parameters = ['tenant' => $tenant->code];
                $this->actingAs($firstStaff)->withoutExceptionHandling();
                $this->post(route('library.opac.circulation.checkout', $parameters), [
                    'member_id' => $member->id,
                    'book_copy_id' => $copy->id,
                ])->assertRedirect();

                $loan = $member->loans()->sole();
                $route = route('library.opac.circulation.return', $parameters);
                $payload = ['loan_id' => $loan->id];
                $config = $primary->getConfig();
                $config['name'] = $competitorName;
                $competitor = DB::connectUsing($competitorName, $config);
                $this->assertNotSame($primary->scalar('select pg_backend_pid()'), $competitor->scalar('select pg_backend_pid()'));
                $competitor->statement("SET lock_timeout = '750ms'");

                $primary->transaction(function () use ($competitorName, $route, $payload, $secondStaff): void {
                    $this->post($route, $payload)->assertRedirect();
                    $this->actingAs($secondStaff);

                    DB::usingConnection($competitorName, function () use ($route, $payload): void {
                        try {
                            $this->post($route, $payload);
                            $this->fail('The competing return should wait for the loan lock.');
                        } catch (QueryException $exception) {
                            $this->assertSame('55P03', $exception->errorInfo[0]);
                            $this->assertStringContainsString('"loans"', $exception->getSql());
                            $this->assertStringContainsString('for update', strtolower($exception->getSql()));
                        }
                    });
                });

                $this->withExceptionHandling();
                DB::usingConnection($competitorName, function () use ($route, $payload): void {
                    $this->post($route, $payload)->assertUnprocessable();
                });

                $loan->refresh();
                $this->assertSame('returned', $loan->status);
                $this->assertSame((int) $firstStaff->id, (int) $loan->returned_by);
                $this->assertSame(now()->toDateString(), $loan->return_date->toDateString());
                $this->assertSame('available', $copy->refresh()->status);
            } finally {
                DB::purge($competitorName);
                $primary->table('tenants')->where('uuid', $uuid)->delete();
                $primary->table('users')->whereIn('email', $emails)->delete();
            }
        });
    }
}
