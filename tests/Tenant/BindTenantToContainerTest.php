<?php

namespace Tests\Tenant;

use App\Events\TenantSwitched;
use App\Http\Middleware\BindTenantToContainer;
use App\Support\CurrentTenant;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Modules\Core\Models\Tenant;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class BindTenantToContainerTest extends TestCase
{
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
}
