<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Models\RentalCategory;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * D6 for the catalogue importer: a pack whose category is called "produkt" must not create a category
 * whose slug collides with `/wypozyczalnia/produkt/{produkt}` - and a second import of the same pack
 * must find that category again instead of creating a duplicate.
 */
class CatalogImportReservedCategorySlugTest extends TestCase
{
    use CatalogTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        $this->withoutMiddleware([ThrottleRequests::class]);
        $this->fakeImageHost();
    }

    public function test_a_category_called_produkt_is_stored_under_a_suffixed_slug_and_reused_on_reimport(): void
    {
        $org = $this->rentalTenant();
        $pack = fn (string $id, string $name) => $this->catalogFile([$this->product(['external_id' => $id, 'name' => $name, 'category' => ['name' => 'Produkt', 'slug' => 'produkt']])]);

        $this->artisan('catalog:import', ['organization' => (string) $org->id, 'file' => $pack('a', 'Młot A'), '--image-delay' => '0'])->assertExitCode(0);

        $slugs = RentalCategory::withoutGlobalScope('organization')->where('organization_id', $org->id)->pluck('slug')->all();
        $this->assertSame(['produkt-kategoria'], $slugs);

        $service = Service::withoutGlobalScope('organization')->where('organization_id', $org->id)->firstOrFail();
        $this->assertSame('/wypozyczalnia/produkt-kategoria/mlot-a', $service->publicUrl(false));

        // Second run (another product, same category): the category is found by its STORED slug - no second row, no unique violation.
        $this->artisan('catalog:import', ['organization' => (string) $org->id, 'file' => $pack('b', 'Szlifierka B'), '--image-delay' => '0'])->assertExitCode(0);

        $this->assertSame(1, RentalCategory::withoutGlobalScope('organization')->where('organization_id', $org->id)->count());
    }
}
