<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Page;
use App\Support\Cms\LinkRef;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Offer phase 2, step 2.6: "Pokaż w menu" on a page is a convenience over the menu tree - switching it on
 * appends the page to the END of the tree, switching it off removes the entries that point at it.
 */
class PageMenuSyncTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function page(string $title, array $attributes = [], ?Organization $org = null): Page
    {
        return Page::withoutGlobalScope('organization')->create($attributes + [
            'organization_id' => ($org ?? $this->org)->id,
            'title' => $title,
            'slug' => str($title)->slug()->toString(),
            'published_at' => now()->subDay(),
            'show_in_menu' => false,
        ]);
    }

    /**
     * @return \Illuminate\Support\Collection<int, MenuItem>
     */
    private function items(string $location = 'header', ?Organization $org = null)
    {
        return MenuItem::withoutGlobalScope('organization')
            ->where('organization_id', ($org ?? $this->org)->id)
            ->where('location', $location)
            ->orderBy('position')->orderBy('id')
            ->get();
    }

    public function test_switching_the_flag_on_appends_the_page_to_the_end_of_the_header_tree(): void
    {
        MenuItem::factory()->create(['organization_id' => $this->org->id, 'label' => 'Istniejąca', 'position' => 4]);
        $page = $this->page('O nas', ['menu_label' => 'Poznaj nas']);

        $page->update(['show_in_menu' => true, 'menu_location' => 'header']);

        $items = $this->items();
        $this->assertSame(['Istniejąca', 'Poznaj nas'], $items->pluck('label')->all());
        $this->assertSame(5, $items[1]->position, 'after the last top-level entry');
        $this->assertNull($items[1]->parent_id);
        $this->assertEquals((new LinkRef('page', $page->id))->toArray(), $items[1]->url_ref);
        $this->assertSame('/o-nas', $items[1]->url);
        $this->assertCount(0, $this->items('footer'));
    }

    public function test_a_page_created_with_the_flag_is_added_and_the_label_falls_back_to_the_title(): void
    {
        $this->page('Regulamin', ['show_in_menu' => true, 'menu_location' => 'footer']);

        $this->assertSame(['Regulamin'], $this->items('footer')->pluck('label')->all());
        $this->assertCount(0, $this->items('header'));
    }

    public function test_the_location_both_adds_an_entry_to_each_tree(): void
    {
        $page = $this->page('Kontakt', ['show_in_menu' => true, 'menu_location' => 'both']);

        $this->assertCount(1, $this->items('header'));
        $this->assertCount(1, $this->items('footer'));
        $this->assertSame($page->id, $this->items('footer')[0]->pointer()->id);
    }

    public function test_a_page_without_the_flag_adds_nothing(): void
    {
        $this->page('Ukryta');

        $this->assertCount(0, MenuItem::withoutGlobalScope('organization')->get());
    }

    public function test_switching_the_flag_off_removes_its_entries_and_promotes_the_children_in_place(): void
    {
        MenuItem::factory()->create(['organization_id' => $this->org->id, 'label' => 'Przed', 'position' => 0]);
        $page = $this->page('Wypożyczalnia', ['show_in_menu' => true, 'menu_location' => 'header']);
        $entry = $this->items()->firstWhere('label', 'Wypożyczalnia');
        $this->assertSame(1, $entry->position);
        $after = MenuItem::factory()->create(['organization_id' => $this->org->id, 'label' => 'Po', 'position' => 2]);
        foreach (['Dziecko 1', 'Dziecko 2'] as $i => $label) {
            MenuItem::factory()->create(['organization_id' => $this->org->id, 'label' => $label, 'parent_id' => $entry->id, 'position' => $i]);
        }

        $page->update(['show_in_menu' => false]);

        $items = $this->items();
        $this->assertSame(['Przed', 'Dziecko 1', 'Dziecko 2', 'Po'], $items->pluck('label')->all(), 'the children take the place of their parent');
        $this->assertSame([0, 1, 2, 3], $items->pluck('position')->all());
        $this->assertSame([null, null, null, null], $items->pluck('parent_id')->all());
        $this->assertNotNull($after->fresh());
    }

    public function test_changing_only_the_location_moves_the_entries(): void
    {
        $page = $this->page('Polityka', ['show_in_menu' => true, 'menu_location' => 'header']);
        $this->assertCount(1, $this->items('header'));

        $page->update(['menu_location' => 'footer']);

        $this->assertCount(0, $this->items('header'));
        $this->assertCount(1, $this->items('footer'));

        $page->update(['menu_location' => 'both']);
        $this->assertCount(1, $this->items('header'));
        $this->assertCount(1, $this->items('footer'), 'the footer entry is not duplicated');
    }

    public function test_saving_the_flag_again_does_not_duplicate_and_unrelated_edits_do_not_reshuffle_the_tree(): void
    {
        $page = $this->page('O nas', ['show_in_menu' => true, 'menu_location' => 'header']);
        $entry = $this->items()[0];
        // The owner arranged it by hand: under a heading.
        $heading = MenuItem::factory()->heading()->create(['organization_id' => $this->org->id, 'label' => 'Firma']);
        $entry->forceFill(['parent_id' => $heading->id, 'position' => 0])->save();

        $page->update(['title' => 'O nas — nowy tytuł', 'menu_label' => 'Zmieniona']);
        $page->update(['show_in_menu' => true]);

        $this->assertSame($heading->id, $entry->fresh()->parent_id, 'an unrelated page edit leaves the arranged tree alone');
        $this->assertSame('O nas', $entry->fresh()->label, 'the entry label is independent of the page once it is in the tree');
        $this->assertCount(2, $this->items());
    }

    public function test_pages_of_one_organization_never_touch_the_tree_of_another(): void
    {
        $other = Organization::factory()->create();
        $theirs = $this->page('O nas', ['show_in_menu' => true, 'menu_location' => 'header'], $other);
        $mine = $this->page('O nas', ['show_in_menu' => true, 'menu_location' => 'header']);

        $mine->update(['show_in_menu' => false]);

        $this->assertCount(0, $this->items());
        $this->assertCount(1, $this->items('header', $other));
        $this->assertTrue($theirs->fresh()->show_in_menu);
    }

    public function test_deleting_a_page_leaves_its_entry_pointing_at_nothing(): void
    {
        $page = $this->page('Tymczasowa', ['show_in_menu' => true, 'menu_location' => 'header']);

        $page->delete();

        $this->assertCount(1, $this->items(), 'the owner sees the dead entry in the editor and decides');
    }
}
