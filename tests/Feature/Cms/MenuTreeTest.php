<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\MenuItemKind;
use App\Enums\MenuLocation;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Services\NavigationService;
use App\Support\Cms\LinkRef;
use App\Support\Cms\MenuTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Offer phase 2, step 2.6: the menu editor's backend - load, describe, validate, save (atomic), preview.
 */
class MenuTreeTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private MenuTree $tree;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->tree = app(MenuTree::class);
    }

    /**
     * @param  array<int, array<string, mixed>>  $children
     * @return array<string, mixed>
     */
    private function link(string $label, ?LinkRef $ref = null, ?string $url = null, array $children = [], ?int $id = null): array
    {
        return ['id' => $id, 'label' => $label, 'kind' => 'link', 'url' => $url, 'url_ref' => $ref?->toArray(), 'children' => $children];
    }

    /**
     * @param  array<int, array<string, mixed>>  $children
     * @return array<string, mixed>
     */
    private function heading(string $label, array $children = [], ?int $id = null): array
    {
        return ['id' => $id, 'label' => $label, 'kind' => 'heading', 'children' => $children];
    }

    /**
     * @param  array<int, array<string, mixed>>  $header
     * @param  array<int, array<string, mixed>>  $footer
     * @return array{header: array<int, array<string, mixed>>, footer: array<int, array<string, mixed>>}
     */
    private function drafts(array $header = [], array $footer = []): array
    {
        return ['header' => $header, 'footer' => $footer];
    }

    private function category(string $name, bool $active = true, ?Organization $org = null): RentalCategory
    {
        return RentalCategory::factory()->create([
            'organization_id' => ($org ?? $this->org)->id, 'name' => $name, 'slug' => str($name)->slug()->toString(), 'is_active' => $active,
        ]);
    }

    private function page(string $title, bool $published = true): Page
    {
        return Page::withoutGlobalScope('organization')->create([
            'organization_id' => $this->org->id, 'title' => $title, 'slug' => str($title)->slug()->toString(),
            'published_at' => $published ? now()->subDay() : null, 'show_in_menu' => false,
        ]);
    }

    private function row(int $id): MenuItem
    {
        return MenuItem::withoutGlobalScope('organization')->findOrFail($id);
    }

    private function rows(?Organization $org = null)
    {
        return MenuItem::withoutGlobalScope('organization')->where('organization_id', ($org ?? $this->org)->id)->orderBy('id')->get();
    }

    private function errorsOf(callable $callback): array
    {
        try {
            $callback();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('a ValidationException was expected');
    }

    public function test_a_tree_round_trips_with_children_positions_and_headings(): void
    {
        $category = $this->category('Nagrzewnice');
        $saved = $this->tree->save($this->org, $this->drafts(
            [
                $this->link('Start', new LinkRef('page', $this->page('Start')->id)),
                $this->link('Wypożyczalnia', LinkRef::catalogue('rentals'), null, [$this->link('Nagrzewnice', new LinkRef('rental_category', $category->id))]),
                $this->link('Kontakt', null, 'tel:+48600000000'),
            ],
            [
                $this->heading('Oferta', [$this->link('Katalog', LinkRef::catalogue('rentals')), $this->link('Blog', null, 'https://example.org/blog')]),
            ],
        ));

        $this->assertSame(['Start', 'Wypożyczalnia', 'Kontakt'], array_column($saved['header'], 'label'));
        $this->assertSame(['Nagrzewnice'], array_column($saved['header'][1]['children'], 'label'));
        $this->assertSame('heading', $saved['footer'][0]['kind']);
        $this->assertSame(['Katalog', 'Blog'], array_column($saved['footer'][0]['children'], 'label'));
        $this->assertNotNull($saved['header'][0]['id'], 'new nodes come back with their ids');

        $parent = MenuItem::withoutGlobalScope('organization')->where('label', 'Wypożyczalnia')->firstOrFail();
        $child = MenuItem::withoutGlobalScope('organization')->where('label', 'Nagrzewnice')->firstOrFail();
        $this->assertSame($parent->id, $child->parent_id);
        $this->assertSame($parent->location, $child->location);
        $this->assertSame($this->org->id, $child->organization_id);
        $this->assertSame([0, 1, 2], collect($saved['header'])->map(fn ($n) => $this->row($n['id'])->position)->all());
        $this->assertSame('/wypozyczalnia/nagrzewnice', $child->url, 'the url is the cached path of the pointer');
        $this->assertNull(MenuItem::withoutGlobalScope('organization')->where('label', 'Oferta')->firstOrFail()->url);
    }

    public function test_an_existing_tree_is_reordered_renamed_moved_between_trees_and_pruned(): void
    {
        $first = $this->tree->save($this->org, $this->drafts(
            [$this->link('A', null, '/a'), $this->link('B', null, '/b'), $this->link('C', null, '/c', [$this->link('C1', null, '/c1')])],
            [$this->link('F', null, '/f')],
        ));
        [$a, $b, $c] = $first['header'];
        $f = $first['footer'][0];

        $second = $this->tree->save($this->org, $this->drafts(
            [$this->link('C renamed', null, '/c', [], $c['id']), $this->link('A', null, '/a', [$this->link('B under A', null, '/b', [], $b['id'])], $a['id'])],
            [$this->link('F', null, '/f', [], $f['id']), $this->link('A moved?', null, '/x')],
        ));

        $this->assertSame(['C renamed', 'A'], array_column($second['header'], 'label'));
        $this->assertSame($c['id'], $second['header'][0]['id'], 'the row is updated, not recreated');
        $this->assertSame('B under A', $second['header'][1]['children'][0]['label']);
        $this->assertSame($b['id'], $second['header'][1]['children'][0]['id'], 'a node re-parented keeps its row');
        $this->assertDatabaseMissing('menu_items', ['label' => 'C1']);
        $this->assertCount(5, $this->rows(), 'C renamed, A, B under A, F, A moved?');

        // A node can move to the other tree: it keeps its id, its location follows the draft.
        $third = $this->tree->save($this->org, $this->drafts(
            [$this->link('C renamed', null, '/c', [], $c['id'])],
            [$this->link('A', null, '/a', [], $a['id'])],
        ));
        $this->assertSame(MenuLocation::FOOTER, $this->row($a['id'])->location);
        $this->assertNull($this->row($a['id'])->parent_id);
        $this->assertSame(['A'], array_column($third['footer'], 'label'));
        $this->assertCount(2, $this->rows());
    }

    public function test_depth_is_limited_to_two_levels_and_headings_stay_on_top(): void
    {
        $tooDeep = $this->drafts([$this->link('A', null, '/a', [$this->link('B', null, '/b', [$this->link('C', null, '/c')])])]);
        $headingBelow = $this->drafts([$this->link('A', null, '/a', [$this->heading('H')])]);

        $this->assertArrayHasKey('header.0.children.0.children', $this->tree->validate($this->org, $tooDeep));
        $this->assertArrayHasKey('header.0.children.0.kind', $this->tree->validate($this->org, $headingBelow));
        $this->assertSame([], $this->rows()->all());

        $this->expectException(ValidationException::class);
        $this->tree->save($this->org, $tooDeep);
    }

    public function test_every_field_is_validated_with_a_path_the_editor_can_show(): void
    {
        $errors = $this->tree->validate($this->org, $this->drafts([
            $this->link('', null, '/ok'),
            $this->link(str_repeat('x', 101), null, '/ok'),
            $this->link('Bez celu'),
            $this->link('Niebezpieczny', null, 'javascript:alert(1)'),
            $this->link('Wskazanie', new LinkRef('page', 1), null),
            ['label' => 'Zly rodzaj', 'kind' => 'banner', 'url' => '/x'],
            'not a node',
            $this->heading('Nagłówek bez linku — poprawny'),
        ]));

        $this->assertSame([
            'header.0.label', 'header.1.label', 'header.2.url', 'header.3.url', 'header.5.kind', 'header.6',
        ], array_keys($errors));
        $this->assertSame([], $this->tree->validate($this->org, $this->drafts([$this->heading('Sam nagłówek')])), 'a heading needs no address');
    }

    public function test_both_trees_are_required_and_nothing_else_is_accepted(): void
    {
        $this->assertArrayHasKey('footer', $this->tree->validate($this->org, ['header' => []]));
        $this->assertArrayHasKey('both', $this->tree->validate($this->org, $this->drafts() + ['both' => []]));
        $this->assertArrayHasKey('header', $this->tree->validate($this->org, ['header' => ['x' => []], 'footer' => []]), 'a map is not a list');
    }

    public function test_a_pointer_to_another_tenants_object_is_refused_without_naming_it(): void
    {
        $other = Organization::factory()->equipmentRental()->create();
        $foreign = $this->category('Cudza kategoria', true, $other);

        $errors = $this->errorsOf(fn () => $this->tree->save($this->org, $this->drafts([$this->link('Cudza', new LinkRef('rental_category', $foreign->id))])));

        $this->assertSame(['header.0.url' => ['Wybierz cel z listy.']], $errors);
        $this->assertCount(0, $this->rows());
    }

    public function test_a_pointer_to_a_hidden_or_deleted_target_saves_and_is_flagged_not_refused(): void
    {
        $inactive = $this->category('Wyłączona', false);
        $gone = $this->category('Usunięta');
        $goneId = $gone->id;
        $gone->delete();

        $saved = $this->tree->save($this->org, $this->drafts([
            $this->link('Ukryta', new LinkRef('rental_category', $inactive->id)),
            $this->link('Znikła', new LinkRef('rental_category', $goneId)),
            $this->link('Nieistniejąca strona', new LinkRef('page', 999999)),
        ]));

        [$hidden, $missing, $nonexistent] = $saved['header'];
        $this->assertFalse($hidden['visible']);
        $this->assertSame('hidden', $hidden['status']);
        $this->assertStringContainsString('nieaktywna', $hidden['warning']);
        $this->assertSame('missing', $missing['status']);
        $this->assertSame('Cel usunięty', $missing['target_label']);
        $this->assertSame('missing', $nonexistent['status']);
    }

    public function test_rows_of_another_tenant_cannot_be_touched_or_deleted(): void
    {
        $other = Organization::factory()->equipmentRental()->create();
        $theirs = $this->tree->save($other, $this->drafts([$this->link('Cudza pozycja', null, '/cudza')]));
        $theirId = $theirs['header'][0]['id'];

        $errors = $this->errorsOf(fn () => $this->tree->save($this->org, $this->drafts([$this->link('Przejęta', null, '/x', [], $theirId)])));

        $this->assertArrayHasKey('header.0.id', $errors);
        $this->assertSame('Cudza pozycja', $this->row($theirId)->label);

        // A save of this tenant never deletes rows it does not own, however empty its own draft is.
        $this->tree->save($this->org, $this->drafts());
        $this->assertDatabaseHas('menu_items', ['id' => $theirId]);
    }

    public function test_an_id_cannot_appear_twice_and_fields_that_move_rows_are_ignored(): void
    {
        $saved = $this->tree->save($this->org, $this->drafts([$this->link('A', null, '/a')]));
        $id = $saved['header'][0]['id'];

        $errors = $this->tree->validate($this->org, $this->drafts([$this->link('A', null, '/a', [], $id)], [$this->link('A again', null, '/a', [], $id)]));
        $this->assertArrayHasKey('footer.0.id', $errors);

        $other = Organization::factory()->create();
        $node = $this->link('A', null, '/a', [], $id) + ['organization_id' => $other->id, 'parent_id' => 999, 'position' => 50, 'location' => 'footer'];
        $this->tree->save($this->org, $this->drafts([$node]));

        $row = $this->row($id);
        $this->assertSame($this->org->id, $row->organization_id);
        $this->assertNull($row->parent_id);
        $this->assertSame(0, $row->position);
        $this->assertSame(MenuLocation::HEADER, $row->location);
    }

    public function test_one_bad_node_leaves_the_whole_menu_untouched(): void
    {
        $saved = $this->tree->save($this->org, $this->drafts([$this->link('Stara', null, '/stara')], [$this->link('Stopka', null, '/s')]));
        $before = $this->tree->revision($this->org);

        $errors = $this->errorsOf(fn () => $this->tree->save($this->org, $this->drafts(
            [$this->link('Nowa nazwa', null, '/stara', [], $saved['header'][0]['id'])],
            [$this->link('Zła', null, 'javascript:x')],
        )));

        $this->assertArrayHasKey('footer.0.url', $errors);
        $this->assertSame($before, $this->tree->revision($this->org));
        $this->assertSame('Stara', $this->row($saved['header'][0]['id'])->label);
    }

    public function test_a_stale_revision_is_refused(): void
    {
        $this->tree->save($this->org, $this->drafts([$this->link('A', null, '/a')]));
        $revision = $this->tree->revision($this->org);

        // Somebody else changes the menu meanwhile (here: a page joins it).
        $page = $this->page('Nowa');
        $page->update(['show_in_menu' => true, 'menu_location' => 'header']);

        $errors = $this->errorsOf(fn () => $this->tree->save($this->org, $this->drafts(), $revision));

        $this->assertArrayHasKey('revision', $errors);
        $this->assertCount(2, $this->rows(), 'nothing was deleted');

        $this->tree->save($this->org, $this->tree->loadAll($this->org), $this->tree->revision($this->org));
    }

    public function test_saving_clears_the_cache_of_the_storefront_menu_after_the_commit(): void
    {
        $this->tree->save($this->org, $this->drafts([$this->link('Pierwsza', null, '/p')]));
        $key = "navigation.menu.v3.header.{$this->org->id}";
        Cache::put($key, [['label' => 'Stara', 'href' => '/s', 'children' => []]], 600);

        $this->tree->save($this->org, $this->drafts([$this->link('Druga', null, '/d')]));

        $this->assertFalse(Cache::has($key));
    }

    public function test_saving_keeps_the_page_flags_in_step_with_the_tree(): void
    {
        $page = $this->page('O nas');
        $other = $this->page('Regulamin');
        $other->update(['show_in_menu' => true, 'menu_location' => 'header']);
        $this->assertSame(1, $this->rows()->count());

        $this->tree->save($this->org, $this->drafts(
            [$this->link('O nas', new LinkRef('page', $page->id))],
            [$this->link('O nas w stopce', new LinkRef('page', $page->id))],
        ));

        $page->refresh();
        $other->refresh();
        $this->assertTrue($page->show_in_menu);
        $this->assertSame(MenuLocation::BOTH, $page->menu_location);
        $this->assertFalse($other->show_in_menu, 'its entry was dropped from the tree');
    }

    public function test_describe_names_the_target_and_says_why_a_node_is_not_shown(): void
    {
        $promotion = Promotion::factory()->active()->create([
            'organization_id' => $this->org->id, 'title' => 'Zimowa', 'slug' => 'zimowa', 'valid_until' => now()->subDay(),
        ]);
        $draft = [
            $this->link('Promo', new LinkRef('promotion', $promotion->id)),
            $this->link('Własny', null, 'https://example.org'),
            $this->link('Pusty', null, '#'),
            $this->heading('Pusty nagłówek'),
            $this->heading('Nagłówek z dzieckiem', [$this->link('Dziecko', null, '/d')]),
        ];
        $draft[2]['is_active'] = false;

        [$promo, $own, $inactive, $emptyHeading, $heading] = $this->tree->describe($this->org, $draft);

        $this->assertSame('Promocja', $promo['target_type']);
        $this->assertSame('Zimowa', $promo['target_label']);
        $this->assertFalse($promo['visible']);
        $this->assertStringContainsString('już się zakończyła', $promo['warning']);

        $this->assertSame(['Własny link', 'https://example.org', 'ok', true, null], [$own['target_type'], $own['target_label'], $own['status'], $own['visible'], $own['warning']]);
        $this->assertSame('inactive', $inactive['status']);
        $this->assertFalse($inactive['visible']);

        $this->assertFalse($emptyHeading['visible']);
        $this->assertNotNull($emptyHeading['warning']);
        $this->assertTrue($heading['visible']);
        $this->assertTrue($heading['children'][0]['visible']);
        $this->assertSame('Nagłówek', $heading['target_type']);
    }

    public function test_a_child_of_an_inactive_parent_says_why_it_is_not_on_the_site(): void
    {
        $category = $this->category('Nagrzewnice');
        $parent = $this->link('Rodzic', null, '/r', [
            $this->link('Dziecko', new LinkRef('rental_category', $category->id)),
            $this->link('Wyłączone dziecko', null, '/w'),
        ]);
        $parent['is_active'] = false;
        $parent['children'][1]['is_active'] = false;

        [$described] = $this->tree->describe($this->org, [$parent]);
        [$child, $off] = $described['children'];

        $this->assertFalse($child['visible']);
        $this->assertSame('ok', $child['status']);
        $this->assertSame('Podmenu wyłączonej pozycji — nie pokaże się na stronie', $child['warning']);
        $this->assertSame('pozycja jest wyłączona', $off['warning'], 'its own switch is the more specific reason');
    }

    public function test_every_node_carries_a_human_meta_line(): void
    {
        $category = $this->category('Nagrzewnice');
        $gone = $this->category('Usunięta');
        $goneId = $gone->id;
        $gone->delete();

        $nodes = $this->tree->describe($this->org, [
            $this->link('A', new LinkRef('rental_category', $category->id), null, [$this->link('B', LinkRef::catalogue('rentals'))]),
            $this->link('C', null, 'tel:+48600000000'),
            $this->link('D', new LinkRef('rental_category', $goneId)),
            $this->heading('E'),
        ]);

        $this->assertSame(['0 produktów', 'Katalog', 'Własny adres', null, null], [$nodes[0]['meta'], $nodes[0]['children'][0]['meta'], $nodes[1]['meta'], $nodes[2]['meta'], $nodes[3]['meta']]);
    }

    public function test_a_draft_over_the_node_limit_is_refused_before_anything_is_looked_up(): void
    {
        $nodes = array_map(fn (int $n): array => $this->link("P{$n}", new LinkRef('page', $n + 1)), range(1, MenuTree::MAX_NODES + 1));

        $this->app->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $errors = $this->tree->validate($this->org, $this->drafts($nodes));
        $lookups = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], '"pages"') || str_contains($q['query'], '`pages`'))->count();

        $this->assertArrayHasKey('header', $errors);
        $this->assertSame(0, $lookups, 'the resolver is not warmed for a draft that is refused anyway');
    }

    public function test_a_parent_with_a_dead_link_but_live_children_is_still_shown_as_a_label(): void
    {
        $dead = $this->category('Martwa', false);
        $live = $this->category('Żywa');

        [$parent] = $this->tree->describe($this->org, [
            $this->link('Rodzic', new LinkRef('rental_category', $dead->id), null, [$this->link('Żywa', new LinkRef('rental_category', $live->id))]),
        ]);

        $this->assertTrue($parent['visible']);
        $this->assertSame('hidden', $parent['status']);

        $resolved = app(NavigationService::class)->resolveNodes($this->tree->normalise([$parent]), $this->org);
        $this->assertSame([['label' => 'Rodzic', 'href' => null, 'children' => [['label' => 'Żywa', 'href' => '/wypozyczalnia/zywa']]]], $resolved);
    }

    public function test_describing_a_tree_costs_one_query_per_target_type_not_per_node(): void
    {
        $small = [$this->link('K1', new LinkRef('rental_category', $this->category('K1')->id))];
        $large = [];
        foreach (range(2, 6) as $n) {
            $large[] = $this->link("K{$n}", new LinkRef('rental_category', $this->category("K{$n}")->id));
        }

        $count = function (array $nodes): int {
            $this->app->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->tree->describe($this->org, $nodes);

            return count(DB::getQueryLog());
        };

        $this->assertSame($count($small), $count($large));
    }

    public function test_a_new_node_takes_its_label_from_the_target(): void
    {
        $category = $this->category('Zagęszczarki płytowe');

        $node = $this->tree->newNode($this->org, MenuItemKind::LINK, new LinkRef('rental_category', $category->id));

        $this->assertNull($node['id']);
        $this->assertSame('Zagęszczarki płytowe', $node['label']);
        $this->assertSame('/wypozyczalnia/zageszczarki-plytowe', $node['url']);
        $this->assertTrue($node['visible']);
        $this->assertSame('Nagłówek', $this->tree->newNode($this->org, MenuItemKind::HEADING, null, null, 'Oferta')['target_type']);
    }

    public function test_the_preview_is_the_storefront_markup_and_hides_unavailable_entries(): void
    {
        $category = $this->category('Nagrzewnice');
        $hidden = $this->category('Ukryta', false);
        $draft = [
            $this->link('Start', null, '/'),
            $this->link('Wypożyczalnia', LinkRef::catalogue('rentals'), null, [
                $this->link('Nagrzewnice', new LinkRef('rental_category', $category->id)),
                $this->link('Ukryta kategoria', new LinkRef('rental_category', $hidden->id)),
            ]),
            $this->heading('Pusty nagłówek', [$this->link('Ukryta kategoria 2', new LinkRef('rental_category', $hidden->id))]),
        ];

        $html = $this->tree->preview($this->org, 'header', $draft);

        $this->assertStringContainsString('Start', $html);
        $this->assertStringContainsString('aria-expanded="true"', $html, 'dropdowns are open in a preview');
        $this->assertStringContainsString('href="/wypozyczalnia/nagrzewnice"', $html);
        $this->assertStringNotContainsString('Ukryta kategoria', $html);
        $this->assertStringNotContainsString('Pusty nagłówek', $html);

        $footer = $this->tree->preview($this->org, MenuLocation::FOOTER, [
            $this->heading('Oferta', [$this->link('Katalog', LinkRef::catalogue('rentals'))]),
            $this->link('Regulamin', null, '/regulamin'),
        ]);
        $this->assertStringContainsString('Oferta', $footer);
        $this->assertStringContainsString(__('storefront.footer.navigation'), $footer, 'links without a submenu share one column');
        $this->assertStringContainsString('href="/regulamin"', $footer);
    }

    /**
     * @return array<int, int> ids of `$count` published pages of `$org`, inserted without model events
     */
    private function pages(int $count, ?Organization $org = null): array
    {
        $org ??= $this->org;
        $now = now();

        Page::withoutGlobalScope('organization')->insert(array_map(fn (int $n): array => [
            'organization_id' => $org->id, 'title' => "Strona {$n}", 'slug' => "strona-{$org->id}-{$n}",
            'published_at' => $now->copy()->subDay(), 'show_in_menu' => false, 'created_at' => $now, 'updated_at' => $now,
        ], range(1, $count)));

        return Page::withoutGlobalScope('organization')->where('organization_id', $org->id)->orderBy('id')->pluck('id')->all();
    }

    public function test_a_pointer_to_another_tenants_object_is_refused_even_past_the_resolvers_request_cap(): void
    {
        $other = Organization::factory()->equipmentRental()->create();
        $foreign = $this->pages(1, $other)[0];
        $ghosts = array_map(fn (int $n): array => $this->link("Duch {$n}", new LinkRef('page', 900000 + $n)), range(1, 150));
        $footer = array_map(fn (int $n): array => $this->link("Duch stopki {$n}", new LinkRef('page', 910000 + $n)), range(1, 50));
        $footer[] = $this->link('Cudza strona jako 201.', new LinkRef('page', $foreign));

        $errors = $this->tree->validate($this->org, $this->drafts($ghosts, $footer));

        $this->assertSame(['footer.50.url'], array_keys($errors), 'the 201st distinct pointer is checked like the first');
        $this->assertSame(['Wybierz cel z listy.'], [$errors['footer.50.url']]);
    }

    public function test_a_menu_with_more_than_the_generic_cap_of_pointers_has_no_false_missing_entries(): void
    {
        $ids = $this->pages(210);
        $header = array_map(fn (int $id): array => $this->link("H{$id}", new LinkRef('page', $id)), array_slice($ids, 0, 105));
        $footer = array_map(fn (int $id): array => $this->link("F{$id}", new LinkRef('page', $id)), array_slice($ids, 105));

        $saved = $this->tree->save($this->org, $this->drafts($header, $footer));

        $statuses = array_unique(array_merge(array_column($saved['header'], 'status'), array_column($saved['footer'], 'status')));
        $this->assertSame(['ok'], $statuses);
        $this->assertCount(210, $this->rows());
        $this->assertSame('/strona-'.$this->org->id.'-210', $this->row($saved['footer'][104]['id'])->url);

        $this->app->forgetScopedInstances();
        $resolved = app(NavigationService::class)->resolveNodes($this->tree->nodes($this->org, 'footer'), $this->org);
        $this->assertCount(105, $resolved, 'the storefront shows all of them too');
    }

    public function test_a_typed_address_is_not_kept_next_to_a_pointer_unless_it_is_safe(): void
    {
        $saved = $this->tree->save($this->org, $this->drafts([
            $this->link('Skasowany cel, groźny adres', new LinkRef('page', 987654), 'javascript:alert(1)'),
            $this->link('Skasowany cel, długi adres', new LinkRef('page', 987655), 'https://example.org/'.str_repeat('a', 5000)),
            $this->link('Skasowany cel, dobry adres', new LinkRef('page', 987656), '/zapasowy'),
        ]));

        $urls = array_map(fn (array $node): ?string => $this->row($node['id'])->url, $saved['header']);

        $this->assertSame([null, null, '/zapasowy'], $urls);
    }

    public function test_a_tree_belongs_to_the_header_or_the_footer(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->tree->load($this->org, 'both');
    }
}
