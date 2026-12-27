<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\User;
use App\Services\NavigationService;
use App\Support\Cms\LinkRef;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Offer phase 2, step 2.6: the storefront renders the menu from ONE tree - a dropdown for entries with
 * children in the header, columns in the footer - and shows only what leads somewhere.
 */
class NavigationTreeTest extends TestCase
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
    private function item(string $label, string $location = 'header', array $attributes = []): MenuItem
    {
        return MenuItem::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'location' => $location,
            'label' => $label,
            'url' => '/'.str($label)->slug(),
        ]);
    }

    private function category(string $name, bool $active = true): RentalCategory
    {
        return RentalCategory::factory()->create([
            'organization_id' => $this->org->id, 'name' => $name, 'slug' => str($name)->slug()->toString(), 'is_active' => $active,
        ]);
    }

    private function html(): string
    {
        $this->app->forgetScopedInstances();

        return $this->get(self::HOST.'/')->assertOk()->getContent();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function tree(string $location = 'header'): array
    {
        $this->app->forgetScopedInstances();
        Cache::flush();

        return app(NavigationService::class)->resolveNodes(app(\App\Support\Cms\MenuTree::class)->nodes($this->org, $location), $this->org);
    }

    public function test_an_entry_with_children_renders_as_an_accessible_dropdown_in_the_header(): void
    {
        $parent = $this->item('Wypożyczalnia', 'header', ['url' => '/wypozyczalnia', 'url_ref' => LinkRef::catalogue('rentals')->toArray()]);
        $this->item('Zagęszczarki', 'header', ['parent_id' => $parent->id, 'url' => '/wypozyczalnia/zageszczarki']);
        $this->item('Kontakt');

        $html = $this->html();

        $this->assertStringContainsString('href="/wypozyczalnia"', $html);
        $this->assertStringContainsString('href="/wypozyczalnia/zageszczarki"', $html);
        $this->assertSame(1, preg_match('/aria-controls="(nav-[a-z0-9]+-submenu-0)"/', $html, $m));
        $this->assertStringContainsString('id="'.$m[1].'"', $html);
        $this->assertStringContainsString('[x-cloak]', file_get_contents(base_path('resources/css/app.css')), 'panels stay hidden until Alpine boots');
        $this->assertStringContainsString('aria-expanded="false"', $html, 'closed until opened - never open by default');
        $this->assertStringContainsString('@keydown.escape', $html, 'Escape closes the dropdown');
        $this->assertStringContainsString('x-show="open"', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*type="button"[^>]*aria-label="[^"]*Wypożyczalnia[^"]*"/su', $html);
        $this->assertStringContainsString('href="/kontakt"', $html, 'a plain entry is a plain link');
    }

    public function test_a_heading_without_a_link_is_a_button_and_the_drawer_lists_its_children(): void
    {
        $heading = $this->item('Oferta', 'header', ['kind' => 'heading', 'url' => null, 'url_ref' => null]);
        $this->item('Promocje', 'header', ['parent_id' => $heading->id, 'url' => '/promocje']);

        $html = $this->html();

        $this->assertMatchesRegularExpression('/<button[^>]*aria-controls="nav-[a-z0-9]+-submenu-0"[^>]*>\s*<span>Oferta<\/span>/su', $html);
        $this->assertStringContainsString('href="/promocje"', $html);
        // Mobile drawer: the heading is a label, the children are links under it.
        $this->assertMatchesRegularExpression('/<p class="[^"]*">Oferta<\/p>/u', $html);
    }

    public function test_the_footer_renders_top_level_entries_as_column_headings(): void
    {
        $offer = $this->item('Oferta', 'footer', ['kind' => 'heading', 'url' => null, 'url_ref' => null, 'position' => 0]);
        $this->item('Katalog', 'footer', ['parent_id' => $offer->id, 'url' => '/wypozyczalnia', 'position' => 0]);
        $company = $this->item('Firma', 'footer', ['kind' => 'heading', 'url' => null, 'url_ref' => null, 'position' => 1]);
        $this->item('O nas', 'footer', ['parent_id' => $company->id, 'url' => '/o-nas', 'position' => 0]);
        $this->item('Regulamin', 'footer', ['url' => '/regulamin', 'position' => 2]);

        $html = $this->html();

        $this->assertMatchesRegularExpression('/<h4 id="footer-nav-0"[^>]*>\s*Oferta\s*<\/h4>/su', $html);
        $this->assertMatchesRegularExpression('/<h4 id="footer-nav-1"[^>]*>\s*Firma\s*<\/h4>/su', $html);
        $this->assertStringContainsString('aria-labelledby="footer-nav-2"', $html, 'the loose link has a column of its own');
        $this->assertStringContainsString('href="/regulamin"', $html);
        $this->assertStringContainsString('href="/o-nas"', $html);
        $this->assertStringNotContainsString('-submenu-1', $html, 'the footer has no dropdowns (the header has exactly none either)');
    }

    public function test_panel_ids_differ_between_two_renders_of_the_tree(): void
    {
        $parent = $this->item('Rodzic');
        $this->item('Dziecko', 'header', ['parent_id' => $parent->id]);
        $tree = $this->tree();

        $render = fn (): string => \Illuminate\Support\Facades\Blade::render('<x-navigation.tree :items="$items" />', ['items' => $tree]);

        preg_match('/aria-controls="([^"]+)"/', $render(), $first);
        preg_match('/aria-controls="([^"]+)"/', $render(), $second);

        $this->assertNotSame($first[1], $second[1], 'two menus on one page must not share panel ids');
    }

    public function test_a_footer_of_plain_links_keeps_its_single_navigation_column(): void
    {
        $this->item('Regulamin', 'footer');
        $this->item('Polityka', 'footer');

        $html = $this->html();

        $this->assertStringContainsString('footer-nav-0', $html);
        $this->assertStringNotContainsString('footer-nav-1', $html);
        $this->assertStringContainsString('href="/regulamin"', $html);
        $this->assertStringContainsString('href="/polityka"', $html);
    }

    public function test_unavailable_children_are_hidden_and_an_empty_parent_disappears(): void
    {
        $hidden = $this->category('Ukryta kategoria', false);
        $live = $this->category('Żywa kategoria');

        $mixed = $this->item('Mieszane', 'header', ['kind' => 'heading', 'url' => null, 'url_ref' => null, 'position' => 0]);
        $this->item('Ukryte dziecko', 'header', ['parent_id' => $mixed->id, 'url' => '/x', 'url_ref' => ['type' => 'rental_category', 'id' => $hidden->id], 'position' => 0]);
        $this->item('Żywe dziecko', 'header', ['parent_id' => $mixed->id, 'url' => '/y', 'url_ref' => ['type' => 'rental_category', 'id' => $live->id], 'position' => 1]);

        $empty = $this->item('Pusty rodzic', 'header', ['kind' => 'heading', 'url' => null, 'url_ref' => null, 'position' => 1]);
        $this->item('Ukryte 2', 'header', ['parent_id' => $empty->id, 'url' => '/z', 'url_ref' => ['type' => 'rental_category', 'id' => $hidden->id]]);

        $this->item('Link do ukrytej', 'header', ['url' => '/q', 'url_ref' => ['type' => 'rental_category', 'id' => $hidden->id], 'position' => 2]);
        $this->item('Wyłączona', 'header', ['is_active' => false, 'position' => 3]);

        $html = $this->html();

        $this->assertStringContainsString('Mieszane', $html);
        $this->assertStringContainsString('Żywe dziecko', $html);
        $this->assertStringContainsString('href="/wypozyczalnia/zywa-kategoria"', $html);
        foreach (['Ukryte dziecko', 'Pusty rodzic', 'Ukryte 2', 'Link do ukrytej', 'Wyłączona'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, $absent);
        }
    }

    public function test_a_parent_whose_own_target_is_gone_but_has_live_children_is_a_label_without_a_link(): void
    {
        $hidden = $this->category('Ukryta', false);
        $live = $this->category('Żywa');
        $parent = $this->item('Rodzic', 'header', ['url' => '/ukryta', 'url_ref' => ['type' => 'rental_category', 'id' => $hidden->id]]);
        $this->item('Dziecko', 'header', ['parent_id' => $parent->id, 'url' => '/d', 'url_ref' => ['type' => 'rental_category', 'id' => $live->id]]);

        $this->assertSame(
            [['label' => 'Rodzic', 'href' => null, 'children' => [['label' => 'Dziecko', 'href' => '/wypozyczalnia/zywa']]]],
            $this->tree(),
        );
        $this->assertStringNotContainsString('href="/wypozyczalnia/ukryta"', $this->html());
    }

    public function test_the_tree_is_cached_under_the_v3_key_and_cleared_when_it_changes(): void
    {
        $item = $this->item('Pierwsza');
        $key = "navigation.menu.v3.header.{$this->org->id}";

        $this->html();
        $this->assertTrue(Cache::has($key));
        $this->assertSame('Pierwsza', Cache::get($key)[0]['label']);
        $this->assertSame([], Cache::get($key)[0]['children']);

        $item->update(['label' => 'Zmieniona']);
        $this->assertFalse(Cache::has($key));
        $this->assertStringContainsString('Zmieniona', $this->html());
    }

    public function test_an_entry_cached_in_the_old_flat_shape_is_never_read(): void
    {
        $this->item('Aktualna');
        Cache::put("navigation.menu.v2.header.{$this->org->id}", collect([['label' => 'Stara', 'href' => '/stara']]), 600);

        $html = $this->html();

        $this->assertStringContainsString('Aktualna', $html);
        $this->assertStringNotContainsString('Stara', $html);
    }

    public function test_the_footer_flat_list_helper_and_the_columns_helper_agree_on_what_is_shown(): void
    {
        $offer = $this->item('Oferta', 'footer', ['kind' => 'heading', 'url' => null, 'url_ref' => null]);
        $this->item('Katalog', 'footer', ['parent_id' => $offer->id, 'url' => '/wypozyczalnia']);
        $this->item('Regulamin', 'footer', ['position' => 1]);
        $tree = $this->tree('footer');
        $navigation = app(NavigationService::class);

        $columns = $navigation->footerColumns($tree, 'Nawigacja');

        $this->assertSame(['Oferta', 'Nawigacja'], array_column($columns, 'title'));
        $this->assertSame(['/wypozyczalnia', '/regulamin'], array_column($navigation->flatten($tree), 'href'));
    }
}
