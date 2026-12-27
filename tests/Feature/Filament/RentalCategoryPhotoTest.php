<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\CategoryTileLayout;
use App\Filament\Pages\SystemSettings;
use App\Filament\Resources\RentalCategoryResource\Pages\CreateRentalCategory;
use App\Filament\Resources\RentalCategoryResource\Pages\EditRentalCategory;
use App\Filament\Resources\RentalCategoryResource\Pages\ListRentalCategories;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\User;
use App\Support\Settings\SettingsManager;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Offer phase 4B in the panel: category photo, category order, site-wide tile layout. */
class RentalCategoryPhotoTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super-admin', 'admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->org = Organization::factory()->equipmentRental()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);
        Filament::setTenant($this->org);
    }

    private function create(UploadedFile $file): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test(CreateRentalCategory::class)
            ->fillForm(['name' => 'Agregaty', 'slug' => 'agregaty', 'image' => $file])
            ->call('create');
    }

    public function test_an_uploaded_photo_is_stored_in_categories_and_judged_for_a_white_background(): void
    {
        $image = imagecreatetruecolor(120, 90);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, 40, 30, 80, 60, imagecolorallocate($image, 20, 20, 20));
        ob_start();
        imagepng($image);

        $this->create(UploadedFile::fake()->createWithContent('agregat.png', (string) ob_get_clean()))
            ->assertHasNoFormErrors();

        $category = RentalCategory::where('slug', 'agregaty')->firstOrFail();
        $this->assertStringStartsWith('categories/', (string) $category->image);
        Storage::disk('public')->assertExists($category->image);
        $this->assertTrue($category->image_is_cutout);
    }

    public function test_an_svg_is_refused(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="10" height="10"/></svg>';

        $this->create(UploadedFile::fake()->createWithContent('logo.svg', $svg))
            ->assertHasFormErrors(['image']);

        $this->assertDatabaseMissing('rental_categories', ['slug' => 'agregaty']);
        $this->assertSame([], Storage::disk('public')->allFiles('categories'));
    }

    public function test_a_path_that_is_not_the_records_own_photo_is_refused(): void
    {
        Storage::disk('public')->put('categories/moje.jpg', 'x');
        Storage::disk('public')->put('services/featured/cudze.jpg', 'x');
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'image' => 'categories/moje.jpg']);

        Livewire::test(EditRentalCategory::class, ['record' => $category->slug])
            ->set('data.image', ['11111111-1111-1111-1111-111111111111' => 'services/featured/cudze.jpg'])
            ->call('save')
            ->assertHasFormErrors(['image']);

        $this->assertSame('categories/moje.jpg', $category->fresh()->image);
        Storage::disk('public')->assertExists('services/featured/cudze.jpg');

        // A new category has no photo of its own, so no stored path is acceptable.
        Livewire::test(CreateRentalCategory::class)
            ->fillForm(['name' => 'Agregaty', 'slug' => 'agregaty'])
            ->set('data.image', ['11111111-1111-1111-1111-111111111111' => 'services/featured/cudze.jpg'])
            ->call('create')
            ->assertHasFormErrors(['image']);

        $this->assertDatabaseMissing('rental_categories', ['slug' => 'agregaty']);
    }

    public function test_saving_without_touching_the_photo_keeps_it(): void
    {
        Storage::disk('public')->put('categories/moje.jpg', 'x');
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'image' => 'categories/moje.jpg']);

        Livewire::test(EditRentalCategory::class, ['record' => $category->slug])
            ->fillForm(['description' => 'Nowy opis'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('categories/moje.jpg', $category->fresh()->image);
        $this->assertSame('Nowy opis', $category->fresh()->description);
        Storage::disk('public')->assertExists('categories/moje.jpg');
    }

    public function test_a_picture_over_8000_pixels_on_a_side_is_refused_with_a_readable_message(): void
    {
        $png = function (int $width, int $height): UploadedFile {
            $image = imagecreatetruecolor($width, $height);
            ob_start();
            imagepng($image);

            return UploadedFile::fake()->createWithContent('duze.png', (string) ob_get_clean());
        };

        foreach ([[8001, 10], [10, 8001]] as [$width, $height]) {
            $page = $this->create($png($width, $height))->assertHasFormErrors(['image']);
            $this->assertStringContainsString('najwyżej 8000 × 8000 pikseli', (string) $page->errors()->first('data.image'));
        }
        $this->assertDatabaseMissing('rental_categories', ['slug' => 'agregaty']);

        $this->create($png(8000, 10))->assertHasNoFormErrors();
    }

    public function test_categories_can_be_reordered_and_another_tenants_row_is_not_touched(): void
    {
        $first = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'sort_order' => 1]);
        $second = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'sort_order' => 2]);
        $foreign = RentalCategory::factory()->create(['organization_id' => Organization::factory()->equipmentRental(), 'sort_order' => 9]);

        Livewire::test(ListRentalCategories::class)
            ->call('reorderTable', [(string) $second->id, (string) $first->id, (string) $foreign->id]);

        $order = fn (RentalCategory $category): int => (int) RentalCategory::withoutGlobalScopes()->find($category->id)->sort_order;
        $this->assertSame(1, $order($second));
        $this->assertSame(2, $order($first));
        $this->assertSame(9, $order($foreign));
    }

    public function test_the_tile_layout_is_saved_in_the_appearance_settings(): void
    {
        $page = Livewire::test(SystemSettings::class);
        $page->assertSet('data.appearance.category_tile_layout', 'photo');

        $page->set('data.appearance.category_tile_layout', 'overlay')->call('saveAppearanceSettings')->assertHasNoErrors();

        $this->assertSame(CategoryTileLayout::Overlay, app(SettingsManager::class)->categoryTileLayout());
        Livewire::test(SystemSettings::class)->assertSet('data.appearance.category_tile_layout', 'overlay');
    }

    public function test_an_unknown_tile_layout_is_refused(): void
    {
        Livewire::test(SystemSettings::class)
            ->set('data.appearance.category_tile_layout', 'mosaic')
            ->call('saveAppearanceSettings')
            ->assertHasErrors(['data.appearance.category_tile_layout']);

        $this->assertSame(CategoryTileLayout::Photo, app(SettingsManager::class)->categoryTileLayout());
    }

    public function test_the_list_says_which_category_has_no_photo(): void
    {
        RentalCategory::factory()->create(['organization_id' => $this->org->id, 'image' => null]);

        Livewire::test(ListRentalCategories::class)->assertSee('Brak zdjęcia');
    }

    /** A bumped `updated_at` would make a catalogue import revert keep every dragged category. */
    public function test_reordering_does_not_count_as_an_edit(): void
    {
        $first = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'sort_order' => 1]);
        $second = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'sort_order' => 2]);
        $before = $second->fresh()->updated_at->toDateTimeString();
        $this->travel(1)->hours();

        Livewire::test(ListRentalCategories::class)->call('reorderTable', [(string) $second->id, (string) $first->id]);

        $this->assertSame(1, (int) $second->fresh()->sort_order);
        $this->assertSame($before, $second->fresh()->updated_at->toDateTimeString());
    }

    public function test_a_company_without_rentals_has_no_tile_layout_section_and_keeps_the_stored_choice(): void
    {
        Livewire::test(SystemSettings::class)->assertSee('Kafle kategorii');

        $this->org->update(['booking_type' => 'time_slot']);
        Filament::setTenant($this->org->fresh());
        app(SettingsManager::class)->set('appearance.category_tile_layout', 'icon');

        Livewire::test(SystemSettings::class)
            ->assertDontSee('Kafle kategorii')
            ->call('saveAppearanceSettings')
            ->assertHasNoErrors();

        $this->assertSame(CategoryTileLayout::Icon, app(SettingsManager::class)->categoryTileLayout());
    }
}
