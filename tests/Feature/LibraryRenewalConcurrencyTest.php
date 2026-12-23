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

class LibraryRenewalConcurrencyTest extends TestCase
{
    public function test_competing_renewal_waits_for_loan_before_checking_the_limit(): void
    {
        $primary = DB::connection();
        $database = 'foundationos_testing';

        if (! $this->app->environment('testing') || $primary->getDriverName() !== 'pgsql'
            || $primary->getDatabaseName() !== $database) {
            $this->markTestSkipped('Requires the migrated PostgreSQL CI database.');
        }

        $this->assertSame($database, $primary->scalar('select current_database()'));
        $this->assertSame(0, $primary->transactionLevel());
        $this->assertTrue(Schema::hasTable('loans'));

        $this->freezeTime();
        $uuid = (string) Str::uuid();
        $email = 'library-renewal-'.$uuid.'@example.test';
        $competitorName = 'library_renewal_competitor';

        Model::withoutEvents(function () use ($primary, $uuid, $email, $competitorName): void {
            try {
                $tenant = Tenant::query()->create([
                    'uuid' => $uuid,
                    'code' => 'renewal-'.Str::random(8),
                    'name' => 'Renewal test tenant',
                ]);
                $staff = User::factory()->create(['email' => $email])->promoteToGlobalSuperAdmin();
                $member = Member::factory()->create([
                    'tenant_id' => $tenant->id,
                    'user_id' => $staff->id,
                    'status' => 'active',
                    'loan_period_days' => 7,
                ]);
                $book = Book::query()->create([
                    'tenant_id' => $tenant->id,
                    'title' => 'Renewal test book',
                    'authors' => ['Test Author'],
                    'is_active' => true,
                ]);
                $copy = $book->copies()->create([
                    'tenant_id' => $tenant->id,
                    'copy_number' => 'RENEWAL',
                    'status' => 'borrowed',
                ]);
                $dueDate = now()->addDays(5);
                $loan = Loan::query()->create([
                    'tenant_id' => $tenant->id,
                    'member_id' => $member->id,
                    'book_copy_id' => $copy->id,
                    'loan_date' => now()->toDateString(),
                    'due_date' => $dueDate->toDateString(),
                    'extension_count' => 1,
                    'max_extensions' => 2,
                    'status' => 'borrowed',
                ]);

                $config = $primary->getConfig();
                $config['name'] = $competitorName;
                $competitor = DB::connectUsing($competitorName, $config);
                $this->assertNotSame($primary->scalar('select pg_backend_pid()'), $competitor->scalar('select pg_backend_pid()'));
                $competitor->statement("SET lock_timeout = '750ms'");

                $route = route('library.opac.circulation.extend', ['tenant' => $tenant->code]);
                $payload = ['loan_id' => $loan->id];
                $this->actingAs($staff)->withoutExceptionHandling();

                $primary->transaction(function () use ($competitorName, $route, $payload): void {
                    $this->post($route, $payload)->assertRedirect();

                    DB::usingConnection($competitorName, function () use ($route, $payload): void {
                        try {
                            $this->post($route, $payload);
                            $this->fail('The competing renewal should wait for the loan lock.');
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
                $this->assertSame(2, $loan->extension_count);
                $this->assertSame($dueDate->copy()->addDays(7)->toDateString(), $loan->due_date->toDateString());
                $this->assertSame('borrowed', $loan->status);
            } finally {
                DB::purge($competitorName);
                $primary->table('tenants')->where('uuid', $uuid)->delete();
                $primary->table('users')->where('email', $email)->delete();
            }
        });
    }
}
