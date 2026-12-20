<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Enums\MenuLocation;
use App\Enums\PageLayout;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Page;
use App\Models\RentalCategory;
use App\Models\Setting;
use App\Models\User;
use App\Services\NavigationService;
use App\Support\Cms\LinkRef;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Offer phase 2, step 2.2: menu entries that are not pages, merged with pages flagged "show in menu"
 * on one number scale, over real public pages (real tenant resolution).
 */
class NavigationMenuItemsTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://demo.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);

        $this->org = Organization::create([
            'name' => 'Demo Rental',
            'slug' => 'demo',
            'booking_type' => 'item_rental',
            'owner_id' => User::factory()->create()->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function page(string $label, int $order, array $attributes = []): Page
    {
        return Page::withoutGlobalScope('organization')->create($attributes + [
            'organization_id' => $this->org->id,
            'title' => $label,
            'slug' => str($label)->slug()->toString(),
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
            'show_in_menu' => true,
            'menu_order' => $order,
            'menu_label' => $label,
            'menu_location' => MenuLocation::HEADER,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function item(string $label, int $sort, array $attributes = []): MenuItem
    {
        return MenuItem::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'label' => $label,
            'sort' => $sort,
            'url' => 'https://example.com/'.str($label)->slug(),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function labels(string $location = 'header'): array
    {
        $this->app->forgetScopedInstances();

        return app(NavigationService::class)->compose($location, $this->org)['items']->pluck('label')->all();
    }

    private function category(string $slug, bool $active = true): RentalCategory
    {
        return RentalCategory::factory()->create([
            'organization_id' => $this->org->id, 'name' => 'Kat '.$slug, 'slug' => $slug, 'is_active' => $active,
        ]);
    }

    public function test_pages_and_menu_items_are_merged_on_one_scale(): void
    {
        $this->page('Kontakt', 30);
        $this->page('O nas', 20);
        $this->item('Katalog', 10);
        $this->item('Blog', 25);

        $this->assertSame(['Katalog', 'O nas', 'Blog', 'Kontakt'], $this->labels());
    }

    public function test_a_tie_puts_the_page_first_then_the_lower_id(): void
    {
        $this->item('Link pierwszy', 10);
        $this->item('Link drugi', 10);
        $this->page('Strona', 10);

        $this->assertSame(['Strona', 'Link pierwszy', 'Link drugi'], $this->labels());
    }

    public function test_the_location_both_appears_in_header_and_footer(): void
    {
        $this->item('Wszedzie', 0, ['location' => MenuLocation::BOTH]);
        $this->item('Tylko stopka', 1, ['location' => MenuLocation::FOOTER]);
        $this->item('Tylko naglowek', 2, ['location' => MenuLocation::HEADER]);

        $this->assertSame(['Wszedzie', 'Tylko naglowek'], $this->labels('header'));
        $this->assertSame(['Wszedzie', 'Tylko stopka'], $this->labels('footer'));
    }

    public function test_an_inactive_item_is_left_out(): void
    {
        $this->item('Wylaczona', 1, ['is_active' => false]);
        $this->item('Wlaczona', 2);

        $this->assertSame(['Wlaczona'], $this->labels());
    }

    public function test_the_same_address_twice_keeps_the_menu_item_and_drops_the_page(): void
    {
        // The old seeded stand-in page and a catalogue item for the same address.
        $this->page('Wypozyczalnia', 10, ['slug' => 'wypozyczalnia']);
        $this->item('Katalog', 5, ['url' => '/wypozyczalnia', 'url_ref' => LinkRef::catalogue('rentals')->toArray()]);

        $this->app->forgetScopedInstances();
        $menu = app(NavigationService::class)->compose('header', $this->org);

        $this->assertSame(['Katalog'], $menu['items']->pluck('label')->all());
        $this->assertSame('/wypozyczalnia', $menu['items'][0]['href']);
        $this->assertStringContainsString('duplikat', $menu['skipped'][0]['reason']);
    }

    public function test_a_pointer_to_an_unreachable_target_leaves_the_entry_out_with_a_reason(): void
    {
        $category = $this->category('ukryta', active: false);
        $this->item('Wiertarki', 1, ['url' => '/wypozyczalnia/ukryta', 'url_ref' => (new LinkRef('rental_category', $category->id))->toArray()]);

        $this->app->forgetScopedInstances();
        $menu = app(NavigationService::class)->compose('header', $this->org);

        $this->assertSame([], $menu['items']->all());
        $this->assertStringContainsString('nieaktywna', $menu['skipped'][0]['reason']);
    }

    public function test_an_entry_without_a_usable_address_is_left_out(): void
    {
        $this->item('Pusta', 1, ['url' => null]);
        $this->item('Niebezpieczna', 2, ['url' => 'javascript:alert(1)']);
        $this->item('Dobra', 3, ['url' => '/o-nas']);

        $this->assertSame(['Dobra'], $this->labels());
    }

    public function test_external_and_anchor_addresses_pass_through(): void
    {
        $this->item('Zewnetrzna', 1, ['url' => 'https://example.org/sklep']);
        $this->item('Telefon', 2, ['url' => 'tel:+48123456789']);

        $this->app->forgetScopedInstances();
        $hrefs = app(NavigationService::class)->compose('header', $this->org)['items']->pluck('href')->all();

        $this->assertSame(['https://example.org/sklep', 'tel:+48123456789'], $hrefs);
    }

    public function test_another_tenants_menu_items_never_appear(): void
    {
        $other = Organization::factory()->itemRental()->create();
        MenuItem::factory()->create(['organization_id' => $other->id, 'label' => 'Cudza pozycja', 'sort' => 0]);
        $this->item('Moja pozycja', 1);

        $this->assertSame(['Moja pozycja'], $this->labels());
        $this->app->forgetScopedInstances();
        $this->assertSame([], app(NavigationService::class)->compose('header', null)['items']->pluck('label')->all(), 'no tenant, no menu items');
    }

    public function test_the_public_page_renders_relative_links_and_marks_the_active_entry_per_request(): void
    {
        $this->page('O nas', 20, ['slug' => 'o-nas']);
        $this->item('Katalog', 10, ['url' => '/wypozyczalnia', 'url_ref' => LinkRef::catalogue('rentals')->toArray()]);

        $home = $this->get(self::HOST.'/o-nas')->assertOk()->getContent();

        $this->assertStringContainsString('href="/wypozyczalnia"', $home);
        $this->assertStringContainsString('href="/o-nas"', $home);

        // The cache is now warm: it holds finished entries with relative paths and no "active" flag.
        $cached = Cache::get('navigation.menu.v2.header.'.$this->org->id);
        $this->assertSame([['label' => 'Katalog', 'href' => '/wypozyczalnia'], ['label' => 'O nas', 'href' => '/o-nas']], $cached->all());

        // A request for another page must not inherit the first one's "active".
        $activeOnAbout = $this->activeLabels($home);
        $this->assertSame(['O nas'], $activeOnAbout);

        $other = $this->get(self::HOST.'/wypozyczalnia')->assertOk()->getContent();
        $this->assertSame(['Katalog'], $this->activeLabels($other));
    }

    public function test_the_home_page_entry_is_active_on_the_root_path(): void
    {
        $home = $this->page('Start', 1, ['slug' => 'start']);
        Setting::withoutGlobalScope('organization')->create([
            'organization_id' => $this->org->id, 'group' => 'cms', 'key' => 'homepage_page_id', 'value' => [$home->id],
        ]);
        $this->page('O nas', 20, ['slug' => 'o-nas']);

        $this->assertSame(['Start'], $this->activeLabels($this->get(self::HOST.'/')->assertOk()->getContent()));
        $this->assertSame(['O nas'], $this->activeLabels($this->get(self::HOST.'/o-nas')->assertOk()->getContent()));
    }

    public function test_an_old_shaped_cache_entry_is_never_read(): void
    {
        Cache::put('navigation.pages.header.'.$this->org->id, collect([['label' => 'Stary', 'url' => 'http://x', 'active' => false]]), 600);
        $this->item('Nowy', 1);

        $html = $this->get(self::HOST.'/')->assertOk()->getContent();

        $this->assertStringContainsString('Nowy', $html);
        $this->assertStringNotContainsString('Stary', $html);
    }

    public function test_the_homepage_page_resolves_to_the_root_path(): void
    {
        $home = $this->page('Start', 1, ['slug' => 'start']);
        Setting::withoutGlobalScope('organization')->create([
            'organization_id' => $this->org->id, 'group' => 'cms', 'key' => 'homepage_page_id', 'value' => [$home->id],
        ]);

        $this->app->forgetScopedInstances();
        $this->assertSame(['/'], app(NavigationService::class)->compose('header', $this->org)['items']->pluck('href')->all());
    }

    /**
     * The anchor texts rendered in the header navigation that carry the "active" styling.
     *
     * @return array<int, string>
     */
    private function activeLabels(string $html): array
    {
        preg_match_all('#<a[^>]*class="[^"]*font-semibold[^"]*border-b-2[^"]*"[^>]*>\s*(?:<[^>]+>\s*)*([^<]+?)\s*(?:<|$)#u', $html, $m);

        return array_values(array_unique(array_map('trim', $m[1])));
    }
}
