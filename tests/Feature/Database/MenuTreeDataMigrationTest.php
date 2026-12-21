<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\MenuLocation;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Page;
use App\Support\Cms\LinkRef;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Offer phase 2, step 2.6: the one-off move of the old menu (pages with "Pokaż w menu" + `both` items) into
 * the tree. The test runs the migration against rows written in the old shape - events off, so the page hook
 * does not do the migration's job for it.
 */
class MenuTreeDataMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
    }

    private function migration(): Migration
    {
        return require base_path('database/migrations/2026_12_21_110100_move_menu_pages_and_both_items_into_menu_tree.php');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function page(string $title, int $order, string $location = 'header', array $attributes = [], ?Organization $org = null): Page
    {
        return Page::withoutEvents(fn () => Page::withoutGlobalScope('organization')->create($attributes + [
            'organization_id' => ($org ?? $this->org)->id,
            'title' => $title,
            'slug' => str($title)->slug()->toString(),
            'published_at' => now()->subDay(),
            'show_in_menu' => true,
            'menu_order' => $order,
            'menu_location' => $location,
        ]));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function item(string $label, int $sort, array $attributes = []): MenuItem
    {
        return MenuItem::factory()->create($attributes + [
            'organization_id' => $this->org->id, 'label' => $label, 'position' => $sort, 'url' => '/'.str($label)->slug(),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function labels(string $location, ?Organization $org = null): array
    {
        return MenuItem::withoutGlobalScope('organization')
            ->where('organization_id', ($org ?? $this->org)->id)->where('location', $location)
            ->orderBy('position')->orderBy('id')->pluck('label')->all();
    }

    public function test_an_item_in_both_places_becomes_one_item_per_tree(): void
    {
        $item = $this->item('Wszędzie', 3, ['location' => MenuLocation::BOTH, 'url_ref' => LinkRef::catalogue('rentals')->toArray()]);

        $this->migration()->up();

        $rows = MenuItem::withoutGlobalScope('organization')->where('label', 'Wszędzie')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['header', 'footer'], $rows->map(fn ($r) => $r->location->value)->all());
        $this->assertSame($item->id, $rows[0]->id, 'the original stays in the header');
        $this->assertEquals($rows[0]->url_ref, $rows[1]->url_ref);
        $this->assertSame($rows[0]->url, $rows[1]->url);
    }

    public function test_pages_become_items_in_the_order_the_old_menu_showed_them(): void
    {
        $this->item('Blog', 25);
        $this->item('Katalog', 10);
        $this->page('Kontakt', 30);
        $this->page('O nas', 20, 'header', ['menu_label' => 'Poznaj nas']);
        $this->page('Regulamin', 1, 'footer');
        $this->page('Tie', 10);
        $this->page('Wszędzie', 99, 'both');
        $this->page('Poza menu', 5, 'header', ['show_in_menu' => false]);

        $this->migration()->up();

        // 10: the page before the item on a tie; then 20, 25, 30, 99.
        $this->assertSame(['Tie', 'Katalog', 'Poznaj nas', 'Blog', 'Kontakt', 'Wszędzie'], $this->labels('header'));
        $this->assertSame(['Regulamin', 'Wszędzie'], $this->labels('footer'));

        $positions = MenuItem::withoutGlobalScope('organization')->where('location', 'header')->orderBy('position')->pluck('position')->all();
        $this->assertSame([0, 1, 2, 3, 4, 5], $positions);

        $about = MenuItem::withoutGlobalScope('organization')->where('label', 'Poznaj nas')->firstOrFail();
        $page = Page::withoutGlobalScope('organization')->where('slug', 'o-nas')->firstOrFail();
        $this->assertEquals(['type' => 'page', 'id' => $page->id], $about->url_ref);
        $this->assertSame('/o-nas', $about->url);
        $this->assertSame('link', $about->kind->value);
        $this->assertNull($about->parent_id);
        $this->assertTrue($about->is_active);
        $this->assertDatabaseMissing('menu_items', ['label' => 'Poza menu']);
        $this->assertTrue($page->fresh()->show_in_menu, 'the page flag keeps its meaning');
    }

    public function test_a_page_whose_address_an_item_already_carries_is_not_added_twice(): void
    {
        $this->page('Wypożyczalnia', 10);
        $this->item('Katalog', 10, ['url' => '/wypozyczalnia/', 'url_ref' => LinkRef::catalogue('rentals')->toArray()]);

        $this->migration()->up();

        $this->assertSame(['Katalog'], $this->labels('header'), 'the old merge showed the address once, and the item won');
    }

    public function test_a_flagged_homepage_is_not_added_next_to_an_item_that_already_leads_to_the_root(): void
    {
        $home = $this->page('Strona główna', 1);
        \App\Models\Setting::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->org->id, 'group' => 'cms', 'key' => 'homepage_page_id'],
            ['value' => [$home->id]],
        );
        $this->item('Start', 0, ['url' => '/']);
        $other = Organization::factory()->create();
        $this->page('Strona główna', 1, 'header', [], $other);

        $this->migration()->up();

        $this->assertSame(['Start'], $this->labels('header'), 'the homepage page IS "/", whatever its slug');
        $this->assertSame(['Strona główna'], $this->labels('header', $other), 'another tenant without a homepage setting keeps its page entry');
    }

    public function test_an_item_holding_the_absolute_address_of_the_own_site_counts_as_the_same_address(): void
    {
        config(['app.domain' => 'registro.local']);
        $org = Organization::factory()->create(['slug' => 'firma']);
        $this->page('Kontakt', 5, 'header', [], $org);
        $this->page('Regulamin', 6, 'header', [], $org);
        MenuItem::factory()->create(['organization_id' => $org->id, 'label' => 'Kontakt (link)', 'position' => 1, 'url' => 'https://firma.registro.local:8444/kontakt']);
        MenuItem::factory()->create(['organization_id' => $org->id, 'label' => 'Obcy regulamin', 'position' => 2, 'url' => 'https://inna.example.org/regulamin']);

        $this->migration()->up();

        $this->assertSame(['Kontakt (link)', 'Obcy regulamin', 'Regulamin'], $this->labels('header', $org), 'the own-host address is the page; a foreign host is not');
    }

    public function test_it_is_idempotent_and_leaves_an_existing_page_entry_alone(): void
    {
        $page = $this->page('O nas', 20, 'both');
        $this->item('Już jest', 1, ['url' => '/x', 'url_ref' => ['type' => 'page', 'id' => $page->id], 'label' => 'Moja nazwa']);

        $this->migration()->up();
        $first = MenuItem::withoutGlobalScope('organization')->orderBy('id')->get(['id', 'label', 'location', 'position'])->toArray();

        $this->migration()->up();
        $second = MenuItem::withoutGlobalScope('organization')->orderBy('id')->get(['id', 'label', 'location', 'position'])->toArray();

        $this->assertSame($first, $second);
        $this->assertSame(['Moja nazwa'], $this->labels('header'), 'the header already had an entry for the page');
        $this->assertSame(['O nas'], $this->labels('footer'), 'only the missing footer entry was added');
    }

    public function test_every_organization_keeps_to_its_own_menu(): void
    {
        $other = Organization::factory()->create();
        $this->page('O nas', 1);
        $this->page('Cudza', 1, 'header', [], $other);
        $this->item('Link', 5);

        $this->migration()->up();

        $this->assertSame(['O nas', 'Link'], $this->labels('header'));
        $this->assertSame(['Cudza'], $this->labels('header', $other));
    }

    public function test_down_gives_the_pages_back_their_flags_and_does_not_lose_children(): void
    {
        $about = $this->page('O nas', 20, 'both');
        $this->migration()->up();
        $entry = MenuItem::withoutGlobalScope('organization')->where('label', 'O nas')->where('location', 'header')->firstOrFail();
        $child = MenuItem::factory()->create(['organization_id' => $this->org->id, 'label' => 'Dziecko', 'parent_id' => $entry->id, 'url' => '/dziecko']);
        Page::withoutEvents(fn () => $about->update(['show_in_menu' => false, 'menu_location' => 'header', 'menu_order' => 0]));

        $this->migration()->down();

        $about->refresh();
        $this->assertTrue($about->show_in_menu);
        $this->assertSame(MenuLocation::BOTH, $about->menu_location, 'it sat in both trees');
        $this->assertDatabaseMissing('menu_items', ['label' => 'O nas']);
        $this->assertNotNull(MenuItem::withoutGlobalScope('organization')->find($child->id), 'the child outlives its removed parent');
        $this->assertNull(MenuItem::withoutGlobalScope('organization')->find($child->id)->parent_id);
    }
}
