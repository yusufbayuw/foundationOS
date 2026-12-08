<?php

namespace Tests\Queue;

use App\Concerns\InteractsWithTenant;
use App\Console\Commands\Concerns\TenantProbeCommand;
use App\Queue\Middleware\WithTenantContext;
use App\Support\CurrentTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Modules\Core\Models\SubscriptionPlan;
use Modules\Core\Models\Tenant;
use Modules\Procurement\Models\Vendor;
use RuntimeException;
use Tests\TestCase;

class TenantAwareCaptureJob implements ShouldQueue
{
    use InteractsWithQueue, InteractsWithTenant, Queueable, SerializesModels;

    public static ?int $observedTenantId = null;

    public static int $observedVendorCount = 0;

    public function __construct()
    {
        $this->captureCurrentTenant();
    }

    public function handle(CurrentTenant $currentTenant): void
    {
        self::$observedTenantId = $currentTenant->id();
        self::$observedVendorCount = Vendor::count();
    }
}

class JobRestoresTenantContextTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(CurrentTenant::class)->forget();
        TenantAwareCaptureJob::$observedTenantId = null;
        TenantAwareCaptureJob::$observedVendorCount = 0;
    }

    protected function tearDown(): void
    {
        app(CurrentTenant::class)->forget();
        parent::tearDown();
    }

    protected function makeTenant(string $code): Tenant
    {
        $plan = SubscriptionPlan::firstOrCreate(
            ['code' => 'job-test'],
            ['name' => 'Job Test', 'included_modules' => ['core', 'procurement']],
        );

        return Tenant::create([
            'uuid' => (string) Str::uuid(),
            'code' => $code,
            'name' => ucfirst($code),
            'subscription_plan_id' => $plan->id,
        ]);
    }

    public function test_middleware_restores_tenant_context_during_handle(): void
    {
        $tenantA = $this->makeTenant('mid-a');
        $tenantB = $this->makeTenant('mid-b');

        Vendor::withoutTenantScope()->create(['tenant_id' => $tenantA->id, 'name' => 'A1']);
        Vendor::withoutTenantScope()->create(['tenant_id' => $tenantA->id, 'name' => 'A2']);
        Vendor::withoutTenantScope()->create(['tenant_id' => $tenantB->id, 'name' => 'B1']);

        $job = (new TenantAwareCaptureJob)->onTenant($tenantA);

        $middleware = $job->middleware();
        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithTenantContext::class, $middleware[0]);

        // simulate the queue worker calling the middleware → handle pipeline
        $middleware[0]->handle($job, function ($j) {
            $j->handle(app(CurrentTenant::class));
        });

        $this->assertSame($tenantA->id, TenantAwareCaptureJob::$observedTenantId);
        $this->assertSame(2, TenantAwareCaptureJob::$observedVendorCount);
        $this->assertNull(app(CurrentTenant::class)->id(), 'tenant context should be cleared after middleware finishes');

        // Sequential/nested worker calls must not inherit another tenant's team.
        $previousTeamId = getPermissionsTeamId();

        try {
            setPermissionsTeamId($tenantB->id);

            app(CurrentTenant::class)->forTenant($tenantB, function () use ($middleware, $job, $tenantA, $tenantB): void {
                $middleware[0]->handle($job, function ($j) use ($tenantA): void {
                    $this->assertSame($tenantA->id, (int) getPermissionsTeamId());
                    $j->handle(app(CurrentTenant::class));
                });
                $this->assertSame($tenantA->id, TenantAwareCaptureJob::$observedTenantId);
                $this->assertSame(2, TenantAwareCaptureJob::$observedVendorCount);
                $this->assertSame($tenantB->id, app(CurrentTenant::class)->id());
                $this->assertSame($tenantB->id, (int) getPermissionsTeamId());

                try {
                    $middleware[0]->handle($job, function () use ($tenantA): void {
                        $this->assertSame($tenantA->id, app(CurrentTenant::class)->id());
                        $this->assertSame($tenantA->id, (int) getPermissionsTeamId());

                        throw new RuntimeException('Injected queue failure');
                    });
                    $this->fail('The queue failure must propagate.');
                } catch (RuntimeException $exception) {
                    $this->assertSame('Injected queue failure', $exception->getMessage());
                }

                $this->assertSame($tenantB->id, app(CurrentTenant::class)->id());
                $this->assertSame($tenantB->id, (int) getPermissionsTeamId());
            });
        } finally {
            setPermissionsTeamId($previousTeamId);
        }

        $this->assertNull(app(CurrentTenant::class)->id());
        $this->assertSame($previousTeamId, getPermissionsTeamId());
    }

    public function test_dispatching_through_sync_queue_runs_inside_tenant_context(): void
    {
        $tenant = $this->makeTenant('sync');
        Vendor::withoutTenantScope()->create(['tenant_id' => $tenant->id, 'name' => 'one']);

        app(CurrentTenant::class)->set($tenant);

        Bus::dispatchSync(new TenantAwareCaptureJob);

        $this->assertSame($tenant->id, TenantAwareCaptureJob::$observedTenantId);
        $this->assertSame(1, TenantAwareCaptureJob::$observedVendorCount);
    }

    public function test_tenant_run_rejects_unknown_identifier_without_sql_error(): void
    {
        $tenant = $this->makeTenant('cli-known');
        app(CurrentTenant::class)->set($tenant);

        $exit = Artisan::call('tenant:run', [
            'tenant' => 'not-a-real-uuid',
            'cmd' => 'tests:tenant-probe',
        ]);

        $this->assertSame(1, $exit);
        $this->assertSame($tenant->id, app(CurrentTenant::class)->id());
    }

    public function test_tenant_run_command_executes_inside_target_tenant_context(): void
    {
        $tenantA = $this->makeTenant('cli-a');
        $tenantB = $this->makeTenant('cli-b');

        Vendor::withoutTenantScope()->create(['tenant_id' => $tenantB->id, 'name' => 'only-b']);

        app(CurrentTenant::class)->set($tenantA);

        Artisan::registerCommand(new TenantProbeCommand);

        $exit = Artisan::call('tenant:run', [
            'tenant' => (string) $tenantB->id,
            'cmd' => 'tests:tenant-probe',
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame($tenantB->id, TenantProbeCommand::$observedTenantId);
        $this->assertSame($tenantA->id, app(CurrentTenant::class)->id(), 'caller context should be restored');
    }
}
