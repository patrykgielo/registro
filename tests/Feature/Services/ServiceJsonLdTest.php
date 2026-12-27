<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Location;
use App\Models\Organization;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * Product-page JSON-LD describes THE TENANT: its own business name and the area it serves - never the
 * platform's name nor a hard-coded city.
 */
class ServiceJsonLdTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        $this->org = Organization::factory()->equipmentRental()->create([
            'name' => 'Wypożyczalnia X',
            'slug' => 'wypox',
            'owner_id' => User::factory(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function schemaFor(array $attributes = []): array
    {
        $service = Service::factory()->itemRental()->create($attributes + [
            'organization_id' => $this->org->id,
            'slug' => 'mlot',
            'is_active' => true,
            'area_served' => null,
        ]);

        $response = $this->get('http://wypox.registro.local'.$service->publicUrl(false));
        $response->assertOk();

        return json_decode($response->viewData('schemaService'), true, flags: JSON_THROW_ON_ERROR);
    }

    private int $branchOrder = 0;

    private function branch(string $city, bool $active = true): void
    {
        // Explicit sort_order: the factory randomises it and activeLocations() orders by it.
        Location::factory()->create(['organization_id' => $this->org->id, 'name' => "Oddział {$city}", 'city' => $city, 'is_active' => $active, 'sort_order' => ++$this->branchOrder]);
    }

    public function test_the_provider_is_the_tenant_not_the_platform(): void
    {
        $schema = $this->schemaFor();

        $this->assertSame('Wypożyczalnia X', $schema['provider']['name']);
        $this->assertNotSame('Registro', $schema['provider']['name']);
    }

    public function test_a_brand_name_override_wins(): void
    {
        Setting::withoutGlobalScope('organization')->create([
            'organization_id' => $this->org->id,
            'group' => 'design',
            'key' => 'brand_name_override',
            'value' => ['Marka Publiczna'],
        ]);

        $this->assertSame('Marka Publiczna', $this->schemaFor()['provider']['name']);
    }

    public function test_the_products_own_area_is_used_first(): void
    {
        $this->branch('Gdańsk');

        $schema = $this->schemaFor(['area_served' => 'Trójmiasto']);

        $this->assertSame(['@type' => 'City', 'name' => 'Trójmiasto'], $schema['provider']['areaServed']);
    }

    public function test_without_a_product_area_the_cities_of_active_branches_are_listed(): void
    {
        $this->branch('Gdańsk');
        $this->branch('Sopot');
        $this->branch('Gdynia', active: false);

        $schema = $this->schemaFor();

        $this->assertSame(
            [['@type' => 'City', 'name' => 'Gdańsk'], ['@type' => 'City', 'name' => 'Sopot']],
            array_values($schema['provider']['areaServed']),
        );
    }

    public function test_without_any_area_the_node_is_omitted_instead_of_guessed(): void
    {
        $schema = $this->schemaFor();

        $this->assertArrayNotHasKey('areaServed', $schema['provider']);
        $this->assertStringNotContainsString('Poznań', json_encode($schema, JSON_UNESCAPED_UNICODE));
    }
}
