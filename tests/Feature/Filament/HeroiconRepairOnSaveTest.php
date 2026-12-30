<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Pages\SystemSettings;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\Page;
use App\Support\Settings\SettingsManager;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** A name the old icon list mangled is saved as the real one, wherever an icon is picked. */
class HeroiconRepairOnSaveTest extends TestCase
{
    use RefreshDatabase, ServiceFormTestSupport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpServiceFormTenant();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->tenant);
    }

    public function test_the_product_form(): void
    {
        $this->addLocation();
        $service = $this->rentalService(['icon' => 'arrowpointing-in']);

        $this->saveForm($this->openEdit($service))->assertHasNoFormErrors();

        $this->assertSame('arrows-pointing-in', $this->reload($service)->icon);
    }

    public function test_a_feature_list_block_of_a_page(): void
    {
        $page = Page::create([
            'organization_id' => $this->tenant->id,
            'title' => 'Atuty',
            'slug' => 'atuty',
            'layout' => PageLayout::DEFAULT,
            'content' => [['type' => 'feature_list', 'data' => [
                'layout' => 'grid',
                'features' => [['icon' => 'videcamera', 'title' => 'Podgląd', 'description' => 'Opis']],
            ]]],
        ]);

        Livewire::test(EditPage::class, ['record' => $page->getKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('video-camera', $page->fresh()->content[0]['data']['features'][0]['icon']);
    }

    public function test_the_location_types_of_the_system_settings(): void
    {
        $this->tenant->enableModule('bookings');
        $settings = app(SettingsManager::class);
        $settings->set('booking_wizard.service_location_types', [['name' => 'Parking', 'icon' => 'videcamera', 'description' => '']]);

        Livewire::test(SystemSettings::class)->call('saveBookingWizardSettings')->assertHasNoErrors();

        $this->assertSame('video-camera', $settings->serviceLocationTypes()[0]['icon']);
    }
}
