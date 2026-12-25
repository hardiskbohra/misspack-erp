<?php

namespace Tests\Integration;

use App\Events\ShipmentStatusChanged;
use App\Models\Client;
use App\Models\Project;
use App\Models\ProjectProduct;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Tests\Support\IsolatedDatabase;
use Tests\TestCase;

/** Project-linked shipment lines may be free-text while selected links stay scoped. */
class ShipmentCustomProductTest extends TestCase
{
    use IsolatedDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedDatabase();
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]), Artisan::output());

        $user = User::create([
            'name' => 'Shipment manager',
            'email' => 'shipment-custom-product@example.test',
            'password' => 'fixture',
            'role' => 'admin',
            'access_profile' => 'custom',
            'permissions' => ['operations.manage'],
        ]);
        $this->actingAs($user);

        $client = Client::create(['client_number' => 'CUSTOM-SHIP-CLIENT', 'company_name' => 'Fictional shipment customer']);
        $this->project = Project::forceCreate([
            'project_number' => 'CUSTOM-SHIP-PROJECT',
            'client_id' => $client->id,
            'name' => 'Fictional shipment project',
            'status' => 'planned',
            'stage' => 'setup',
            'currency' => 'INR',
        ]);
    }

    /** @param array<int, array<string, mixed>> $items */
    private function payload(array $items, string $shipmentNumber = 'CUSTOM-PRODUCT-SHIP'): array
    {
        return [
            'shipment_number' => $shipmentNumber,
            'identity_name' => 'Fictional project shipment',
            'shipment_type' => 'domestic',
            'shipment_mode' => 'courier',
            'status' => 'planning',
            'project_id' => $this->project->id,
            'client_id' => $this->project->client_id,
            'currency' => 'INR',
            'cost_borne_by' => 'misspack',
            'items' => $items,
        ];
    }

    public function test_project_shipment_can_save_known_and_custom_product_lines_together(): void
    {
        $knownProduct = ProjectProduct::create([
            'project_id' => $this->project->id,
            'product_name' => 'Known project product',
            'quantity' => 10,
        ]);
        $payload = $this->payload([
            [
                'project_product_id' => $knownProduct->id,
                'product_name' => $knownProduct->product_name,
                'quantity' => 3,
                'unit' => 'pcs',
            ],
            [
                'product_name' => 'Manually entered product outside the project list',
                'sku' => 'CUSTOM-LINE-01',
                'quantity' => 2,
                'unit' => 'pcs',
            ],
        ]);

        $response = $this->from(route('shipments.create', ['project_id' => $this->project->id]))
            ->post(route('shipments.store'), $payload);

        $shipment = Shipment::query()->where('shipment_number', 'CUSTOM-PRODUCT-SHIP')->firstOrFail();
        $response->assertRedirect(route('shipments.show', $shipment))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('shipment_items', [
            'shipment_id' => $shipment->id,
            'project_product_id' => $knownProduct->id,
            'product_name' => 'Known project product',
        ]);
        $this->assertDatabaseHas('shipment_items', [
            'shipment_id' => $shipment->id,
            'project_product_id' => null,
            'product_name' => 'Manually entered product outside the project list',
            'sku' => 'CUSTOM-LINE-01',
        ]);

        $updatePayload = $payload;
        $updatePayload['items'][1]['product_name'] = 'Updated manually entered product';
        $this->from(route('shipments.edit', $shipment))
            ->put(route('shipments.update', $shipment), $updatePayload)
            ->assertRedirect(route('shipments.show', $shipment))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('shipment_items', [
            'shipment_id' => $shipment->id,
            'project_product_id' => null,
            'product_name' => 'Updated manually entered product',
            'sku' => 'CUSTOM-LINE-01',
        ]);

        // Saving a free-text line does not weaken the existing first-dispatch
        // identity check; staff still need to resolve it before dispatch.
        $dispatchPayload = $updatePayload;
        $dispatchPayload['status'] = 'picked_up';
        $this->from(route('shipments.edit', $shipment))
            ->put(route('shipments.update', $shipment), $dispatchPayload)
            ->assertRedirect(route('shipments.edit', $shipment))
            ->assertSessionHasErrors('status');

        $this->assertSame('planning', $shipment->fresh()->status);
        $this->assertStringContainsString('Line 2 is not linked to a project product.', session('errors')->first('status'));
    }

    public function test_project_shipment_without_product_lines_can_still_change_status(): void
    {
        Event::fake([ShipmentStatusChanged::class]);
        $shipment = Shipment::create([
            'shipment_number' => 'EMPTY-PRODUCT-SHIP',
            'identity_name' => 'Fictional shipment with no product lines',
            'shipment_type' => 'domestic',
            'shipment_mode' => 'courier',
            'project_id' => $this->project->id,
            'client_id' => $this->project->client_id,
            'status' => 'planning',
            'currency' => 'INR',
            'cost_borne_by' => 'misspack',
        ]);

        $this->from(route('shipments.index'))
            ->post(route('shipments.history.store', $shipment), [
                '_list_status_modal' => '1',
                '_list_shipment_id' => (string) $shipment->id,
                '_expected_status' => 'planning',
                'status' => 'picked_up',
                'remarks' => 'Fictional status update without product lines',
                'is_public' => '0',
                'notify_client' => '0',
            ])
            ->assertRedirect(route('shipments.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('shipment_readiness_warning', fn ($warning) => is_array($warning)
                && in_array('No shipment product lines are recorded. Add them if this shipment carries goods.', $warning['issues'] ?? [], true));

        $this->assertSame('picked_up', $shipment->fresh()->status);
        $this->assertSame(0, $shipment->items()->count());
        $this->assertSame(1, $shipment->histories()->count());
    }

    public function test_explicit_project_product_link_must_belong_to_the_selected_project(): void
    {
        $otherProject = Project::forceCreate([
            'project_number' => 'CUSTOM-SHIP-OTHER',
            'client_id' => $this->project->client_id,
            'name' => 'Another fictional project',
            'status' => 'planned',
            'stage' => 'setup',
            'currency' => 'INR',
        ]);
        $foreignProduct = ProjectProduct::create([
            'project_id' => $otherProject->id,
            'product_name' => 'Product from another project',
            'quantity' => 5,
        ]);
        $payload = $this->payload([[
            'project_product_id' => $foreignProduct->id,
            'product_name' => $foreignProduct->product_name,
            'quantity' => 1,
            'unit' => 'pcs',
        ]], 'CUSTOM-PRODUCT-INVALID');

        $this->from(route('shipments.create', ['project_id' => $this->project->id]))
            ->post(route('shipments.store'), $payload)
            ->assertSessionHasErrors('items.0.project_product_id');

        $this->assertDatabaseMissing('shipments', ['shipment_number' => 'CUSTOM-PRODUCT-INVALID']);
    }
}
