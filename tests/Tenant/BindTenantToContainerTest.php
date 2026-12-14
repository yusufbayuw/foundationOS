<?php

namespace Tests\Tenant;

use App\Events\TenantSwitched;
use App\Http\Middleware\BindTenantToContainer;
use App\Support\CurrentTenant;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class BindTenantToContainerTest extends TestCase
{
    public function test_tenant_switch_audit_listener_registered_once(): void
    {
        $this->assertCount(1, Event::getListeners(TenantSwitched::class));
    }

    public function test_request_restores_prior_context_even_when_downstream_throws(): void
    {
        Event::fake([TenantSwitched::class]);

        $current = app(CurrentTenant::class);
        $current->set(101);
        $tenant = new Tenant;
        $tenant->forceFill(['id' => 202]);

        Filament::shouldReceive('getTenant')->andReturn($tenant);

        $middleware = new BindTenantToContainer($current);
        $request = Request::create('/');

        try {
            $response = $middleware->handle($request, function () use ($current): Response {
                $this->assertSame(202, $current->id());

                return new Response;
            });

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(101, $current->id());

            try {
                $middleware->handle($request, function () use ($current): Response {
                    $this->assertSame(202, $current->id());

                    throw new RuntimeException('Injected downstream failure');
                });
                $this->fail('The downstream exception must propagate.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Injected downstream failure', $exception->getMessage());
            }

            $this->assertSame(101, $current->id());
        } finally {
            $current->forget();
        }
    }

    public function test_session_records_switch_after_context_is_restored(): void
    {
        Event::fake([TenantSwitched::class]);

        $user = new User;
        $user->forceFill(['id' => 404]);
        $this->actingAs($user);

        $current = app(CurrentTenant::class);
        $current->forget();
        $tenantA = new Tenant;
        $tenantA->forceFill(['id' => 202]);
        $tenantB = new Tenant;
        $tenantB->forceFill(['id' => 303]);
        $activeTenant = $tenantA;

        Filament::shouldReceive('getTenant')->andReturnUsing(function () use (&$activeTenant): Tenant {
            return $activeTenant;
        });

        $session = app('session')->driver();
        $middleware = new BindTenantToContainer($current);

        try {
            $requestA = Request::create('/');
            $requestA->setLaravelSession($session);
            $middleware->handle($requestA, fn (): Response => new Response);

            $activeTenant = $tenantB;
            $requestB = Request::create('/');
            $requestB->setLaravelSession($session);
            $middleware->handle($requestB, fn (): Response => new Response);

            Event::assertDispatched(TenantSwitched::class, fn (TenantSwitched $event): bool => $event->previousTenantId === 202
                && $event->newTenantId === 303
                && $event->userId === 404);
        } finally {
            $current->forget();
        }
    }
}
