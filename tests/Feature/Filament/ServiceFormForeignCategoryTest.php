<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\ServiceType;
use App\Filament\Resources\ServiceResource\Pages\CreateService;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The category `Select` offers only this tenant's categories, but the submitted id is Livewire state and
 * can be tampered with: another organization's category would put ITS slug into this tenant's public
 * address (offer phase 3, fix round A2). The form must reject it - and a non-existent id - not just hide it.
 */
class ServiceFormForeignCategoryTest extends TestCase
{
    use RefreshDatabase, ServiceFormTestSupport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpServiceFormTenant();
        $this->addLocation();
    }

    /** @return array<string, mixed> */
    private function rentalPayload(?int $categoryId): array
    {
        return [
            'service_type' => ServiceType::ItemRental->value,
            'name' => 'Wiertarka',
            'slug' => 'wiertarka',
            'price_per_day' => 100,
            'quantity_total' => 1,
            'rental_category_id' => $categoryId,
        ];
    }

    private function foreignCategory(): RentalCategory
    {
        $other = Organization::factory()->equipmentRental()->create(['owner_id' => User::factory()]);

        return RentalCategory::create(['organization_id' => $other->id, 'name' => 'Cudza', 'slug' => 'cudza', 'is_active' => true]);
    }

    public function test_a_category_of_another_organization_is_rejected_on_create(): void
    {
        $foreign = $this->foreignCategory();

        Livewire::test(CreateService::class)
            ->fillForm($this->rentalPayload($foreign->id))
            ->call('create')
            ->assertHasFormErrors(['rental_category_id']);

        $this->assertSame(0, Service::withoutGlobalScopes()->where('slug', 'wiertarka')->count());
    }

    public function test_a_category_of_another_organization_is_rejected_on_edit(): void
    {
        $service = $this->rentalService();
        $foreign = $this->foreignCategory();
        $before = $service->rental_category_id;

        $this->openEdit($service)
            ->fillForm(['rental_category_id' => $foreign->id])
            ->call('save')
            ->assertHasFormErrors(['rental_category_id']);

        $this->assertSame($before, $this->reload($service)->rental_category_id);
    }

    public function test_a_category_id_that_does_not_exist_is_rejected(): void
    {
        Livewire::test(CreateService::class)
            ->fillForm($this->rentalPayload(999999))
            ->call('create')
            ->assertHasFormErrors(['rental_category_id']);
    }

    public function test_the_tenants_own_category_and_no_category_still_save(): void
    {
        Livewire::test(CreateService::class)
            ->fillForm($this->rentalPayload($this->category()->id))
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame($this->category()->id, Service::withoutGlobalScopes()->where('slug', 'wiertarka')->value('rental_category_id'));

        Livewire::test(CreateService::class)
            ->fillForm(['slug' => 'mlot', 'name' => 'Młot'] + $this->rentalPayload(null))
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertNull(Service::withoutGlobalScopes()->where('slug', 'mlot')->value('rental_category_id'));
    }
}
