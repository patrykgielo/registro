<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\MenuItems\MenuItemResource;
use App\Filament\Resources\MenuItems\Pages\CreateMenuItem;
use App\Filament\Resources\MenuItems\Pages\EditMenuItem;
use App\Filament\Resources\MenuItems\Pages\ListMenuItems;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Page;
use App\Models\RentalCategory;
use App\Models\User;
use App\Support\Cms\LinkRef;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Offer phase 2, 2.2: the "Menu" resource - who may use it, what it saves, how it explains an entry
 * whose target is gone.
 */
class MenuItemResourceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Organization $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super-admin', 'admin', 'staff', 'customer'] as $name) {
            Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->other = Organization::factory()->equipmentRental()->create();
        session(['tenant_id' => $this->org->id]);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->organizations()->attach($this->org->id, ['role' => $role]);
        $this->actingAs($user);

        return $user;
    }

    private function category(string $slug, bool $active = true, ?Organization $org = null): RentalCategory
    {
        return RentalCategory::factory()->create([
            'organization_id' => ($org ?? $this->org)->id, 'name' => 'Kat '.$slug, 'slug' => $slug, 'is_active' => $active,
        ]);
    }

    public function test_admin_may_manage_menu_items(): void
    {
        $this->actingAsRole('admin');
        $item = MenuItem::factory()->create(['organization_id' => $this->org->id]);

        $this->assertTrue(MenuItemResource::canViewAny());
        $this->assertTrue(MenuItemResource::canCreate());
        $this->assertTrue(MenuItemResource::canEdit($item));
        $this->assertTrue(MenuItemResource::canDelete($item));
    }

    public function test_staff_and_customers_may_not_touch_the_menu(): void
    {
        $item = MenuItem::factory()->create(['organization_id' => $this->org->id]);

        foreach (['staff', 'customer'] as $role) {
            $this->actingAsRole($role);

            $this->assertFalse(MenuItemResource::canViewAny(), $role);
            $this->assertFalse(MenuItemResource::canCreate(), $role);
            $this->assertFalse(MenuItemResource::canEdit($item), $role);
            $this->assertFalse(MenuItemResource::canDelete($item), $role);
        }
    }

    public function test_the_resource_hides_from_navigation_without_the_website_module(): void
    {
        $this->assertTrue(MenuItemResource::shouldRegisterNavigation());

        $noWebsite = Organization::factory()->create(['settings' => ['modules' => ['website' => false]]]);
        session(['tenant_id' => $noWebsite->id]);

        $this->assertFalse(MenuItemResource::shouldRegisterNavigation());
    }

    public function test_the_list_shows_only_this_tenants_entries(): void
    {
        $this->actingAsRole('admin');
        $mine = MenuItem::factory()->create(['organization_id' => $this->org->id, 'label' => 'Moja pozycja']);
        $foreign = MenuItem::factory()->create(['organization_id' => $this->other->id, 'label' => 'Cudza pozycja']);

        Livewire::test(ListMenuItems::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$foreign])
            ->assertDontSee('Cudza pozycja');
    }

    public function test_an_entry_pointing_at_a_catalogue_is_saved_with_its_pointer(): void
    {
        $this->actingAsRole('admin');

        Livewire::test(CreateMenuItem::class)
            ->fillForm([
                'label' => 'Katalog',
                'location' => 'header',
                'url_ref' => 'catalogue:rentals',
                'url' => '/wypozyczalnia',
                'sort' => 10,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $item = MenuItem::query()->where('label', 'Katalog')->firstOrFail();
        $this->assertSame($this->org->id, $item->organization_id);
        $this->assertEquals(['type' => 'catalogue', 'id' => 'rentals'], $item->url_ref);
        $this->assertSame('/wypozyczalnia', $item->url);
    }

    public function test_an_external_address_is_saved_without_a_pointer(): void
    {
        $this->actingAsRole('admin');

        Livewire::test(CreateMenuItem::class)
            ->fillForm(['label' => 'Sklep', 'location' => 'footer', 'url' => 'https://example.org/sklep', 'sort' => 5])
            ->call('create')
            ->assertHasNoFormErrors();

        $item = MenuItem::query()->where('label', 'Sklep')->firstOrFail();
        $this->assertNull($item->url_ref);
        $this->assertSame('https://example.org/sklep', $item->url);
    }

    public function test_an_unsafe_address_is_refused(): void
    {
        $this->actingAsRole('admin');

        Livewire::test(CreateMenuItem::class)
            ->fillForm(['label' => 'Zla', 'location' => 'header', 'url' => 'javascript:alert(1)', 'sort' => 1])
            ->call('create')
            ->assertHasFormErrors(['url']);

        $this->assertDatabaseCount('menu_items', 0);
    }

    public function test_a_pointer_at_another_tenants_object_is_refused(): void
    {
        $this->actingAsRole('admin');
        $foreign = $this->category('cudza', org: $this->other);

        Livewire::test(CreateMenuItem::class)
            ->fillForm(['label' => 'Cudza', 'location' => 'header', 'url_ref' => "rental_category:{$foreign->id}", 'url' => '/x', 'sort' => 1])
            ->call('create')
            ->assertHasFormErrors(['url_ref']);

        $this->assertDatabaseCount('menu_items', 0);
    }

    public function test_an_entry_whose_target_is_gone_still_opens_and_saves_and_is_flagged_in_the_list(): void
    {
        $this->actingAsRole('admin');
        $category = $this->category('znika');
        $item = MenuItem::factory()->pointingAt(new LinkRef('rental_category', $category->id), '/wypozyczalnia/znika')
            ->create(['organization_id' => $this->org->id, 'label' => 'Znikajaca']);
        $fine = MenuItem::factory()->create(['organization_id' => $this->org->id, 'label' => 'Zdrowa', 'url' => '/o-nas']);

        $category->update(['is_active' => false]);
        $this->app->forgetScopedInstances();

        Livewire::test(ListMenuItems::class)
            ->assertSee('Niedostępny')
            ->assertSee('nieaktywna')
            ->filterTable('unreachable')
            ->assertCanSeeTableRecords([$item])
            ->assertCanNotSeeTableRecords([$fine]);

        $category->delete();
        $this->app->forgetScopedInstances();

        Livewire::test(EditMenuItem::class, ['record' => $item->getKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($category->id, $item->fresh()->url_ref['id'], 'the stale pointer is kept, not dropped');
    }

    public function test_the_list_header_previews_the_merged_menu_with_what_was_left_out(): void
    {
        $this->actingAsRole('admin');
        Page::withoutGlobalScope('organization')->create([
            'organization_id' => $this->org->id, 'title' => 'O nas', 'slug' => 'o-nas', 'published_at' => now()->subDay(),
            'show_in_menu' => true, 'menu_order' => 20, 'menu_label' => 'O nas', 'menu_location' => 'header',
        ]);
        MenuItem::factory()->create(['organization_id' => $this->org->id, 'label' => 'Blog', 'sort' => 10, 'url' => 'https://example.org/blog']);
        MenuItem::factory()->create(['organization_id' => $this->org->id, 'label' => 'Duplikat strony', 'sort' => 1, 'url' => '/o-nas']);

        $html = Livewire::test(ListMenuItems::class)->html();

        $this->assertStringContainsString('data-testid="menu-preview"', $html);
        $this->assertStringContainsString('Blog', $html);
        $this->assertStringContainsString('Pominięta', $html, 'the page that duplicates an item is reported');
        $this->assertStringContainsString('duplikat', $html);
    }

    public function test_switching_an_entry_from_a_pointer_to_an_own_address_drops_the_pointer(): void
    {
        $this->actingAsRole('admin');
        $category = $this->category('wiertarki');
        $item = MenuItem::factory()->pointingAt(new LinkRef('rental_category', $category->id), '/wypozyczalnia/wiertarki')
            ->create(['organization_id' => $this->org->id, 'label' => 'Wiertarki']);

        Livewire::test(EditMenuItem::class, ['record' => $item->getKey()])
            ->assertSet('data.url_ref', "rental_category:{$category->id}")
            ->set('data.url_ref', null) // the "Wpisz własny adres" action
            ->set('data.url', 'https://example.org/sklep')
            ->call('save')
            ->assertHasNoFormErrors();

        $item = $item->fresh();
        $this->assertNull($item->url_ref, 'the old pointer would win over the new address at render time');
        $this->assertSame('https://example.org/sklep', $item->url);

        $this->app->forgetScopedInstances();
        $menu = app(\App\Services\NavigationService::class)->compose('header', $this->org)['items'];
        $this->assertSame(['https://example.org/sklep'], $menu->pluck('href')->all());
    }

    public function test_clearing_only_the_select_also_drops_the_pointer(): void
    {
        $this->actingAsRole('admin');
        $category = $this->category('wiertarki');
        $item = MenuItem::factory()->pointingAt(new LinkRef('rental_category', $category->id), '/wypozyczalnia/wiertarki')
            ->create(['organization_id' => $this->org->id, 'label' => 'Wiertarki']);

        Livewire::test(EditMenuItem::class, ['record' => $item->getKey()])
            ->set('data.url_ref', null)
            ->call('save')
            ->assertHasNoFormErrors();

        $item = $item->fresh();
        $this->assertNull($item->url_ref);
        $this->assertSame('/wypozyczalnia/wiertarki', $item->url, 'the address that was there stays, as a plain address');
    }

    public function test_an_entry_created_without_a_pointer_stores_null(): void
    {
        $this->actingAsRole('admin');

        Livewire::test(CreateMenuItem::class)
            ->fillForm(['label' => 'Zwykla', 'location' => 'header', 'url' => '/o-nas', 'sort' => 1])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(MenuItem::query()->where('label', 'Zwykla')->firstOrFail()->url_ref);
    }
}
