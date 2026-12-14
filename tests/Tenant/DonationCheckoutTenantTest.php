<?php

namespace Tests\Tenant;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Modules\Donation\Contracts\PaymentGateway;
use Modules\Donation\Models\Campaign;
use Tests\Concerns\CreatesTenantForTests;
use Tests\TestCase;

class DonationCheckoutTenantTest extends TestCase
{
    use CreatesTenantForTests;
    use LazilyRefreshDatabase;

    public function test_checkout_rejects_foreign_campaign_before_writes_or_gateway_call(): void
    {
        $tenantA = $this->makeTenantContext(['core', 'donation'])['tenant'];
        $tenantB = $this->makeTenantContext(['core', 'donation'])['tenant'];
        $campaign = Campaign::withoutTenantScope()->create([
            'tenant_id' => $tenantB->id,
            'code' => 'campaign-b',
            'name' => 'Campaign B',
        ]);

        $gateway = $this->mock(PaymentGateway::class);
        $gateway->shouldReceive('createDonationTransaction')->once()->andReturn(['reference' => 'fixture-reference']);

        $payload = [
            'tenant_id' => $tenantA->id,
            'campaign_id' => $campaign->id,
            'amount' => 10000,
        ];

        $this->postJson('/donation/checkout', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['details' => ['campaign_id']]]);

        $this->assertDatabaseCount('donors', 0);
        $this->assertDatabaseCount('donations', 0);

        $payload['tenant_id'] = $tenantB->id;
        $response = $this->postJson('/donation/checkout', $payload)->assertCreated();

        $this->assertDatabaseHas('donations', [
            'id' => $response->json('donation_id'),
            'tenant_id' => $tenantB->id,
            'campaign_id' => $campaign->id,
            'payment_reference' => 'fixture-reference',
        ]);
        $this->assertDatabaseHas('donors', ['tenant_id' => $tenantB->id]);
        $this->assertDatabaseCount('donors', 1);
    }
}
