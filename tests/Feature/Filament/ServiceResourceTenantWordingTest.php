<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ServiceResource\Pages\CreateService;
use App\Filament\Resources\ServiceResource\Pages\ListServices;
use App\Models\Organization;
use App\Models\User;
use Filament\Forms\Components\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Offer phase 3, fix round C: every label of the product form and table that NAMES the item follows the
 * tenant's `booking_type` through App\Support\Terminology - not only the resource's navigation label. A pure
 * rental tenant used to see "Nazwa usługi" in its product list. Labels that are about ONE type only
 * (time-slot price / duration, rental units) are deliberately not touched.
 */
class ServiceResourceTenantWordingTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}> */
    public static function tenants(): array
    {
        return [
            'rental' => ['item_rental', 'Nazwa produktu', 'Typ produktu', 'Ikona produktu', 'Cechy produktu (automatyczne)', 'Co zawiera produkt'],
            'time slot' => ['time_slot', 'Nazwa usługi', 'Typ usługi', 'Ikona usługi', 'Cechy usługi (automatyczne)', 'Co zawiera usługa'],
            'mixed' => ['both', 'Nazwa pozycji', 'Typ pozycji', 'Ikona pozycji', 'Cechy pozycji (automatyczne)', 'Co zawiera pozycja'],
        ];
    }

    private function actAsAdminOf(string $bookingType): Organization
    {
        foreach (['super-admin', 'admin', 'staff'] as $name) {
            Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $org = $bookingType === 'item_rental'
            ? Organization::factory()->equipmentRental()->create()
            : Organization::factory()->create(['booking_type' => $bookingType]);
        session(['tenant_id' => $org->id]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($org->id, ['role' => 'admin']);
        $this->actingAs($admin);

        return $org;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tenants')]
    public function test_the_table_column_and_the_form_fields_use_the_tenants_word(string $bookingType, string $name, string $type, string $icon, string $block, string $heading): void
    {
        $this->actAsAdminOf($bookingType);

        $list = Livewire::test(ListServices::class)->assertSuccessful();
        $this->assertSame($name, (string) $list->instance()->getTable()->getColumn('name')->getLabel(), 'table column header');

        $create = Livewire::test(CreateService::class)->assertSuccessful();
        $create->assertSee("{$type} nie może być zmieniony po utworzeniu"); // the helper under the type select
        $fields = $create->instance()->getSchema('form')->getFlatFields(withHidden: true);

        $this->assertSame($name, (string) $fields['name']->getLabel(), 'name field');
        $this->assertSame($type, (string) $fields['service_type']->getLabel(), 'type field');
        $this->assertSame($icon, (string) $fields['icon']->getLabel(), 'icon field');

        /** @var Builder $content */
        $content = $fields['content'];
        $featuresBlock = $content->getBlock('service_features');
        $this->assertSame($block, (string) $featuresBlock->getLabel(), 'the automatic features block in the picker');

        $blockFields = collect($featuresBlock->getChildSchema()->getComponents())->keyBy(fn ($component) => $component->getName());
        $this->assertSame($heading, $blockFields['heading']->getDefaultState(), 'default heading of the block');
    }

    public function test_the_english_locale_has_a_word_for_every_variant(): void
    {
        app()->setLocale('en');

        foreach ([
            'item_rental' => 'Product name',
            'time_slot' => 'Service name',
            'both' => 'Item name',
        ] as $bookingType => $expected) {
            $this->actAsAdminOf($bookingType);

            $list = Livewire::test(ListServices::class)->assertSuccessful();
            $this->assertSame($expected, (string) $list->instance()->getTable()->getColumn('name')->getLabel(), $bookingType);
        }
    }
}
