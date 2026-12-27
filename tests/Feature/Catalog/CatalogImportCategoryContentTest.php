<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Models\RentalCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Offer phase 4A: re-importing into a category keeps the text the owner wrote for its page. */
class CatalogImportCategoryContentTest extends TestCase
{
    use CatalogTestHelpers;
    use RefreshDatabase;

    public function test_an_import_does_not_overwrite_the_page_content_of_an_existing_category(): void
    {
        $this->setUpCatalog();
        $this->fakeImageHost();
        $org = $this->rentalTenant();

        $owned = [
            'description' => 'Opis wlasciciela',
            'body' => '<p>Tresc wlasciciela</p>',
            'meta_title' => 'Tytul wlasciciela',
            'meta_description' => 'Meta wlasciciela',
        ];
        $category = RentalCategory::create(['organization_id' => $org->id, 'name' => 'Narzedzia', 'slug' => 'narzedzia', 'is_active' => true] + $owned);

        $file = $this->catalogFile([$this->product(['category' => [
            'name' => 'Narzedzia z paczki', 'slug' => 'narzedzia', 'description' => 'Opis z paczki',
        ]])]);

        $this->artisan('catalog:import', ['organization' => (string) $org->id, 'file' => $file, '--image-delay' => '0'])->assertExitCode(0);

        $fresh = RentalCategory::withoutGlobalScope('organization')->findOrFail($category->id);

        $this->assertSame($owned, $fresh->only(array_keys($owned)));
        $this->assertSame(1, $fresh->services()->withoutGlobalScope('organization')->count(), 'the product did land in this category');
    }
}
