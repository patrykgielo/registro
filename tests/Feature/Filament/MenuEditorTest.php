<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\MenuItemKind;
use App\Enums\MenuLocation;
use App\Filament\Pages\MenuEditor;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Page;
use App\Models\RentalCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Offer phase 2, 2.6: the "Menu strony" editor page - who may open it, that every button changes the
 * draft only (nothing is stored before "Zapisz menu"), the two-level rules, drag and drop, adding from the
 * suggestions, saving with the revision and the stale-menu refusal, and tenant isolation.
 */
class MenuEditorTest extends TestCase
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

    private function editor(): Testable
    {
        $this->actingAsRole('admin');
        // The resolver memoises per request; a Livewire test shares one container across calls.
        $this->app->forgetScopedInstances();

        return Livewire::test(MenuEditor::class);
    }

    /**
     * The editor with its draft writable from the "browser": the real one locks it. For the tests that prove
     * a TAMPERED draft is still refused by MenuTree on save (defence in depth, should the lock ever go).
     */
    private function tamperableEditor(): Testable
    {
        $this->actingAsRole('admin');
        $this->app->forgetScopedInstances();

        return Livewire::test(TamperableMenuEditor::class);
    }

    public function test_the_browser_cannot_write_the_draft(): void
    {
        $this->item('Start', ['position' => 0]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->editor()->set('draft.header.0.label', 'Podmieniona');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function item(string $label, array $attributes = []): MenuItem
    {
        return MenuItem::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'label' => $label,
            'url' => '/'.str($label)->slug(),
        ]);
    }

    private function category(string $name, bool $active = true, ?Organization $org = null): RentalCategory
    {
        return RentalCategory::factory()->create([
            'organization_id' => ($org ?? $this->org)->id, 'name' => $name, 'slug' => str($name)->slug()->toString(), 'is_active' => $active,
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function labels(Testable $component, string $location = 'header'): array
    {
        return array_map(fn (array $node): string => $node['label'], $component->get("draft.{$location}"));
    }

    private function keyOf(Testable $component, string $label, string $location = 'header'): string
    {
        foreach ($component->get("draft.{$location}") as $node) {
            if ($node['label'] === $label) {
                return $node['key'];
            }

            foreach ($node['children'] as $child) {
                if ($child['label'] === $label) {
                    return $child['key'];
                }
            }
        }

        $this->fail("no node labelled {$label} in {$location}");
    }

    // ---------------------------------------------------------------- access

    public function test_an_admin_opens_the_editor_and_sees_the_tree(): void
    {
        $this->item('Start', ['position' => 0]);
        $parent = $this->item('Wypożyczalnia', ['position' => 1]);
        $this->item('Nagrzewnice', ['position' => 0, 'parent_id' => $parent->id]);
        $this->item('Regulamin', ['location' => MenuLocation::FOOTER, 'position' => 0]);

        $this->editor()
            ->assertSee('Menu strony')
            ->assertSee('Start')
            ->assertSee('Nagrzewnice')
            ->assertSee('Tak zobaczy to klient')
            ->assertSee('Znajdź w serwisie')
            ->assertSee('data-testid="menu-tree"', false)
            ->assertDontSee('Masz niezapisane zmiany');
    }

    public function test_staff_and_customers_may_not_open_it(): void
    {
        $this->actingAsRole('admin');
        $this->assertTrue(MenuEditor::canAccess());

        foreach (['staff', 'customer'] as $role) {
            $this->actingAsRole($role);
            $this->assertFalse(MenuEditor::canAccess(), $role);
        }
    }

    public function test_it_hides_from_navigation_without_the_website_module(): void
    {
        $this->assertTrue(MenuEditor::shouldRegisterNavigation());

        $noWebsite = Organization::factory()->create(['settings' => ['modules' => ['website' => false]]]);
        session(['tenant_id' => $noWebsite->id]);

        $this->assertFalse(MenuEditor::shouldRegisterNavigation());
    }

    public function test_only_this_tenants_entries_are_loaded(): void
    {
        $this->item('Moja pozycja');
        MenuItem::factory()->create(['organization_id' => $this->other->id, 'label' => 'Cudza pozycja']);

        $this->editor()->assertSee('Moja pozycja')->assertDontSee('Cudza pozycja');
    }

    public function test_an_empty_menu_explains_what_to_do(): void
    {
        $this->editor()->assertSee('Menu w nagłówku jest puste')->assertSeeHtml('data-testid="menu-empty"');
    }

    // ---------------------------------------------------------------- the buttons

    public function test_moving_an_entry_changes_the_draft_only_until_it_is_saved(): void
    {
        $this->item('Pierwsza', ['position' => 0]);
        $this->item('Druga', ['position' => 1]);

        $component = $this->editor();
        $component->call('moveDown', $this->keyOf($component, 'Pierwsza'));

        $this->assertSame(['Druga', 'Pierwsza'], $this->labels($component));
        $component->assertSet('dirty', true)->assertSee('Masz niezapisane zmiany');
        $this->assertSame(0, MenuItem::where('label', 'Pierwsza')->value('position'), 'nothing is stored before "Zapisz menu"');

        $component->call('moveUp', $this->keyOf($component, 'Pierwsza'));
        $this->assertSame(['Pierwsza', 'Druga'], $this->labels($component));
        $component->assertSet('dirty', false);
    }

    public function test_moving_past_the_end_does_nothing_and_says_so(): void
    {
        $this->item('Pierwsza', ['position' => 0]);
        $this->item('Druga', ['position' => 1]);

        $component = $this->editor();
        $component->call('moveUp', $this->keyOf($component, 'Pierwsza'));

        $this->assertSame(['Pierwsza', 'Druga'], $this->labels($component));
        $component->assertSet('dirty', false);
        $this->assertStringContainsString('już na samej górze', $component->get('announcement'));
    }

    public function test_the_first_and_last_buttons_are_disabled(): void
    {
        $this->item('Pierwsza', ['position' => 0]);
        $this->item('Druga', ['position' => 1]);

        $html = $this->editor()->html();

        $this->assertStringContainsString('W górę: Pierwsza', $html);
        $this->assertStringContainsString('Zrób podmenu poprzedniej pozycji: Druga', $html);
        $this->assertStringContainsString('Pierwsza pozycja nie ma poprzedniej: Pierwsza', $html);
    }

    public function test_indent_makes_a_submenu_of_the_previous_entry_and_outdent_undoes_it(): void
    {
        $this->item('Start', ['position' => 0]);
        $this->item('Wypożyczalnia', ['position' => 1]);

        $component = $this->editor();
        $component->call('indent', $this->keyOf($component, 'Wypożyczalnia'));

        $this->assertSame(['Start'], $this->labels($component));
        $this->assertSame('Wypożyczalnia', $component->get('draft.header.0.children.0.label'));

        $component->call('outdent', $this->keyOf($component, 'Wypożyczalnia'));

        $this->assertSame(['Start', 'Wypożyczalnia'], $this->labels($component));
        $component->assertSet('dirty', false);
    }

    public function test_the_two_level_limit_is_kept_by_the_buttons(): void
    {
        $this->item('A', ['position' => 0]);
        $b = $this->item('B', ['position' => 1]);
        $this->item('B1', ['position' => 0, 'parent_id' => $b->id]);
        $this->item('C', ['position' => 2]);

        $component = $this->editor();

        // The first entry has no previous one.
        $component->call('indent', $this->keyOf($component, 'A'));
        $this->assertSame(['A', 'B', 'C'], $this->labels($component));

        // An entry with a submenu cannot go into one (that would be 3 levels).
        $component->call('indent', $this->keyOf($component, 'B'));
        $this->assertSame(['A', 'B', 'C'], $this->labels($component));
        $this->assertStringContainsString('najwyżej 2 poziomy', $component->get('announcement'));

        // A plain entry can; afterwards the entry above it (now with a child) still cannot.
        $component->call('indent', $this->keyOf($component, 'C'));
        $this->assertSame(['A', 'B'], $this->labels($component));
        $this->assertSame(['B1', 'C'], array_column($component->get('draft.header.1.children'), 'label'));
    }

    public function test_a_heading_stays_on_the_first_level(): void
    {
        $this->item('A', ['position' => 0]);
        $this->item('Oferta', ['position' => 1, 'kind' => MenuItemKind::HEADING, 'url' => null]);

        $component = $this->editor();
        $component->call('indent', $this->keyOf($component, 'Oferta'));

        $this->assertSame(['A', 'Oferta'], $this->labels($component));
        $this->assertStringContainsString('Nagłówek zostaje na pierwszym poziomie', $component->get('announcement'));
    }

    // ---------------------------------------------------------------- drag and drop

    public function test_a_dropped_order_is_applied(): void
    {
        $this->item('A', ['position' => 0]);
        $this->item('B', ['position' => 1]);
        $this->item('C', ['position' => 2]);

        $component = $this->editor();
        [$a, $b, $c] = [$this->keyOf($component, 'A'), $this->keyOf($component, 'B'), $this->keyOf($component, 'C')];

        // C first, B becomes a child of A.
        $component->call('applyStructure', 'header', [
            ['key' => $c, 'children' => []],
            ['key' => $a, 'children' => [$b]],
        ]);

        $this->assertSame(['C', 'A'], $this->labels($component));
        $this->assertSame(['B'], array_column($component->get('draft.header.1.children'), 'label'));
        $component->assertSet('dirty', true);
    }

    public function test_a_drop_that_breaks_the_rules_is_refused_and_the_draft_stays(): void
    {
        $this->item('A', ['position' => 0]);
        $head = $this->item('Oferta', ['position' => 1, 'kind' => MenuItemKind::HEADING, 'url' => null]);
        $this->item('Pod nagłówkiem', ['position' => 0, 'parent_id' => $head->id]);

        $component = $this->editor();
        $before = $component->get('treeVersion');

        // A heading as a child of A.
        $component->call('applyStructure', 'header', [
            ['key' => $this->keyOf($component, 'A'), 'children' => [$this->keyOf($component, 'Oferta')]],
        ]);

        $this->assertSame(['A', 'Oferta'], $this->labels($component));
        $component->assertSet('dirty', false);
        $this->assertGreaterThan($before, $component->get('treeVersion'), 'the browser list is rebuilt from the draft');
    }

    public function test_a_drop_with_an_unknown_or_missing_key_is_refused(): void
    {
        $this->item('A', ['position' => 0]);
        $this->item('B', ['position' => 1]);

        $component = $this->editor();
        $a = $this->keyOf($component, 'A');

        $component->call('applyStructure', 'header', [['key' => $a, 'children' => []], ['key' => 'i999999', 'children' => []]]);
        $this->assertSame(['A', 'B'], $this->labels($component), 'an unknown key');

        $component->call('applyStructure', 'header', [['key' => $a, 'children' => []]]);
        $this->assertSame(['A', 'B'], $this->labels($component), 'an entry missing from the new order');

        $component->call('applyStructure', 'header', [['key' => $a, 'children' => []], ['key' => $a, 'children' => []]]);
        $this->assertSame(['A', 'B'], $this->labels($component), 'the same entry twice');
    }

    // ---------------------------------------------------------------- adding

    public function test_the_search_offers_targets_of_this_tenant_only(): void
    {
        $this->category('Nagrzewnice olejowe');
        $this->category('Nagrzewnice cudze', org: $this->other);

        $this->editor()
            ->set('search', 'Nagrz')
            ->assertSee('Nagrzewnice olejowe')
            ->assertDontSee('Nagrzewnice cudze')
            ->assertSee('Kategorie');
    }

    public function test_adding_a_suggestion_appends_a_described_entry(): void
    {
        $category = $this->category('Nagrzewnice olejowe');
        $this->item('Start', ['position' => 0]);

        $component = $this->editor();
        $component->call('addTarget', "rental_category:{$category->id}");

        $this->assertSame(['Start', 'Nagrzewnice olejowe'], $this->labels($component));
        $this->assertEquals(['type' => 'rental_category', 'id' => $category->id], $component->get('draft.header.1.url_ref'));
        $this->assertSame('Kategoria', $component->get('draft.header.1.target_type'));
        $component->assertSet('dirty', true);
        $this->assertDatabaseMissing('menu_items', ['label' => 'Nagrzewnice olejowe']);
    }

    public function test_an_entry_goes_to_the_open_tab(): void
    {
        $category = $this->category('Regulamin kat');

        $component = $this->editor();
        $component->call('setTab', 'footer')->call('addTarget', "rental_category:{$category->id}");

        $this->assertSame([], $this->labels($component, 'header'));
        $this->assertSame(['Regulamin kat'], $this->labels($component, 'footer'));
    }

    public function test_a_target_of_another_tenant_cannot_be_added(): void
    {
        $foreign = $this->category('Tajna konkurenta', org: $this->other);

        $component = $this->editor();
        $component->call('addTarget', "rental_category:{$foreign->id}");

        $this->assertSame([], $this->labels($component));
        $component->assertSet('dirty', false);
    }

    public function test_the_catalogue_shortcut_adds_the_catalogue(): void
    {
        $component = $this->editor();
        $component->call('addShortcut', 'rentals');

        $this->assertSame('Katalog', $component->get('draft.header.0.target_type'));
        $this->assertEquals(['type' => 'catalogue', 'id' => 'rentals'], $component->get('draft.header.0.url_ref'));
    }

    public function test_a_heading_is_added_through_its_dialog(): void
    {
        $component = $this->editor();
        $component->callAction('addHeading', ['label' => 'Oferta']);

        $this->assertSame(['Oferta'], $this->labels($component));
        $this->assertSame('heading', $component->get('draft.header.0.kind'));
        $this->assertSame('Nagłówek', $component->get('draft.header.0.target_type'));
    }

    public function test_a_custom_link_is_added_through_its_dialog_and_validated(): void
    {
        $component = $this->editor();

        $component->callAction('addCustom', ['label' => 'Kontakt', 'url' => 'javascript:alert(1)'])->assertHasActionErrors(['url']);
        $this->assertSame([], $this->labels($component));

        $valid = $this->editor();
        $valid->callAction('addCustom', ['label' => 'Kontakt', 'url' => 'tel:+48600000000']);

        $this->assertSame(['Kontakt'], $this->labels($valid));
        $this->assertSame('Własny link', $valid->get('draft.header.0.target_type'));
    }

    // ---------------------------------------------------------------- editing, removing, discarding

    public function test_editing_changes_the_label_the_target_and_the_place(): void
    {
        $category = $this->category('Nowa kategoria');
        $this->item('Stara', ['position' => 0, 'url' => '/stara']);

        $component = $this->editor();
        $key = $this->keyOf($component, 'Stara');

        $component->callAction('editNode', [
            'label' => 'Nowa',
            'url' => '/nowa',
            'url_ref' => "rental_category:{$category->id}",
            'location' => 'footer',
            'is_active' => true,
        ], ['key' => $key]);

        $this->assertSame([], $this->labels($component, 'header'));
        $this->assertSame(['Nowa'], $this->labels($component, 'footer'));
        $this->assertEquals(['type' => 'rental_category', 'id' => $category->id], $component->get('draft.footer.0.url_ref'));
        $this->assertSame('Stara', MenuItem::first()->label, 'still only a draft');
    }

    public function test_deleting_asks_first_and_takes_the_submenu_along(): void
    {
        $parent = $this->item('Wypożyczalnia', ['position' => 0]);
        $this->item('Nagrzewnice', ['position' => 0, 'parent_id' => $parent->id]);
        $this->item('Kontakt', ['position' => 1]);

        $component = $this->editor();
        $key = $this->keyOf($component, 'Wypożyczalnia');

        $component->mountAction('deleteNode', ['key' => $key]);
        $action = $component->instance()->getMountedAction();
        $this->assertStringContainsString('Razem z nią zniknie jej podmenu (1 pozycja)', (string) $action->getModalDescription());
        $this->assertStringContainsString('Usunąć „Wypożyczalnia” z menu?', (string) $action->getModalHeading());
        $this->assertSame(3, MenuItem::count(), 'asking does not delete');

        $component->callMountedAction();

        $this->assertSame(['Kontakt'], $this->labels($component));
        $this->assertSame(3, MenuItem::count(), 'not stored until saved');
    }

    public function test_discard_returns_to_the_stored_menu(): void
    {
        $this->item('Start', ['position' => 0]);

        $component = $this->editor();
        $component->call('moveDown', $this->keyOf($component, 'Start'));
        $component->callAction('addHeading', ['label' => 'Nowy']);
        $component->assertSet('dirty', true);

        $component->callAction('discard');

        $this->assertSame(['Start'], $this->labels($component));
        $component->assertSet('dirty', false);
    }

    // ---------------------------------------------------------------- saving

    public function test_save_stores_the_tree_and_clears_the_unsaved_flag(): void
    {
        $category = $this->category('Nagrzewnice olejowe');
        $this->item('Start', ['position' => 0]);

        $component = $this->editor();
        $component->call('addTarget', "rental_category:{$category->id}");
        $component->call('indent', $this->keyOf($component, 'Nagrzewnice olejowe'));
        $component->callAction('saveMenu')->assertHasNoActionErrors();

        $component->assertSet('dirty', false);
        $start = MenuItem::where('label', 'Start')->first();
        $child = MenuItem::where('label', 'Nagrzewnice olejowe')->first();
        $this->assertSame($start->id, $child->parent_id);
        $this->assertSame('/wypozyczalnia/nagrzewnice-olejowe', $child->url);
        $this->assertEquals(['type' => 'rental_category', 'id' => $category->id], $child->url_ref);
        $this->assertNotNull($component->get('draft.header.0.children.0.id'), 'the new node got its id');
    }

    public function test_a_menu_changed_meanwhile_is_not_overwritten(): void
    {
        $this->item('Start', ['position' => 0]);

        $component = $this->editor();
        $component->callAction('addHeading', ['label' => 'Moja zmiana']);

        // Somebody else (or a page's "Pokaż w menu" switch) changes the menu.
        $this->item('Dodana przez kogoś', ['position' => 5]);

        $component->callAction('saveMenu');

        $component->assertSet('stale', true)->assertSee('Menu zostało zmienione, odkąd je otworzyłeś');
        $this->assertDatabaseMissing('menu_items', ['label' => 'Moja zmiana']);
        $this->assertDatabaseHas('menu_items', ['label' => 'Dodana przez kogoś']);

        $component->call('reload');

        $component->assertSet('stale', false);
        $this->assertContains('Dodana przez kogoś', $this->labels($component));
        $this->assertNotContains('Moja zmiana', $this->labels($component));
    }

    public function test_a_failed_save_points_at_the_entry_and_stores_nothing(): void
    {
        $this->item('Start', ['position' => 0]);

        $component = $this->tamperableEditor();
        $component->callAction('addHeading', ['label' => 'Oferta']);
        // Tampered draft: an entry without a name.
        $component->set('draft.header.1.label', '');
        $component->call('save');

        $this->assertArrayHasKey('header.1.label', $component->get('nodeErrors'));
        $component->assertSee('Wpisz nazwę pozycji');
        $this->assertDatabaseCount('menu_items', 1);
    }

    public function test_a_tampered_draft_cannot_reach_another_tenants_rows(): void
    {
        $foreign = MenuItem::factory()->create(['organization_id' => $this->other->id, 'label' => 'Cudza pozycja']);
        $this->item('Start', ['position' => 0]);

        $component = $this->tamperableEditor();
        $component->set('draft.header.0.id', $foreign->id);
        $component->call('save');

        $this->assertArrayHasKey('header.0.id', $component->get('nodeErrors'));
        $this->assertSame('Cudza pozycja', $foreign->fresh()->label);
        $this->assertSame($this->other->id, $foreign->fresh()->organization_id);
    }

    public function test_a_pointer_to_another_tenants_object_in_the_draft_is_refused_on_save(): void
    {
        $foreign = $this->category('Tajna konkurenta', org: $this->other);
        $this->item('Start', ['position' => 0]);

        $component = $this->tamperableEditor();
        $component->set('draft.header.0.url_ref', ['type' => 'rental_category', 'id' => $foreign->id]);
        $component->call('save');

        $this->assertArrayHasKey('header.0.url', $component->get('nodeErrors'));
        $component->assertDontSee('Tajna konkurenta');
        $this->assertNull(MenuItem::where('label', 'Start')->first()->url_ref);
    }

    public function test_an_unavailable_target_is_flagged_on_the_row_and_does_not_block_saving(): void
    {
        $category = $this->category('Ukryta kategoria', active: false);
        $this->item('Ukryta', ['position' => 0, 'url' => '/wypozyczalnia/ukryta', 'url_ref' => ['type' => 'rental_category', 'id' => $category->id]]);

        $component = $this->editor();

        $component->assertSee('Ukryta na stronie')->assertSeeHtml('data-testid="menu-node-warning"');
        $this->assertFalse($component->get('draft.header.0.visible'));

        $component->callAction('addHeading', ['label' => 'Oferta'])->callAction('saveMenu');
        $this->assertDatabaseHas('menu_items', ['label' => 'Oferta']);
    }

    // ---------------------------------------------------------------- preview

    public function test_the_preview_is_the_storefront_component_in_a_sandboxed_frame(): void
    {
        $parent = $this->item('Wypożyczalnia', ['position' => 0]);
        $this->item('Nagrzewnice', ['position' => 0, 'parent_id' => $parent->id]);

        $component = $this->editor();
        $document = $component->instance()->previewDocument();

        $this->assertStringContainsString('Nagrzewnice', $document);
        $this->assertStringContainsString('aria-expanded="true"', $document, 'the dropdown is shown open');
        $component->assertSeeHtml('sandbox=""')->assertSeeHtml('title="Podgląd menu: nagłówek"');
        $this->assertStringNotContainsString('<script', $document, 'the frame runs no scripts');

        // An unsaved change shows up in the preview straight away.
        $component->callAction('addHeading', ['label' => 'Tylko w podglądzie']);
        $this->assertStringNotContainsString('Tylko w podglądzie', (string) $component->instance()->previewDocument(), 'a heading without children is not shown on the site, so not in its preview either');
    }

    public function test_the_header_preview_looks_like_the_storefront_header(): void
    {
        $this->item('Start', ['position' => 0]);

        $document = $this->editor()->instance()->previewDocument();

        $this->assertStringContainsString('<header', $document);
        $this->assertStringContainsString(e($this->org->name), $document, 'the brand, as in the real header');
        $this->assertStringContainsString('Koszyk · Konto', $document, 'the cart / account stub');
        $this->assertStringContainsString('Start', $document);
    }

    public function test_the_footer_preview_looks_like_the_storefront_footer(): void
    {
        $this->item('Oferta', ['location' => MenuLocation::FOOTER, 'kind' => MenuItemKind::HEADING, 'url' => null, 'position' => 0]);
        $parent = MenuItem::where('label', 'Oferta')->first();
        $this->item('Katalog', ['location' => MenuLocation::FOOTER, 'parent_id' => $parent->id, 'position' => 0]);

        $component = $this->editor();
        $component->call('setTab', 'footer');
        $document = $component->instance()->previewDocument();

        $this->assertStringContainsString('<footer', $document);
        $this->assertStringContainsString('bg-dark-bg', $document);
        $this->assertStringContainsString('Oferta', $document);
        $this->assertStringContainsString('Katalog', $document);
    }

    public function test_an_empty_location_says_so_inside_the_preview(): void
    {
        $component = $this->editor();

        $this->assertStringContainsString('Menu jest puste', $component->instance()->previewDocument());

        // Everything switched off: not empty, but nothing to show.
        $item = $this->item('Wyłączona', ['position' => 0, 'is_active' => false]);
        $reloaded = $this->editor();
        $this->assertStringContainsString('Żadna pozycja nie jest teraz widoczna', $reloaded->instance()->previewDocument());
        $this->assertNotNull($item);

        $reloaded->call('setTab', 'footer');
        $this->assertStringContainsString('Menu jest puste', $reloaded->instance()->previewDocument());
    }

    public function test_the_preview_frame_is_sized_to_its_content(): void
    {
        $plain = $this->editor();
        $this->assertSame(66, $plain->instance()->previewHeight(), 'an empty header bar');

        $this->item('Start', ['position' => 0]);
        $parent = $this->item('Wypożyczalnia', ['position' => 1]);
        foreach (['A', 'B', 'C'] as $i => $label) {
            $this->item($label, ['position' => $i, 'parent_id' => $parent->id]);
        }

        $component = $this->editor();

        $this->assertSame(56 + 10 + 3 * 38 + 12, $component->instance()->previewHeight(), 'room for the longest open dropdown');
        $component->assertSeeHtml('style="height: 192px"');

        $component->call('setTab', 'footer');
        $this->assertSame(128, $component->instance()->previewHeight(), 'an empty footer');
    }

    public function test_the_catalogue_shortcuts_follow_what_the_business_can_use(): void
    {
        // A rental-only business: one catalogue.
        $component = $this->editor();
        $component->assertSee('+ Katalog wypożyczalni')->assertDontSee('+ Katalog usług');
        $component->call('addShortcut', 'services');
        $this->assertSame([], $this->labels($component), 'the hidden shortcut does nothing when called anyway');

        // Both kinds of business: both catalogues.
        $this->org->forceFill(['booking_type' => 'both'])->save();
        $both = $this->editor();
        $both->assertSee('+ Katalog wypożyczalni')->assertSee('+ Katalog usług');
        $both->call('addShortcut', 'services');
        $this->assertEquals(['type' => 'catalogue', 'id' => 'services'], $both->get('draft.header.0.url_ref'));

        // Appointments only: no rental catalogue.
        $this->org->forceFill(['booking_type' => 'time_slot'])->save();
        $services = $this->editor();
        $services->assertDontSee('+ Katalog wypożyczalni')->assertSee('+ Katalog usług');
        $services->call('addShortcut', 'rentals');
        $this->assertSame([], $this->labels($services));
    }

    public function test_suggestions_carry_the_human_line_and_the_path_only_as_a_tooltip(): void
    {
        $this->category('Nagrzewnice olejowe');

        $html = $this->editor()->set('search', 'Nagrz')->html();

        $this->assertStringContainsString('· 0 produktów', $html);
        $this->assertStringContainsString('title="/wypozyczalnia/nagrzewnice-olejowe"', $html);
        $this->assertStringNotContainsString('· /wypozyczalnia/nagrzewnice-olejowe', $html, 'the path is not the visible secondary text');
    }

    public function test_a_row_says_what_the_target_is_with_its_human_line(): void
    {
        $category = $this->category('Nagrzewnice olejowe');
        $this->item('Nagrzewnice', ['position' => 0, 'url' => '/wypozyczalnia/nagrzewnice-olejowe', 'url_ref' => ['type' => 'rental_category', 'id' => $category->id]]);

        $this->editor()->assertSee('Kategoria: Nagrzewnice olejowe · 0 produktów');
    }

    public function test_the_server_owned_state_cannot_be_set_from_the_browser(): void
    {
        $this->item('Start', ['position' => 0]);

        foreach (['revision' => 'x', 'baseline' => 'x', 'dirty' => true, 'stale' => true, 'tab' => 'footer', 'nodeErrors' => ['a' => 'b']] as $property => $value) {
            try {
                $this->editor()->set($property, $value);
                $this->fail("{$property} must be locked");
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_after_a_confirmed_delete_focus_goes_to_the_neighbouring_row_or_the_search_box(): void
    {
        $this->item('A', ['position' => 0]);
        $this->item('B', ['position' => 1]);
        $this->item('C', ['position' => 2]);

        $component = $this->editor();
        $a = $this->keyOf($component, 'A');
        $b = $this->keyOf($component, 'B');
        $c = $this->keyOf($component, 'C');

        $component->callAction('deleteNode', arguments: ['key' => $b])->assertDispatched('menu-editor-focus', key: $c, action: 'edit');
        $component->callAction('deleteNode', arguments: ['key' => $c])->assertDispatched('menu-editor-focus', key: $a, action: 'edit');
        $component->callAction('deleteNode', arguments: ['key' => $a])->assertDispatched('menu-editor-focus-search');
    }

    public function test_a_page_switched_into_the_menu_shows_up_in_the_editor(): void
    {
        Page::withoutGlobalScope('organization')->create([
            'organization_id' => $this->org->id, 'title' => 'O nas', 'slug' => 'o-nas', 'published_at' => now()->subDay(),
            'show_in_menu' => true, 'menu_label' => 'O nas', 'menu_location' => 'header',
        ]);

        $this->editor()->assertSee('O nas')->assertSee('Strona: O nas');
    }
}

/**
 * Test double: MenuEditor without the lock on `$draft` (a redeclared property carries its own attributes).
 */
class TamperableMenuEditor extends MenuEditor
{
    public array $draft = ['header' => [], 'footer' => []];
}
