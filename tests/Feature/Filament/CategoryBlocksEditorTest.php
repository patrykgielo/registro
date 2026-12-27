<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Forms\Components\SectionBuilder;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Filament\Resources\RentalCategoryResource;
use App\Filament\Sections\SectionLibrary;
use App\Filament\Support\CategoryBlockDiagnostics;
use App\Models\Organization;
use App\Models\Page;
use App\Models\RentalCategory;
use App\Support\ContentGrid\GridCategoryOptions;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** The forms of the blocks "Kategorie" and "Produkty w zakładkach". */
class CategoryBlocksEditorTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFormTestSupport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpServiceFormTenant();
    }

    public function test_a_new_section_works_with_its_defaults(): void
    {
        $page = $this->openPage([]);

        foreach (['tiles_overlay', 'tabs'] as $card) {
            $page->callAction(TestAction::make(SectionBuilder::ADD_ACTION)->schemaComponent('content')->arguments(['preset' => $card]));
        }

        $page->call('save')->assertHasNoFormErrors();
        [$tiles, $tabs] = array_column(Page::sole()->content, 'data');

        $this->assertSame('Kategorie', $tiles['heading']);
        $this->assertSame('overlay', $tiles['layout']);
        $this->assertSame('all', $tiles['source']);
        $this->assertEquals(4, $tiles['columns']);
        $this->assertTrue($tiles['show_count']);
        $this->assertTrue($tiles['show_price']);
        $this->assertTrue($tiles['show_catalogue_link']);
        $this->assertSame(['inherit', 'auto'], [$tiles['product_card_style'], $tiles['service_card_variant']]);
        $this->assertSame('Sprzęt według kategorii', $tabs['heading']);
        $this->assertSame('all', $tabs['source']);
        $this->assertEquals(4, $tabs['per_tab']);
        $this->assertSame('manual', $tabs['sort']);
    }

    public function test_a_stored_section_with_missing_or_unknown_values_stays_saveable(): void
    {
        $page = $this->openPage([
            ['type' => 'category_tiles', 'data' => ['layout' => 'zzz', 'columns' => 9, 'source' => 'zzz', 'product_card_style' => 'zzz']],
            ['type' => 'product_tabs', 'data' => ['per_tab' => 5, 'sort' => 'zzz', 'service_card_variant' => 'zzz']],
        ]);

        $page->call('save')->assertHasNoFormErrors();
        [$tiles, $tabs] = array_column(Page::sole()->content, 'data');

        $this->assertSame(['photo', 'all'], [$tiles['layout'], $tiles['source']]);
        $this->assertEquals(4, $tiles['columns']);
        $this->assertEquals(4, $tabs['per_tab']);
        $this->assertSame(['manual', 'auto'], [$tabs['sort'], $tabs['service_card_variant']]);
    }

    public function test_the_layout_is_chosen_with_radios_named_by_their_text(): void
    {
        $html = $this->openPage([['type' => 'category_tiles', 'data' => []]])->html();

        $this->assertStringContainsString('role="radiogroup"', $html);

        foreach (['photo' => 'Zdjęcie nad nazwą', 'overlay' => 'Nazwa na zdjęciu', 'icon' => 'Ikona'] as $value => $label) {
            $this->assertMatchesRegularExpression('/type="radio"\s+value="'.$value.'"/', $html);
            $this->assertMatchesRegularExpression('/<img class="sb-choice__picture" alt="" src="data:image[^"]+"><span>'.$label.'<\/span>/', $html);
        }
    }

    public function test_the_tab_block_takes_at_most_eight_categories_also_on_the_server(): void
    {
        $ids = array_map(fn (int $i): int => $this->category("Kategoria {$i}")->id, range(1, 9));
        $page = $this->openPage([['type' => 'product_tabs', 'data' => ['source' => 'picked', 'category_ids' => [$ids[0]]]]]);
        $path = 'data.content.'.array_key_first($page->get('data.content')).'.data.category_ids';

        $page->set($path, $ids)->call('save')->assertHasFormErrors([Str::after($path, 'data.')]);

        $page->set($path, array_slice($ids, 0, 8))->call('save')->assertHasNoFormErrors();
        $this->assertCount(8, Page::sole()->content[0]['data']['category_ids']);
    }

    public function test_only_categories_of_this_tenant_are_offered_and_kept(): void
    {
        $own = $this->category('Własna');
        $other = Organization::factory()->equipmentRental()->create();
        $foreign = RentalCategory::create(['organization_id' => $other->id, 'name' => 'Obca', 'slug' => 'obca', 'is_active' => true]);

        $page = $this->openPage([['type' => 'category_tiles', 'data' => ['source' => 'picked', 'category_ids' => [$foreign->id, $own->id, 999999]]]]);

        $this->assertSame([$own->id], array_keys(app(GridCategoryOptions::class)->all()));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([$own->id], Page::sole()->content[0]['data']['category_ids']);
    }

    public function test_a_pick_whose_categories_were_deleted_does_not_block_saving(): void
    {
        $gone = $this->category('Usunięta');
        $content = [];

        foreach (['category_tiles', 'product_tabs'] as $type) {
            $content[] = ['type' => $type, 'data' => ['source' => 'picked', 'category_ids' => [$gone->id]]];
        }

        $gone->delete();
        $page = $this->openPage($content);

        $this->assertStringContainsString('sb-chip--warn">Wybierz kategorie', $page->html());
        $this->assertStringContainsString('Wybierz kategorie. Bez nich sekcja nie pokaże się na stronie.', $page->html());

        $page->set('data.title', 'Nowy tytuł')->call('save')->assertHasNoFormErrors();

        $this->assertSame('Nowy tytuł', Page::sole()->title);
        $this->assertSame([[], []], array_column(array_column(Page::sole()->content, 'data'), 'category_ids'));
    }

    public function test_the_diagnosis_counts_the_skipped_picks_in_the_right_form(): void
    {
        $this->rentalService();
        $diagnosis = fn (int $empty): string => (string) app(CategoryBlockDiagnostics::class)->tiles(['source' => 'picked', 'category_ids' => [
            $this->category()->id,
            ...array_map(fn (int $i): int => $this->category("Pusta {$empty} {$i}")->id, range(1, $empty)),
        ]]);

        $this->assertStringContainsString('Pominiemy 1 kategorię, bo jest pusta lub wyłączona.', $diagnosis(1));
        $this->assertStringContainsString('Pominiemy 2 kategorie, bo są puste lub wyłączone.', $diagnosis(2));
        $this->assertStringContainsString('Pominiemy 5 kategorii, bo są puste lub wyłączone.', $diagnosis(5));
    }

    public function test_the_editor_says_what_the_page_will_show(): void
    {
        $this->rentalService();
        $empty = $this->category('Pusta');

        $html = $this->openPage([
            ['type' => 'category_tiles', 'data' => []],
            ['type' => 'product_tabs', 'data' => ['source' => 'picked', 'category_ids' => [$this->category()->id, $empty->id]]],
        ])->html();

        $this->assertStringContainsString('Pokażemy 1 kategorię.', $html);
        $this->assertStringContainsString('1 bez zdjęcia kategorii i produktów, pokażemy ikonę.', $html);
        $this->assertStringContainsString('Pokażemy 1 kategorię, bez paska zakładek.', $html);
        $this->assertStringContainsString('href="'.RentalCategoryResource::getUrl('index').'"', $html);
    }

    public function test_the_diagnosis_tells_own_photos_from_product_photos_and_is_built_once(): void
    {
        $this->rentalService(['featured_image' => 'services/featured/a.jpg']);
        foreach (['Druga', 'Trzecia'] as $name) {
            $category = $this->category($name);
            $this->rentalService(['rental_category_id' => $category->id, 'name' => $name, 'slug' => Str::slug($name), 'featured_image' => 'services/featured/a.jpg']);
        }
        // The last one has a photo of its own.
        $category->update(['image' => 'categories/x.jpg']);

        $diagnostics = app(CategoryBlockDiagnostics::class);
        $html = (string) $diagnostics->tiles([]);

        $this->assertStringContainsString('Pokażemy 3 kategorie.', $html);
        $this->assertStringContainsString('2 bez zdjęcia, pokażemy zdjęcie produktu.', $html);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $diagnostics->tiles([]);
        $read = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => Str::contains($sql, ['rental_categories', 'services']));
        $this->assertSame([], $read, 'the second evaluation of the same state reads no catalogue');

        $this->assertStringNotContainsString('bez zdjęcia', (string) $diagnostics->tiles(['layout' => 'icon']));
    }

    public function test_the_list_names_the_section_and_shows_only_what_it_states(): void
    {
        $html = $this->openPage([
            ['type' => 'category_tiles', 'data' => ['layout' => 'icon', 'heading' => 'Sprzęt', 'source' => 'picked', 'category_ids' => []]],
            ['type' => 'product_tabs', 'data' => ['per_tab' => 8, 'source' => 'picked', 'category_ids' => [$this->category()->id]]],
        ])->html();

        $this->assertStringContainsString('<strong>Kafle z ikoną</strong><span class="sb-title"> — Sprzęt</span>', $html);
        $this->assertStringContainsString('<strong>Produkty w zakładkach</strong>', $html);
        $this->assertStringContainsString('sb-chip--warn">Wybierz kategorie', $html);
        $this->assertStringContainsString('1 wybrana kategoria', $html);
        $this->assertStringContainsString('Do 8 produktów w zakładce', $html);
    }

    public function test_the_three_tile_cards_are_told_apart(): void
    {
        foreach (['tiles_photo' => [], 'tiles_overlay' => ['layout' => 'overlay'], 'tiles_icon' => ['layout' => 'icon']] as $key => $data) {
            $this->assertSame($key, SectionLibrary::matching('category_tiles', $data)?->key);
        }

        $this->assertSame('tabs', SectionLibrary::matching('product_tabs', [])?->key);
    }

    /** @param  array<int, array<string, mixed>>  $content */
    private function openPage(array $content): Testable
    {
        $page = Page::create([
            'organization_id' => $this->tenant->id,
            'title' => 'Strona',
            'slug' => 'strona',
            'layout' => PageLayout::DEFAULT,
            'content' => $content,
        ]);

        return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    }
}
