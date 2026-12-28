<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Forms\Components\SectionBuilder;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Filament\Resources\PortfolioItems\Pages\EditPortfolioItem;
use App\Filament\Resources\Posts\Pages\EditPost;
use App\Filament\Resources\Promotions\Pages\EditPromotion;
use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Filament\Sections\SectionEditor;
use App\Filament\Sections\SectionLibrary;
use App\Filament\Support\BuilderBlocks;
use App\Filament\Support\BuilderBlockSummary;
use App\Models\Location;
use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Post;
use App\Models\Promotion;
use App\Models\Service;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The section list and the section library of the five editors (SectionBuilder, SectionLibrary).
 */
#[Group('slow')]
class SectionLibraryTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFormTestSupport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpServiceFormTenant();

        Storage::disk('public')->put('pages/images/a.jpg', 'x');
        Storage::disk('public')->put('pages/galleries/a.jpg', 'x');
    }

    // ---------------------------------------------------------------------------------------------
    // Registry
    // ---------------------------------------------------------------------------------------------

    public function test_every_card_has_a_picture_and_every_block_type_has_a_card(): void
    {
        $cards = SectionLibrary::all();
        $types = array_map(fn ($block) => $block->getName(), BuilderBlocks::allBlocks());

        foreach ($cards as $key => $card) {
            $this->assertSame($key, $card->key);
            $this->assertFileExists(resource_path("svg/sections/{$card->picture}.svg"), $key);
            $this->assertContains($card->type, [...$types, 'service_features'], $key);
        }

        // A type without a card could not be added anywhere.
        $this->assertSame([], array_values(array_diff($types, array_column($cards, 'type'))));
    }

    public function test_the_search_text_ignores_case_and_polish_letters_and_holds_synonyms(): void
    {
        $text = SectionLibrary::all()['sale']->searchText();

        $this->assertStringContainsString('produkty w promocji', $text);
        $this->assertStringContainsString('obnizone ceny', $text);
        $this->assertStringContainsString('znizka', $text);
    }

    // ---------------------------------------------------------------------------------------------
    // Every card adds its block, with defaults, and saves
    // ---------------------------------------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function pageCards(): array
    {
        $keys = [
            'hero', 'tiles_photo', 'tiles_overlay', 'tiles_icon', 'tabs', 'picked', 'newest', 'sale', 'popular', 'banner', 'frame', 'inquiry', 'features', 'portfolio', 'branches',
            'news', 'promos', 'quote', 'text', 'image', 'gallery', 'video', 'cols2', 'cols3', 'html',
        ];

        return array_combine($keys, array_map(fn (string $key): array => [$key], $keys));
    }

    public function test_the_card_provider_lists_every_card_of_the_page_editor(): void
    {
        $this->admin->assignRole('super-admin');

        $offered = array_keys(SectionLibrary::available(SectionEditor::Page, PageLayout::DEFAULT->value));

        $this->assertEqualsCanonicalizing(array_keys(self::pageCards()), $offered);
    }

    #[DataProvider('pageCards')]
    public function test_a_card_adds_its_block_with_defaults_and_saves(string $key): void
    {
        $this->admin->assignRole('super-admin');
        $card = SectionLibrary::all()[$key];
        $record = $this->pageWith([]);

        $page = $this->openPage($record);
        $this->add($page, $key);

        $items = $page->get('data.content');
        $this->assertCount(1, $items);
        $uuid = array_key_first($items);
        $this->assertSame($card->type, $items[$uuid]['type']);

        foreach ($this->requiredFields($key) as $field => $value) {
            $page->set("data.content.{$uuid}.data.{$field}", $value);
        }

        $page->call('save')->assertHasNoFormErrors();

        $saved = $record->fresh()->content;
        $this->assertSame([$card->type], array_column($saved, 'type'));
        $data = $saved[0]['data'];

        foreach (['content_type', 'mode', 'heading', 'columns', 'layout'] as $field) {
            if (isset($card->state[$field])) {
                $this->assertEquals($card->state[$field], $data[$field], "{$key}: {$field}");
            }
        }

        foreach (['sort', 'only_promo', 'limit'] as $field) {
            if (isset($card->state['query'])) {
                $this->assertEquals($card->state['query'][$field], $data['query'][$field], "{$key}: query.{$field}");
            }
        }

        // The block's own defaults are applied under the card's values.
        match ($card->type) {
            'content_grid' => $this->assertNotEmpty($data['columns']),
            'cta' => $this->assertSame('primary', $data['style']),
            'image' => $this->assertNotEmpty($data['size']),
            'gallery' => $this->assertNotEmpty($data['columns']),
            'feature_list' => $this->assertNotEmpty($data['layout']),
            'category_tiles' => $this->assertSame('all', $data['source']),
            'product_tabs' => $this->assertSame('manual', $data['sort']),
            'inquiry_form' => $this->assertSame(['Zapytaj o sprzęt', true], [$data['heading'], $data['show_contact']]),
            default => null,
        };

        // Open and save again without edits: the stored content does not change.
        $this->openPage($record->fresh())->call('save')->assertHasNoFormErrors();
        $this->assertSame($saved, $record->fresh()->content);
    }

    /** @return array<string, mixed> */
    private function requiredFields(string $key): array
    {
        $rich = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Treść']]]]];
        $slug = 'element-'.$key;
        $published = ['organization_id' => $this->tenant->id, 'title' => 'Element', 'slug' => $slug, 'published_at' => now()->subDay()];

        return match ($key) {
            'hero' => ['title' => 'Hasło', 'cta_buttons' => []],
            'picked' => ['content_items' => [$this->rentalService()->id]],
            'news' => ['content_items' => [Post::create($published)->id]],
            'portfolio' => ['content_items' => [PortfolioItem::create($published)->id]],
            'promos' => ['content_items' => [Promotion::factory()->create(['organization_id' => $this->tenant->id, 'active' => true])->id]],
            'branches' => ['content_items' => [Location::factory()->create(['organization_id' => $this->tenant->id])->id]],
            'banner' => ['heading' => 'Nagłówek', 'cta_buttons' => []],
            'frame' => ['heading' => 'Nagłówek'],
            'features' => ['features' => [['icon' => 'check-circle', 'title' => 'Atut', 'description' => 'Opis']]],
            'quote' => ['quote' => 'Zdanie'],
            'text' => ['content' => $rich],
            'image' => ['image' => ['a' => 'pages/images/a.jpg']],
            'gallery' => ['images' => ['a' => 'pages/galleries/a.jpg']],
            'video' => ['url' => 'https://www.youtube.com/watch?v=abcdefghijk'],
            'cols2' => ['left_column' => $rich, 'right_column' => $rich],
            'cols3' => ['column_1' => $rich, 'column_2' => $rich, 'column_3' => $rich],
            'html' => ['html' => '<p>Kod</p>'],
            default => [],
        };
    }

    public function test_the_product_page_list_card_adds_and_saves_on_a_time_slot_product(): void
    {
        $service = Service::factory()->create(['organization_id' => $this->tenant->id]);
        $page = Livewire::test(EditService::class, ['record' => $service->getRouteKey()]);

        $this->add($page, 'included');

        $this->assertSame(['service_features'], array_column(array_values($page->get('data.content')), 'type'));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame(['service_features'], array_column($service->fresh()->content, 'type'));
    }

    // ---------------------------------------------------------------------------------------------
    // Where the section goes
    // ---------------------------------------------------------------------------------------------

    public function test_add_appends_and_insert_below_puts_it_right_after_that_section(): void
    {
        $page = $this->openPage($this->pageWith($this->twoSections()));
        [$first] = array_keys($page->get('data.content'));

        $this->add($page, 'frame');
        $this->assertSame(['quote', 'video', 'cta'], $this->types($page));

        $this->insert($page, $first, 'text');
        $this->assertSame(['quote', 'text_block', 'video', 'cta'], $this->types($page));
    }

    public function test_the_added_section_is_announced_to_the_browser(): void
    {
        $page = $this->openPage($this->pageWith([]));

        $this->add($page, 'quote');

        $uuid = array_key_first($page->get('data.content'));
        $page->assertDispatched('section-added', item: $uuid)
            ->assertNotified('Dodano sekcję „Cytat”.');
    }

    public function test_the_library_opens_with_the_offered_cards_and_says_where_the_section_lands(): void
    {
        $page = $this->openPage($this->pageWith($this->twoSections()));
        [$first] = array_keys($page->get('data.content'));

        $page->mountAction(TestAction::make(SectionBuilder::ADD_ACTION)->schemaComponent('content'));
        $action = $page->instance()->getMountedAction();
        $html = $action->getModalContent()->render();

        $this->assertSame('Pojawi się na końcu strony.', $action->getModalDescription());

        foreach (['Szukaj sekcji', 'Najczęściej wypożyczane', 'Gdy nowo dodany sprzęt ma pokazywać się sam.', 'data-card="gallery"'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }

        $this->assertStringNotContainsString('data-card="html"', $html);
        $this->assertStringNotContainsString('data-card="included"', $html);

        $page = $this->openPage($this->pageWith($this->twoSections(), ['slug' => 'druga']));
        [$first] = array_keys($page->get('data.content'));
        $page->mountAction(TestAction::make(SectionBuilder::INSERT_ACTION)->schemaComponent('content')->arguments(['item' => $first]));

        $this->assertSame('Pojawi się pod „Cytat — Pierwsze zdanie”.', $page->instance()->getMountedAction()->getModalDescription());
    }

    /** @return array<string, array{mixed}> */
    public static function forgedPresets(): array
    {
        return ['unknown key' => ['nope'], 'array' => [['quote']], 'number' => [1], 'missing' => [null]];
    }

    #[DataProvider('forgedPresets')]
    public function test_a_forged_card_key_changes_nothing(mixed $preset): void
    {
        $page = $this->openPage($this->pageWith($this->twoSections()));
        $before = $page->get('data.content');

        $this->add($page, $preset);

        $this->assertSame($before, $page->get('data.content'));
        $page->assertHasNoErrors()->assertNotDispatched('section-added');
    }

    public function test_a_forged_item_changes_nothing(): void
    {
        $page = $this->openPage($this->pageWith($this->twoSections()));
        $before = $page->get('data.content');

        $this->insert($page, (string) Str::uuid(), 'text');
        $this->assertSame($before, $page->get('data.content'), 'unknown uuid');

        $this->insert($page, ['a'], 'text');
        $this->assertSame($before, $page->get('data.content'), 'not a string');

        $page->callAction(TestAction::make(SectionBuilder::INSERT_ACTION)->schemaComponent('content')->arguments(['preset' => 'text']));
        $this->assertSame($before, $page->get('data.content'), 'insert without an item must not append');

        $page->callAction(TestAction::make('clone')->schemaComponent('content')->arguments(['item' => 'nope']));
        $this->assertSame($before, $page->get('data.content'), 'duplicate of an unknown item');
    }

    // ---------------------------------------------------------------------------------------------
    // The list
    // ---------------------------------------------------------------------------------------------

    public function test_duplicate_puts_the_same_section_right_under_the_original(): void
    {
        $record = $this->pageWith($this->twoSections());
        $page = $this->openPage($record);
        [$first] = array_keys($page->get('data.content'));

        $page->callAction(TestAction::make('clone')->schemaComponent('content')->arguments(['item' => $first]));
        $page->assertNotified($this->duplicated('Kopia jest pod oryginałem.'));
        $page->call('save')->assertHasNoFormErrors();

        $content = $record->fresh()->content;
        $this->assertSame(['quote', 'quote', 'video'], array_column($content, 'type'));
        $this->assertSame($content[0], $content[1]);
    }

    public function test_delete_asks_first_and_names_the_section(): void
    {
        $page = $this->openPage($this->pageWith($this->twoSections()));
        [$first] = array_keys($page->get('data.content'));

        $page->mountAction(TestAction::make('delete')->schemaComponent('content')->arguments(['item' => $first]));
        $action = $page->instance()->getMountedAction();

        $this->assertTrue($action->isConfirmationRequired());
        $this->assertSame('Usunąć sekcję?', $action->getModalHeading());
        $this->assertSame('„Cytat — Pierwsze zdanie” zniknie ze strony po zapisaniu.', $action->getModalDescription());
        $this->assertSame('Usuń sekcję', $action->getModalSubmitActionLabel());

        $submit = $action->getModalSubmitAction();
        $this->assertNotSame($action, $submit);
        $this->assertSame('danger', $submit->getColor());
        $this->assertSame('Zostaw', $action->getModalCancelActionLabel());
        $this->assertCount(2, $page->get('data.content'), 'nothing is removed before the confirmation');
    }

    public function test_the_header_buttons_have_visible_labels_and_name_their_section(): void
    {
        $html = $this->openPage($this->pageWith($this->twoSections()))->html();

        foreach (['Dodaj niżej', 'Duplikuj', 'Usuń'] as $label) {
            $this->assertStringContainsString('aria-label="'.$label.': Cytat — Pierwsze zdanie"', $html);
        }

        $this->assertStringContainsString('Rozwiń', $html);
        $this->assertStringContainsString('Zwiń', $html);
        $this->assertStringContainsString('2 sekcje, w kolejności jak na stronie', $html);
        $this->assertStringContainsString('<img class="sb-thumb" alt="" src="data:image/svg+xml;base64,', $html);
    }

    public function test_an_empty_list_says_what_to_do(): void
    {
        $html = $this->openPage($this->pageWith([]))->html();

        $this->assertStringContainsString('Nie ma tu jeszcze żadnej sekcji.', $html);
        $this->assertStringContainsString('Dodaj sekcję', $html);
    }

    public function test_a_stored_section_is_named_after_the_card_it_matches(): void
    {
        $grid = fn (array $data): array => ['type' => 'content_grid', 'data' => $data + ['heading' => 'N', 'columns' => '3']];

        foreach ([
            'Wybrane produkty' => ['content_type' => 'services'],
            'Nowości' => ['content_type' => 'services', 'mode' => 'query', 'query' => ['sort' => 'newest', 'limit' => 8]],
            'Produkty w promocji' => ['content_type' => 'services', 'mode' => 'query', 'query' => ['only_promo' => true]],
            'Najczęściej wypożyczane' => ['content_type' => 'services', 'mode' => 'query', 'query' => ['sort' => 'popular']],
            'Aktualności' => ['content_type' => 'posts'],
            'Oddziały' => ['content_type' => 'locations'],
        ] as $name => $data) {
            $this->assertSame($name, SectionLibrary::matching('content_grid', $grid($data)['data'])?->label);
        }

        $this->assertNull(SectionLibrary::matching('content_grid', []));
        $this->assertNull(SectionLibrary::matching('content_grid', ['content_type' => 'services', 'mode' => 'query', 'query' => ['sort' => 'price_asc']]));
    }

    public function test_badges_say_only_what_the_section_itself_shows(): void
    {
        $html = $this->openPage($this->pageWith([
            ['type' => 'content_grid', 'data' => ['content_type' => 'services', 'mode' => 'query', 'columns' => '4', 'query' => ['sort' => 'newest', 'limit' => 8]]],
            ['type' => 'content_grid', 'data' => ['content_type' => 'posts', 'columns' => '3']],
            ['type' => 'gallery', 'data' => ['images' => []]],
        ]))->html();

        $this->assertStringContainsString('Do 8 produktów', $html);
        $this->assertStringContainsString('Wybierz elementy</span>', $html);
    }

    public function test_a_section_the_product_page_does_not_print_is_marked(): void
    {
        $page = $this->openEditService($this->rentalService(['content' => $this->twoSections()]));

        $this->assertSame(2, substr_count($page->html(), 'sb-chip--warn">Nie pokaże się na tej stronie'));
    }

    // ---------------------------------------------------------------------------------------------
    // Gating: cards only, never the stored block
    // ---------------------------------------------------------------------------------------------

    public function test_the_home_layout_offers_every_section_of_a_page(): void
    {
        $this->assertSame(
            array_keys(SectionLibrary::available(SectionEditor::Page, PageLayout::DEFAULT->value)),
            array_keys(SectionLibrary::available(SectionEditor::Page, PageLayout::HOME->value)),
        );

        $page = $this->openPage($this->pageWith([], ['layout' => PageLayout::HOME]));
        $this->add($page, 'gallery');
        $this->assertSame(['gallery'], $this->types($page));
        $page->assertDontSee('Nie pokaże się na tej stronie');
    }

    public function test_a_rental_product_offers_only_what_its_page_prints(): void
    {
        $page = $this->openEditService($this->rentalService());

        foreach (['quote', 'frame', 'hero', 'gallery', 'included'] as $key) {
            $this->add($page, $key);
        }

        $this->assertSame([], $page->get('data.content'));

        $this->add($page, 'image');
        $this->assertSame(['image'], $this->types($page));
    }

    public function test_a_tenant_without_rentals_gets_no_product_list_by_popularity_or_modules_it_lacks(): void
    {
        $this->tenant->disableModule('rentals');
        $this->tenant->disableModule('services');

        $offered = array_keys(SectionLibrary::available(SectionEditor::Page, PageLayout::DEFAULT->value));

        $this->assertNotContains('popular', $offered);
        $this->assertNotContains('picked', $offered);
        $this->assertNotContains('newest', $offered);
        $this->assertNotContains('tiles_photo', $offered);
        $this->assertNotContains('tabs', $offered);
        $this->assertContains('news', $offered);
        $this->assertContains('text', $offered);
    }

    public function test_custom_html_is_for_the_super_admin_and_a_stored_one_survives_an_admin_save(): void
    {
        $record = $this->pageWith([['type' => 'custom_html', 'data' => ['html' => '<p>Kod</p>']]]);
        $page = $this->openPage($record);

        $this->assertArrayNotHasKey('html', SectionLibrary::available(SectionEditor::Page, PageLayout::DEFAULT->value));

        $this->add($page, 'html');
        $this->assertCount(1, $page->get('data.content'), 'the forged key is refused');

        $this->add($page, 'quote');
        $uuid = array_key_last($page->get('data.content'));
        $page->set("data.content.{$uuid}.data.quote", 'Zdanie')->call('save')->assertHasNoFormErrors();

        $this->assertSame(['custom_html', 'quote'], array_column($record->fresh()->content, 'type'));
        $this->assertSame('<p>Kod</p>', $record->fresh()->content[0]['data']['html']);
    }

    // ---------------------------------------------------------------------------------------------
    // All five editors
    // ---------------------------------------------------------------------------------------------

    public function test_every_editor_uses_the_section_list_and_can_add_a_section(): void
    {
        $published = ['organization_id' => $this->tenant->id, 'title' => 'Wpis', 'slug' => 'wpis', 'published_at' => now()->subDay()];

        $editors = [
            'page' => [EditPage::class, $this->pageWith([]), SectionEditor::Page],
            'post' => [EditPost::class, Post::create($published), SectionEditor::Post],
            'promotion' => [EditPromotion::class, Promotion::factory()->create(['organization_id' => $this->tenant->id]), SectionEditor::Promotion],
            'portfolio' => [EditPortfolioItem::class, PortfolioItem::create($published), SectionEditor::Portfolio],
            'product' => [EditService::class, $this->rentalService(), SectionEditor::Product],
        ];

        foreach ($editors as $name => [$screen, $record, $editor]) {
            $page = Livewire::test($screen, ['record' => $record->getRouteKey()]);

            /** @var SectionBuilder $builder */
            $builder = $page->instance()->getSchema('form')->getFlatFields(withHidden: true)['content'];

            $this->assertInstanceOf(SectionBuilder::class, $builder, $name);
            $this->assertSame($editor, $builder->getEditor(), $name);
            $this->assertTrue($builder->isCollapsed(), $name);
            $this->assertTrue($builder->isCloneable(), $name);
            $this->assertTrue($builder->isReorderableWithButtons(), $name);
            $this->assertTrue($builder->isReorderableWithDragAndDrop(), $name);

            $this->add($page, 'text');
            $this->assertSame(['text_block'], $this->types($page), $name);

            // A post has a required body of its own; these records are made without one.
            if ($screen === EditPost::class) {
                $page->set('data.body', $this->richText('Treść wpisu'));
            }

            $page->set('data.content.'.array_key_first($page->get('data.content')).'.data.content', $this->richText('Zapisane'))
                ->call('save')
                ->assertHasNoFormErrors();

            $saved = $record->fresh()->content;
            $this->assertSame(['text_block'], array_column($saved, 'type'), $name);
            $this->assertSame('<p>Zapisane</p>', $saved[0]['data']['content'], $name);
        }
    }

    public function test_a_section_added_below_on_a_product_survives_the_per_tab_save(): void
    {
        $service = $this->rentalService(['content' => [['type' => 'text_block', 'data' => ['content' => '<p>Opis</p>']]]]);
        $page = $this->openEditService($service);
        [$first] = array_keys($page->get('data.content'));

        $this->insert($page, $first, 'newest');
        $page->call('saveTab', 'tresc::data::tab')->assertHasNoFormErrors();

        $content = $service->fresh()->content;
        $this->assertSame(['text_block', 'content_grid'], array_column($content, 'type'));
        $this->assertSame('newest', $content[1]['data']['query']['sort']);
        $this->assertSame('Nowości', $content[1]['data']['heading']);
    }

    // ---------------------------------------------------------------------------------------------
    // "Podgląd strony"
    // ---------------------------------------------------------------------------------------------

    public function test_the_page_preview_opens_the_saved_public_address_in_a_new_tab(): void
    {
        $record = $this->pageWith([], ['published_at' => now()->subDay()]);

        $this->openPage($record)
            ->assertActionHasLabel('preview', 'Podgląd strony')
            ->assertActionHasUrl('preview', $record->url)
            ->assertActionShouldOpenUrlInNewTab('preview');
    }

    public function test_the_preview_of_a_page_that_is_not_public_explains_why(): void
    {
        $record = $this->pageWith([], ['published_at' => null]);

        $page = $this->openPage($record);

        $this->assertNull($page->instance()->getAction('preview')->getUrl());
        $page->callAction('preview')->assertNotified('Strona nie jest jeszcze publiczna');
    }

    // ---------------------------------------------------------------------------------------------
    // Duplicating a section whose upload is not saved yet
    // ---------------------------------------------------------------------------------------------

    public function test_a_copy_of_a_section_with_an_unsaved_photo_saves_its_own_file(): void
    {
        $record = $this->pageWith([]);
        $page = $this->openPage($record);
        $this->add($page, 'image');
        $uuid = array_key_first($page->get('data.content'));
        $this->upload($page, $uuid, 'image', UploadedFile::fake()->image('a.jpg'));

        $page->callAction(TestAction::make('clone')->schemaComponent('content')->arguments(['item' => $uuid]));
        $page->assertNotified($this->duplicated('Kopia jest pod oryginałem. Jej zdjęcia zobaczysz po zapisaniu.'));
        $page->call('save')->assertHasNoFormErrors();

        $paths = array_column(array_column($record->fresh()->content, 'data'), 'image');
        $this->assertCount(2, array_unique(array_filter($paths)), 'both sections kept a picture of their own');

        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_a_copy_of_a_gallery_with_unsaved_photos_saves_all_of_them(): void
    {
        $record = $this->pageWith([]);
        $page = $this->openPage($record);
        $this->add($page, 'gallery');
        $uuid = array_key_first($page->get('data.content'));
        $this->upload($page, $uuid, 'images', UploadedFile::fake()->image('a.jpg'));
        $this->upload($page, $uuid, 'images', UploadedFile::fake()->image('b.jpg'));

        $page->callAction(TestAction::make('clone')->schemaComponent('content')->arguments(['item' => $uuid]));
        $page->call('save')->assertHasNoFormErrors();

        $galleries = array_column(array_column($record->fresh()->content, 'data'), 'images');
        $this->assertCount(2, $galleries);

        $paths = array_merge(...array_map(array_values(...), $galleries));
        $this->assertCount(4, array_unique(array_filter($paths)));

        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
    }

    /** @return array<string, array{string, array<string, mixed>, string}> every single-file field of a section */
    public static function singleFileFields(): array
    {
        return [
            'image' => ['image', ['size' => 'large'], 'image'],
            'hero background' => ['hero', ['title' => 'Baner', 'background_type' => 'image', 'cta_buttons' => []], 'background_image'],
            'feature list image' => ['feature_list', ['heading' => 'Atuty', 'layout' => 'split', 'columns' => '3', 'features' => [['icon' => 'check-circle', 'title' => 'Serwis', 'description' => 'Na miejscu']]], 'image'],
            'section background' => ['quote', ['quote' => 'Polecam', 'background_type' => 'image'], 'background_image'],
        ];
    }

    /** @param  array<string, mixed>  $data */
    #[DataProvider('singleFileFields')]
    public function test_a_photo_picked_for_the_copy_replaces_the_one_it_does_not_show(string $type, array $data, string $field): void
    {
        $record = $this->pageWith([['type' => $type, 'data' => $data]]);
        $page = $this->openPage($record);
        $uuid = array_key_first($page->get('data.content'));
        $this->upload($page, $uuid, $field, UploadedFile::fake()->image('old.jpg', 10, 10));
        $page->callAction(TestAction::make('clone')->schemaComponent('content')->arguments(['item' => $uuid]));
        $copy = array_keys($page->get('data.content'))[1];

        $this->upload($page, $copy, $field, UploadedFile::fake()->image('new.jpg', 30, 30));
        $page->call('save')->assertHasNoFormErrors();

        $widths = array_map(
            fn (array $block): int => getimagesize(Storage::disk('public')->path($block['data'][$field]))[0],
            $record->fresh()->content,
        );
        $this->assertSame([10, 30], $widths);
    }

    public function test_the_header_of_a_picture_section_never_shows_the_stored_file_name(): void
    {
        $header = fn (array $data, string $type = 'image'): string => BuilderBlockSummary::plain($type, 'Zdjęcie', $data);

        $this->assertSame('Zdjęcie', $header(['image' => 'pages/images/oQ8NpvT1Ej.png']));
        $this->assertSame('Zdjęcie — Nasz plac', $header(['image' => 'pages/images/oQ8NpvT1Ej.png', 'caption' => 'Nasz plac']));
        $this->assertSame('Zdjęcie — Brama', $header(['image' => ['x' => 'pages/images/oQ8NpvT1Ej.png'], 'alt' => 'Brama']));

        foreach ([
            'gallery' => ['images' => ['pages/galleries/oQ8NpvT1Ej.png']],
            'hero' => ['background_image' => 'pages/hero/oQ8NpvT1Ej.png'],
            'feature_list' => ['image' => 'pages/features/oQ8NpvT1Ej.png'],
            'content_grid' => ['background_image' => 'pages/grid/oQ8NpvT1Ej.png'],
        ] as $type => $data) {
            $this->assertStringNotContainsString('oQ8NpvT1Ej', $header($data, $type), $type);
        }

        $page = $this->openPage($this->pageWith([['type' => 'image', 'data' => ['image' => 'pages/images/oQ8NpvT1Ej.png']]]));
        $this->assertStringNotContainsString('— oQ8NpvT1Ej', $page->html());
    }

    public function test_duplicating_stores_nothing_before_the_form_is_saved(): void
    {
        $files = Storage::disk('public')->allFiles('pages');
        $page = $this->openPage($this->pageWith([]));
        $this->add($page, 'image');
        $uuid = array_key_first($page->get('data.content'));
        $this->upload($page, $uuid, 'image', UploadedFile::fake()->image('a.jpg'));

        $page->callAction(TestAction::make('clone')->schemaComponent('content')->arguments(['item' => $uuid]));

        // Leaving the page now keeps the public folder as it was: only Livewire's temporary files exist.
        $this->assertSame($files, Storage::disk('public')->allFiles('pages'));
    }

    public function test_a_copied_file_that_is_not_allowed_is_refused_at_save_like_the_original(): void
    {
        $files = Storage::disk('public')->allFiles('pages');
        $record = $this->pageWith([]);
        $page = $this->openPage($record);
        $this->add($page, 'image');
        $uuid = array_key_first($page->get('data.content'));
        $this->upload($page, $uuid, 'image', UploadedFile::fake()->create('umowa.pdf', 10, 'application/pdf'));

        $page->callAction(TestAction::make('clone')->schemaComponent('content')->arguments(['item' => $uuid]));
        $page->call('save');

        $errors = $page->errors()->keys();

        foreach (array_keys($page->get('data.content')) as $key) {
            $this->assertNotEmpty(array_filter($errors, fn (string $error): bool => str_starts_with($error, "data.content.{$key}.data.image")), 'each section is refused');
        }

        $this->assertEmpty($record->fresh()->content, 'nothing was saved');
        $this->assertSame($files, Storage::disk('public')->allFiles('pages'));
    }

    // ---------------------------------------------------------------------------------------------
    // A section this user does not see (custom HTML for a tenant admin)
    // ---------------------------------------------------------------------------------------------

    /** @return array<string, array{int}> */
    public static function hiddenPositions(): array
    {
        return ['first' => [0], 'middle' => [1], 'last' => [2]];
    }

    #[DataProvider('hiddenPositions')]
    public function test_moving_and_deleting_visible_sections_leave_a_hidden_one_in_its_place(int $position): void
    {
        $expected = fn (string ...$visible): array => array_values([
            ...array_slice($visible, 0, $position), 'H', ...array_slice($visible, $position),
        ]);

        $changes = [
            'up' => ['moveUp', fn (string $a, string $b): array => ['item' => $b], $expected('B', 'A')],
            'down' => ['moveDown', fn (string $a, string $b): array => ['item' => $a], $expected('B', 'A')],
            'drag' => ['reorder', fn (string $a, string $b): array => ['items' => [$b, $a]], $expected('B', 'A')],
            'delete' => ['delete', fn (string $a, string $b): array => ['item' => $a], $position === 2 ? ['B', 'H'] : ['H', 'B']],
        ];

        foreach ($changes as $name => [$action, $arguments, $order]) {
            $record = $this->pageWithHidden($position, "strona-{$name}");
            $page = $this->openPage($record);
            [$a, $b] = $this->visibleKeys($page);

            $page->callAction(TestAction::make($action)->schemaComponent('content')->arguments($arguments($a, $b)));
            $page->call('save')->assertHasNoFormErrors();

            $this->assertSame($order, $this->marks($record), "{$name}, hidden section at {$position}");
        }
    }

    #[DataProvider('hiddenPositions')]
    public function test_the_list_actions_refuse_the_uuid_of_a_hidden_section(int $position): void
    {
        $page = $this->openPage($this->pageWithHidden($position));
        $before = $page->get('data.content');
        $hidden = array_keys($before)[$position];
        $this->assertSame('custom_html', $before[$hidden]['type']);
        [$a, $b] = $this->visibleKeys($page);

        foreach ([
            ['moveUp', ['item' => $hidden]],
            ['moveDown', ['item' => $hidden]],
            ['delete', ['item' => $hidden]],
            ['clone', ['item' => $hidden]],
            ['reorder', ['items' => [$hidden, $b, $a]]],
            ['reorder', ['items' => [$b, $hidden]]],
            ['reorder', ['items' => [$b]]],
            ['reorder', ['items' => [$b, $b]]],
            ['reorder', ['items' => 'nope']],
        ] as [$action, $arguments]) {
            $page->callAction(TestAction::make($action)->schemaComponent('content')->arguments($arguments));

            $this->assertSame($before, $page->get('data.content'), $action.' '.json_encode($arguments));
        }
    }

    public function test_the_count_line_counts_hidden_sections_and_never_calls_such_a_page_empty(): void
    {
        $hidden = ['type' => 'custom_html', 'data' => ['html' => '<p>Kod</p>']];
        $html = fn (array $content, string $slug): string => $this->openPage($this->pageWith($content, ['slug' => $slug]))->html();

        $only = $html([$hidden], 'a');
        $this->assertStringContainsString('Na stronie jest 1 sekcja, którą zmienia tylko administrator platformy.', $only);
        $this->assertStringNotContainsString('Nie ma tu jeszcze żadnej sekcji', $only);

        foreach ([
            1 => 'Na stronie jest też 1 sekcja, którą',
            2 => 'Na stronie są też 2 sekcje, które',
            5 => 'Na stronie jest też 5 sekcji, które',
        ] as $count => $note) {
            $this->assertStringContainsString(
                "2 sekcje, w kolejności jak na stronie. {$note} zmienia tylko administrator platformy.",
                $html([...$this->twoSections(), ...array_fill(0, $count, $hidden)], "b{$count}"),
            );
        }

        $this->admin->assignRole('super-admin');
        $this->assertStringContainsString('3 sekcje, w kolejności jak na stronie</p>', $html([...$this->twoSections(), $hidden], 'c'));
    }

    public function test_the_product_heading_and_the_count_line_agree_about_a_hidden_section(): void
    {
        $page = $this->openEditService($this->rentalService(['content' => [
            ['type' => 'text_block', 'data' => ['content' => '<p>Opis</p>']],
            ['type' => 'custom_html', 'data' => ['html' => '<p>Kod</p>']],
        ]]));

        $page->assertSee('Dodatkowe sekcje (2)')
            ->assertSee('1 sekcja, w kolejności jak na stronie. Na stronie jest też 1 sekcja, którą zmienia tylko administrator platformy.');
    }

    // ---------------------------------------------------------------------------------------------
    // Which sections a failed save is about
    // ---------------------------------------------------------------------------------------------

    public function test_a_failed_save_marks_the_sections_with_wrong_fields(): void
    {
        $page = $this->openPage($this->pageWith([
            ['type' => 'quote', 'data' => ['quote' => '']],
            ['type' => 'quote', 'data' => ['quote' => 'Dobre']],
            ['type' => 'video', 'data' => ['url' => '']],
        ]));
        $this->assertSame(0, substr_count($page->html(), 'sb-chip--error'));

        $page->call('save');

        $html = $page->html();
        $this->assertSame(2, substr_count($html, 'sb-chip--error">Uzupełnij pola'));
    }

    public function test_every_editor_marks_the_section_with_a_wrong_field(): void
    {
        $published = ['organization_id' => $this->tenant->id, 'title' => 'Wpis', 'slug' => 'wpis', 'published_at' => now()->subDay()];

        foreach ([
            'page' => [EditPage::class, $this->pageWith([]), 'save', []],
            'post' => [EditPost::class, Post::create($published), 'save', []],
            'promotion' => [EditPromotion::class, Promotion::factory()->create(['organization_id' => $this->tenant->id]), 'save', []],
            'portfolio' => [EditPortfolioItem::class, PortfolioItem::create($published), 'save', []],
            'product' => [EditService::class, $this->rentalService(), 'save', []],
            'product, per tab' => [EditService::class, $this->rentalService(['slug' => 'druga', 'name' => 'Druga']), 'saveTab', ['tresc::data::tab']],
        ] as $name => [$screen, $record, $method, $parameters]) {
            $page = Livewire::test($screen, ['record' => $record->getRouteKey()]);
            $this->add($page, 'text');

            $page->call($method, ...$parameters);

            $this->assertStringContainsString('sb-chip--error">Uzupełnij pola', $page->html(), $name);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // "Wybierz elementy"
    // ---------------------------------------------------------------------------------------------

    public function test_the_pick_reminder_follows_the_picked_items_in_the_browser(): void
    {
        $page = $this->openPage($this->pageWith([['type' => 'content_grid', 'data' => ['content_type' => 'services', 'columns' => '3']]]));
        $uuid = array_key_first($page->get('data.content'));
        $watched = "\$wire.\$get('data.content.{$uuid}.data.content_items')";

        $html = $page->html();
        $this->assertStringContainsString($watched, $html);
        $this->assertStringContainsString('>Wybierz elementy</span>', $html);

        $page->set("data.content.{$uuid}.data.content_items", [$this->rentalService()->id]);

        $html = $page->html();
        $this->assertStringContainsString($watched, $html, 'the chip stays, so it can come back');
        $this->assertStringContainsString('style="display: none"></span>', $html);
        $this->assertStringNotContainsString('>Wybierz elementy</span>', $html);
    }

    // ---------------------------------------------------------------------------------------------
    // Content stored before this change
    // ---------------------------------------------------------------------------------------------

    public function test_old_content_keeps_every_value_it_had_after_open_and_save(): void
    {
        $product = $this->rentalService()->id;
        // Written by hand as older versions stored it: none of the keys added since.
        $content = [
            ['type' => 'hero', 'data' => ['title' => 'Wypożycz sprzęt', 'subtitle' => 'Od ręki', 'background_type' => 'gradient', 'cta_buttons' => [['text' => 'Zobacz', 'url' => '/wypozyczalnia', 'style' => 'primary']]]],
            ['type' => 'content_grid', 'data' => ['content_type' => 'services', 'content_items' => [$product], 'columns' => '3', 'heading' => 'Polecane']],
            ['type' => 'feature_list', 'data' => ['heading' => 'Dlaczego my', 'layout' => 'grid', 'columns' => '3', 'features' => [['icon' => 'check-circle', 'title' => 'Serwis', 'description' => 'Na miejscu']]]],
            ['type' => 'text_block', 'data' => ['content' => '<p>Akapit <strong>pierwszy</strong>.</p>']],
            ['type' => 'image', 'data' => ['image' => 'pages/images/a.jpg', 'alt' => 'Plac', 'caption' => 'Nasz plac', 'size' => 'large']],
            ['type' => 'gallery', 'data' => ['images' => ['pages/galleries/a.jpg'], 'columns' => '2']],
            ['type' => 'video', 'data' => ['url' => 'https://www.youtube.com/watch?v=abcdefghijk', 'caption' => 'Film']],
            ['type' => 'quote', 'data' => ['quote' => 'Polecam', 'author' => 'Jan']],
            ['type' => 'cta', 'data' => ['heading' => 'Pytanie?', 'description' => 'Zadzwoń', 'button_text' => 'Kontakt', 'button_url' => '/kontakt', 'style' => 'accent']],
            ['type' => 'two_columns', 'data' => ['left_column' => '<p>Lewa</p>', 'right_column' => '<p>Prawa</p>']],
            ['type' => 'three_columns', 'data' => ['column_1' => '<p>Raz</p>', 'column_2' => '<p>Dwa</p>', 'column_3' => '<p>Trzy</p>']],
            ['type' => 'cta_banner', 'data' => ['heading' => 'Rezerwuj', 'subheading' => 'Online', 'cta_buttons' => [['text' => 'Dalej', 'url' => '/x', 'style' => 'secondary']]]],
            ['type' => 'custom_html', 'data' => ['html' => '<p>Kod</p>']],
        ];
        $record = $this->pageWith($content);

        $this->openPage($record)->call('save')->assertHasNoFormErrors();

        $saved = $record->fresh()->content;
        $this->assertSame(array_column($content, 'type'), array_column($saved, 'type'));
        $this->assertKeepsEveryValue($content, $saved, 'content');
    }

    // ---------------------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------------------

    private function duplicated(string $body): Notification
    {
        return Notification::make()->title('Zduplikowano')->body($body)->success();
    }

    /** @return array<string, mixed> */
    private function richText(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    private function upload(Testable $page, string $uuid, string $field, UploadedFile $file): void
    {
        $page->set("data.content.{$uuid}.data.{$field}.".Str::uuid(), $file);
    }

    private function pageWithHidden(int $position, string $slug = 'strona'): Page
    {
        $content = [
            ['type' => 'quote', 'data' => ['quote' => 'A']],
            ['type' => 'quote', 'data' => ['quote' => 'B']],
        ];
        array_splice($content, $position, 0, [['type' => 'custom_html', 'data' => ['html' => '<p>H</p>']]]);

        return $this->pageWith($content, ['slug' => $slug]);
    }

    /** @return array<int, string> */
    private function visibleKeys(Testable $page): array
    {
        return array_keys(array_filter($page->get('data.content'), fn (array $item): bool => $item['type'] !== 'custom_html'));
    }

    /** @return array<int, string> the saved order: the quote texts, "H" for the custom HTML section */
    private function marks(Page $record): array
    {
        return array_map(
            fn (array $block): string => $block['type'] === 'custom_html' ? 'H' : $block['data']['quote'],
            $record->fresh()->content,
        );
    }

    /**
     * Every value of the old data is still there and equal; keys added by the save are fine. A repeater or
     * gallery may be keyed differently, so lists are compared by position.
     */
    private function assertKeepsEveryValue(mixed $old, mixed $saved, string $path): void
    {
        if (! is_array($old)) {
            // A Select with numeric options (columns) saves the number, not the string it was stored as.
            $this->assertSame($old, is_string($old) && is_int($saved) ? (string) $saved : $saved, $path);

            return;
        }

        $this->assertIsArray($saved, $path);

        if (array_is_list($old)) {
            $saved = array_values($saved);
            $this->assertCount(count($old), $saved, $path);
        }

        foreach ($old as $key => $value) {
            $this->assertArrayHasKey($key, $saved, "{$path}.{$key}");
            $this->assertKeepsEveryValue($value, $saved[$key], "{$path}.{$key}");
        }
    }

    /** @param  array<int, array<string, mixed>>  $content */
    private function pageWith(array $content, array $attributes = []): Page
    {
        return Page::create($attributes + [
            'organization_id' => $this->tenant->id,
            'title' => 'Strona',
            'slug' => 'strona',
            'layout' => PageLayout::DEFAULT,
            'content' => $content,
        ]);
    }

    /** @return array<int, array{type: string, data: array<string, mixed>}> */
    private function twoSections(): array
    {
        return [
            ['type' => 'quote', 'data' => ['quote' => 'Pierwsze zdanie']],
            ['type' => 'video', 'data' => ['url' => 'https://www.youtube.com/watch?v=abcdefghijk']],
        ];
    }

    private function openPage(Page $record): Testable
    {
        return Livewire::test(EditPage::class, ['record' => $record->getRouteKey()]);
    }

    private function openEditService(Service $service): Testable
    {
        return Livewire::test(EditService::class, ['record' => $service->getRouteKey()]);
    }

    private function add(Testable $page, mixed $preset): void
    {
        $page->callAction(TestAction::make(SectionBuilder::ADD_ACTION)->schemaComponent('content')->arguments(['preset' => $preset]));
    }

    private function insert(Testable $page, mixed $item, string $preset): void
    {
        $page->callAction(TestAction::make(SectionBuilder::INSERT_ACTION)->schemaComponent('content')->arguments(['item' => $item, 'preset' => $preset]));
    }

    /** @return array<int, string> */
    private function types(Testable $page): array
    {
        return array_column(array_values($page->get('data.content')), 'type');
    }
}
