<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Enums\ServiceType;
use App\Filament\Resources\ServiceResource\Pages\CreateService;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Livewire\Livewire;
use Tests\Feature\Catalog\CatalogTestHelpers;
use Tests\Feature\Filament\ServiceFormTestSupport;
use Tests\TestCase;

/**
 * The stored photo must already be on disk when the model is saved - in the admin form (create, edit,
 * per-tab save) and in the catalogue importer - or the cut-out flag would stay empty.
 */
class ProductCutoutFlowsTest extends TestCase
{
    use CatalogTestHelpers, RefreshDatabase, ServiceFormTestSupport;

    private function whitePng(): UploadedFile
    {
        $image = imagecreatetruecolor(120, 90);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, 40, 30, 80, 60, imagecolorallocate($image, 20, 20, 20));
        ob_start();
        imagepng($image);

        return UploadedFile::fake()->createWithContent('bialy.png', (string) ob_get_clean());
    }

    public function test_creating_a_product_in_the_panel_stores_the_flag(): void
    {
        $this->setUpServiceFormTenant();
        $this->addLocation();

        Livewire::test(CreateService::class)
            ->fillForm([
                'service_type' => ServiceType::ItemRental->value,
                'name' => 'Osuszacz',
                'slug' => 'osuszacz',
                'price_per_day' => 5,
                'quantity_total' => 1,
                'featured_image' => $this->whitePng(),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $service = Service::withoutGlobalScopes()->where('slug', 'osuszacz')->firstOrFail();

        $this->assertNotNull($service->featured_image);
        $this->assertTrue($service->featured_image_is_cutout);
    }

    public function test_replacing_and_removing_the_photo_in_the_edit_form_updates_the_flag(): void
    {
        $this->setUpServiceFormTenant();
        $service = $this->rentalService();

        $this->saveForm($this->openEdit($service)->fillForm(['featured_image' => $this->whitePng()]))->assertHasNoFormErrors();
        $this->assertTrue($this->reload($service)->featured_image_is_cutout);

        $this->saveForm($this->openEdit($service)->fillForm(['featured_image' => []]))->assertHasNoFormErrors();
        $this->assertNull($this->reload($service)->featured_image);
        $this->assertNull($this->reload($service)->featured_image_is_cutout);
    }

    public function test_the_importer_stores_the_flag(): void
    {
        $this->setUpCatalog();
        $this->withoutMiddleware([ThrottleRequests::class]);
        $org = $this->rentalTenant();

        $dir = sys_get_temp_dir().'/catalog-cutout-'.bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $white = $this->whitePng(); // the temporary file lives as long as this object
        file_put_contents($dir.'/white.png', (string) file_get_contents($white->getRealPath()));
        file_put_contents($dir.'/colour.png', $this->png(80, 80));

        $file = $this->catalogFile([
            $this->product(['name' => 'Biały', 'featured_image' => ['path' => 'white.png'], 'gallery' => []]),
            $this->product(['name' => 'Kolor', 'featured_image' => ['path' => 'colour.png'], 'gallery' => []]),
        ], $dir);

        $this->artisan('catalog:import', ['organization' => (string) $org->id, 'file' => $file, '--image-delay' => '0'])->assertExitCode(0);

        $flags = Service::withoutGlobalScopes()->where('organization_id', $org->id)->orderBy('id')->get()->pluck('featured_image_is_cutout', 'name')->all();

        $this->assertSame(['Biały' => true, 'Kolor' => false], $flags);
    }
}
