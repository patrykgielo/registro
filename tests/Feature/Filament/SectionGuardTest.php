<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Resources\Pages\Pages\CreatePage;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Filament\Resources\PortfolioItems\Pages\CreatePortfolioItem;
use App\Filament\Resources\PortfolioItems\Pages\EditPortfolioItem;
use App\Filament\Resources\Posts\Pages\CreatePost;
use App\Filament\Resources\Posts\Pages\EditPost;
use App\Filament\Resources\Promotions\Pages\CreatePromotion;
use App\Filament\Resources\Promotions\Pages\EditPromotion;
use App\Filament\Resources\ServiceResource\Pages\CreateService;
use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Post;
use App\Models\Promotion;
use App\Models\Service;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use TypeError;

/**
 * SectionGuard: what the form does not process in the section list must stay as stored.
 */
class SectionGuardTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFormTestSupport;

    private const MESSAGE = 'Sekcje z kodem HTML dodaje i zmienia tylko administrator platformy.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpServiceFormTenant();
    }

    /** @return array<string, array{string}> */
    public static function editors(): array
    {
        return ['page' => ['page'], 'post' => ['post'], 'promotion' => ['promotion'], 'portfolio' => ['portfolio'], 'product' => ['product']];
    }

    // ---------------------------------------------------------------------------------------------
    // Every editor
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('editors')]
    public function test_a_tenant_admin_cannot_add_custom_html_on_edit(string $editor): void
    {
        [$screen, $record] = $this->editScreen($editor);
        $page = $this->open($screen, $record);
        $page->call('save')->assertHasNoFormErrors();
        $before = $this->rawContent($record);

        $page->set('data.content.forged', $this->html('<b>nowy</b>'))
            ->call('save')
            ->assertHasFormErrors(['content'])
            ->assertSee(self::MESSAGE);

        $this->assertSame($before, $this->rawContent($record));
    }

    #[DataProvider('editors')]
    public function test_a_tenant_admin_cannot_add_custom_html_on_create(string $editor): void
    {
        [$screen, $model, $data] = $this->createScreen($editor);
        $count = $model::withoutGlobalScopes()->count();
        $page = Livewire::test($screen)->fillForm($data);

        $page->set('data.content.forged', $this->html('<b>nowy</b>'))
            ->call('create')
            ->assertHasFormErrors(['content']);

        $this->assertSame($count, $model::withoutGlobalScopes()->count());

        // Without the forged entry the very same form is accepted.
        $page->set('data.content', [])->call('create')->assertHasNoFormErrors();
        $this->assertSame($count + 1, $model::withoutGlobalScopes()->count());
    }

    // ---------------------------------------------------------------------------------------------
    // What a tenant admin cannot do to the list
    // ---------------------------------------------------------------------------------------------

    public function test_a_stored_custom_html_section_cannot_be_changed(): void
    {
        $this->assertRefused(fn (Testable $page, array $keys) => $page->set("data.content.{$keys[1]}.data.html", '<b>zmiana</b>'));
    }

    public function test_a_stored_custom_html_section_cannot_gain_a_key(): void
    {
        $this->assertRefused(fn (Testable $page, array $keys) => $page->set("data.content.{$keys[1]}.data.background_type", 'solid'));
    }

    public function test_a_visible_section_cannot_be_retyped_into_custom_html(): void
    {
        $this->assertRefused(fn (Testable $page, array $keys) => $page->set("data.content.{$keys[0]}", $this->html('<b>x</b>')));
    }

    public function test_a_stored_custom_html_section_cannot_be_retyped_into_a_visible_one(): void
    {
        $this->assertRefused(fn (Testable $page, array $keys) => $page->set("data.content.{$keys[1]}", ['type' => 'quote', 'data' => ['quote' => 'x']]));
    }

    public function test_a_stored_custom_html_section_cannot_be_removed(): void
    {
        $this->assertRefused(function (Testable $page, array $keys): void {
            $items = $page->get('data.content');
            unset($items[$keys[1]]);

            $page->set('data.content', $items);
        });
    }

    public function test_a_stored_custom_html_section_cannot_be_copied(): void
    {
        $this->assertRefused(function (Testable $page, array $keys): void {
            $page->set('data.content.copy', $page->get("data.content.{$keys[1]}"));
        });
    }

    public function test_the_order_of_custom_html_sections_cannot_be_swapped(): void
    {
        $record = $this->pageWith([$this->html('<p>1</p>'), $this->html('<p>2</p>')]);
        $page = $this->open(EditPage::class, $record);
        $before = $this->rawContent($record);

        $page->set('data.content', array_reverse($page->get('data.content'), preserve_keys: true))
            ->call('save')
            ->assertHasFormErrors(['content']);

        $this->assertSame($before, $this->rawContent($record));
    }

    /** @return array<string, array{mixed}> */
    public static function emptiedLists(): array
    {
        return ['null' => [null], 'empty string' => [''], 'empty list' => [[]]];
    }

    #[DataProvider('emptiedLists')]
    public function test_the_stored_section_cannot_be_dropped_with_the_whole_list(mixed $value): void
    {
        $this->assertRefused(fn (Testable $page) => $page->set('data.content', $value));
    }

    public function test_a_custom_html_section_under_a_dotted_key_is_refused(): void
    {
        $record = $this->pageWith([]);

        $this->open(EditPage::class, $record)
            ->set('data.content', [
                'x.y' => $this->html('<script>a()</script>'),
                'x' => ['type' => 'quote', 'data' => ['quote' => 'q'], 'y' => $this->text('<p>ok</p>')],
            ])
            ->call('save')
            ->assertHasFormErrors(['content']);

        $this->assertSame([], $record->fresh()->content ?? []);
    }

    /**
     * The guard trusts every rendered key because Filament gives a dotted one a new key before it builds the fields.
     * If that stops, the fields are read from the nested section and the literal one, script and all, is stored.
     */
    public function test_a_text_section_under_a_dotted_key_is_processed_like_any_other(): void
    {
        $record = $this->pageWith([]);

        $this->open(EditPage::class, $record)
            ->set('data.content', [
                'x.y' => $this->text('<p>a</p><script>a()</script>'),
                'x' => ['type' => 'quote', 'data' => ['quote' => 'q'], 'y' => $this->text('<p>ok</p>')],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertStringNotContainsString('<script', $this->rawContent($record));
        $this->assertStringNotContainsString('\u003Cscript', $this->rawContent($record));
    }

    /** @return array<string, array{mixed}> */
    public static function nonArrayEntries(): array
    {
        return ['string' => ['<script>a()</script>'], 'null' => [null], 'number' => [7]];
    }

    /** Filament stops with a TypeError while it builds the fields, before any rule; what matters is the row. */
    #[DataProvider('nonArrayEntries')]
    public function test_an_entry_that_is_not_an_array_stores_nothing(mixed $entry): void
    {
        $record = $this->pageWith([$this->quote('A')]);
        $page = $this->open(EditPage::class, $record);
        $before = $this->rawContent($record);

        try {
            $page->update(
                calls: [['method' => 'save', 'params' => [], 'path' => '']],
                updates: ['data.content.forged' => $entry],
            );
        } catch (TypeError) {
            // expected
        }

        $this->assertSame($before, $this->rawContent($record));
    }

    public function test_an_unknown_type_cannot_be_added(): void
    {
        $this->assertRefused(fn (Testable $page) => $page->set('data.content.forged', ['type' => 'nope', 'data' => ['html' => '<b>x</b>']]));
    }

    public function test_an_unknown_type_cannot_be_added_on_create(): void
    {
        [$screen, $model, $data] = $this->createScreen('page');

        Livewire::test($screen)
            ->fillForm($data)
            ->set('data.content.forged', ['type' => 'nope', 'data' => []])
            ->call('create')
            ->assertHasFormErrors(['content']);

        $this->assertSame(0, $model::withoutGlobalScopes()->count());
    }

    public function test_a_stored_unknown_type_does_not_block_saving_and_cannot_be_changed(): void
    {
        $unknown = ['type' => 'retired_block', 'data' => ['html' => '<p>old</p>']];
        $record = $this->pageWith([$this->quote('A'), $unknown]);
        $page = $this->open(EditPage::class, $record);
        $keys = array_keys($page->get('data.content'));

        $page->set("data.content.{$keys[0]}.data.quote", 'B')->call('save')->assertHasNoFormErrors();
        $this->assertEquals($unknown, $record->fresh()->content[1]);

        $page->set("data.content.{$keys[1]}.data.html", '<b>x</b>')->call('save')->assertHasFormErrors(['content']);
        $this->assertEquals($unknown, $record->fresh()->content[1]);
    }

    /** The comparison is with the row as it is now, not as it was when the form was opened. */
    public function test_a_save_is_refused_when_the_hidden_section_changed_in_the_meantime(): void
    {
        $record = $this->pageWith([$this->quote('A'), $this->html('<p>old</p>')]);
        $page = $this->open(EditPage::class, $record);

        $record->update(['content' => [$this->quote('A'), $this->html('<p>new</p>')]]);

        $page->call('save')->assertHasFormErrors(['content']);
        $this->assertSame('<p>new</p>', $record->fresh()->content[1]['data']['html']);
    }

    // ---------------------------------------------------------------------------------------------
    // What keeps working
    // ---------------------------------------------------------------------------------------------

    public function test_an_honest_save_keeps_a_stored_custom_html_section_twice_in_a_row(): void
    {
        // Raw JSON: keys out of alphabetical order, a float that JSON hands back as an integer, nesting.
        $hidden = '{"data":{"html":"<p>Kod</p>","ratio":1.0,"container_wrapper":false,"nested":{"z":"","a":[1,null,"1"],"e":[]}},"type":"custom_html"}';
        $record = $this->pageWith([]);
        DB::table('pages')->where('id', $record->id)->update(['content' => '[{"type":"quote","data":{"quote":"A"}},'.$hidden.']']);
        $expected = $this->sorted(json_decode($hidden, true));

        $page = $this->open(EditPage::class, $record);
        $keys = array_keys($page->get('data.content'));

        foreach (['B', 'C'] as $quote) {
            $page->set("data.content.{$keys[0]}.data.quote", $quote)->call('save')->assertHasNoFormErrors();

            $saved = $record->fresh()->content;
            $this->assertSame($quote, $saved[0]['data']['quote']);
            $this->assertEquals($expected, $this->sorted($saved[1]));
            $this->assertSame('', $saved[1]['data']['nested']['z']);
            $this->assertSame([1, null, '1'], $saved[1]['data']['nested']['a']);
        }
    }

    /** MySQL reorders object keys and JSON does not tell 1.0 from 1: neither is a change to the section. */
    public function test_an_honest_save_passes_when_the_row_differs_only_in_key_order_and_number_type(): void
    {
        $record = $this->pageWith([]);
        $write = fn (string $hidden) => DB::table('pages')->where('id', $record->id)
            ->update(['content' => '[{"type":"quote","data":{"quote":"A"}},'.$hidden.']']);

        $write('{"type":"custom_html","data":{"html":"<p>Kod</p>","ratio":1,"scale":2.0,"nested":{"a":"x","b":{"c":1,"d":2}}}}');
        $page = $this->open(EditPage::class, $record);

        $reordered = '{"data":{"nested":{"b":{"d":2,"c":1},"a":"x"},"scale":2,"ratio":1.0,"html":"<p>Kod</p>"},"type":"custom_html"}';
        $write($reordered);

        $page->call('save')->assertHasNoFormErrors();

        $this->assertEquals($this->sorted(json_decode($reordered, true)), $this->sorted($record->fresh()->content[1]));
    }

    public function test_the_visible_sections_around_a_hidden_one_can_be_copied_moved_and_deleted(): void
    {
        $record = $this->pageWith([$this->quote('A'), $this->html('<p>H</p>'), $this->quote('B')]);
        $page = $this->open(EditPage::class, $record);
        [$a, , $b] = array_keys($page->get('data.content'));

        foreach ([['clone', ['item' => $a]], ['moveUp', ['item' => $b]], ['delete', ['item' => $a]]] as [$action, $arguments]) {
            $page->callAction(TestAction::make($action)->schemaComponent('content')->arguments($arguments));
            $page->call('save')->assertHasNoFormErrors();
        }

        $saved = $record->fresh()->content;
        $this->assertSame(['B', 'custom_html', 'A'], array_map(fn (array $block): string => $block['data']['quote'] ?? $block['type'], $saved));
        $this->assertEquals($this->html('<p>H</p>'), $saved[1]);
    }

    public function test_a_super_admin_adds_changes_and_removes_custom_html(): void
    {
        $this->admin->assignRole('super-admin');
        $record = $this->pageWith([]);
        $page = $this->open(EditPage::class, $record);

        $page->set('data.content.own', $this->html('<p>1</p>'))->call('save')->assertHasNoFormErrors();
        $this->assertSame('<p>1</p>', $record->fresh()->content[0]['data']['html']);

        $key = array_key_first($page->get('data.content'));
        $page->set("data.content.{$key}.data.html", '<p>2</p>')->call('save')->assertHasNoFormErrors();
        $this->assertSame('<p>2</p>', $record->fresh()->content[0]['data']['html']);

        $page->set('data.content', [])->call('save')->assertHasNoFormErrors();
        $this->assertEmpty($record->fresh()->content);
    }

    public function test_a_super_admin_creates_a_page_with_custom_html(): void
    {
        $this->admin->assignRole('super-admin');
        [$screen, , $data] = $this->createScreen('page');

        Livewire::test($screen)
            ->fillForm($data)
            ->set('data.content.own', $this->html('<p>1</p>'))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('<p>1</p>', Page::withoutGlobalScopes()->firstOrFail()->content[0]['data']['html']);
    }

    public function test_a_super_admin_cannot_add_an_unknown_type_either(): void
    {
        $this->admin->assignRole('super-admin');

        $this->assertRefused(fn (Testable $page) => $page->set('data.content.forged', ['type' => 'nope', 'data' => []]));
    }

    // ---------------------------------------------------------------------------------------------
    // Product: per-tab save
    // ---------------------------------------------------------------------------------------------

    public function test_the_per_tab_save_of_the_sections_refuses_a_forged_section(): void
    {
        $this->addLocation();
        $service = $this->rentalService(['content' => [$this->text('<p>Opis</p>'), $this->html('<p>H</p>')]]);
        $page = $this->open(EditService::class, $service);
        $before = $this->rawContent($service);
        $keys = array_keys($page->get('data.content'));

        $page->set("data.content.{$keys[1]}.data.html", '<b>zmiana</b>')
            ->call('saveTab', 'tresc::data::tab')
            ->assertHasErrors(['data.content'])
            ->assertSee(self::MESSAGE);
        $this->assertSame($before, $this->rawContent($service));

        $page->set("data.content.{$keys[1]}.data.html", '<p>H</p>')
            ->set('data.content.forged', $this->html('<b>nowy</b>'))
            ->call('saveTab', 'tresc::data::tab')
            ->assertHasErrors(['data.content']);
        $this->assertSame($before, $this->rawContent($service));
    }

    public function test_the_per_tab_save_keeps_a_stored_custom_html_section(): void
    {
        $this->addLocation();
        $service = $this->rentalService(['content' => [$this->text('<p>Opis</p>'), $this->html('<p>H</p>')]]);
        $page = $this->open(EditService::class, $service);

        $page->call('saveTab', 'tresc::data::tab')->assertHasNoErrors();
        $page->call('saveTab', 'tresc::data::tab')->assertHasNoErrors();

        $this->assertSame(['text_block', 'custom_html'], array_column($service->fresh()->content, 'type'));
        $this->assertEquals($this->html('<p>H</p>'), $service->fresh()->content[1]);
    }

    public function test_the_per_tab_save_of_another_tab_does_not_write_a_forged_section(): void
    {
        $this->addLocation();
        $service = $this->rentalService(['content' => [$this->text('<p>Opis</p>')]]);
        $page = $this->open(EditService::class, $service);
        $before = $this->rawContent($service);

        $page->set('data.content.forged', $this->html('<b>nowy</b>'))
            ->call('saveTab', 'seo-i-konwersja::data::tab')
            ->assertHasNoErrors();

        $this->assertSame($before, $this->rawContent($service));
    }

    // ---------------------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------------------

    /**
     * A tenant admin opens a page holding [quote, custom_html], changes the state and saves: refused, row intact.
     *
     * @param  callable(Testable, array<int, string>): mixed  $forge
     */
    private function assertRefused(callable $forge): void
    {
        $record = $this->pageWith([$this->quote('A'), $this->html('<p>H</p>')]);
        $page = $this->open(EditPage::class, $record);
        $before = $this->rawContent($record);

        $forge($page, array_keys($page->get('data.content')));

        $page->call('save')->assertHasFormErrors(['content']);
        $this->assertSame($before, $this->rawContent($record));
    }

    /** @return array{class-string, Model} */
    private function editScreen(string $editor): array
    {
        $published = ['organization_id' => $this->tenant->id, 'title' => 'Wpis', 'slug' => 'wpis', 'published_at' => now()->subDay()];

        return match ($editor) {
            'page' => [EditPage::class, $this->pageWith([$this->quote('A')])],
            'post' => [EditPost::class, Post::create($published + ['body' => '<p>Treść</p>'])],
            'promotion' => [EditPromotion::class, Promotion::factory()->create(['organization_id' => $this->tenant->id])],
            'portfolio' => [EditPortfolioItem::class, PortfolioItem::create($published)],
            'product' => [EditService::class, $this->productWithLocation()],
        };
    }

    /** @return array{class-string, class-string<Model>, array<string, mixed>} */
    private function createScreen(string $editor): array
    {
        $data = ['title' => 'Nowy wpis', 'slug' => 'nowy-wpis'];

        if ($editor === 'product') {
            $this->addLocation();
        }

        return match ($editor) {
            'page' => [CreatePage::class, Page::class, $data],
            'post' => [CreatePost::class, Post::class, $data + ['body' => '<p>Treść</p>']],
            'promotion' => [CreatePromotion::class, Promotion::class, $data + ['body' => '<p>Treść</p>']],
            'portfolio' => [CreatePortfolioItem::class, PortfolioItem::class, $data],
            'product' => [CreateService::class, Service::class, ['service_type' => 'item_rental', 'name' => 'Młot', 'slug' => 'mlot', 'price_per_day' => 5, 'quantity_total' => 1]],
        };
    }

    private function productWithLocation(): Service
    {
        $this->addLocation();

        return $this->rentalService();
    }

    /** @param  class-string  $screen */
    private function open(string $screen, Model $record): Testable
    {
        return Livewire::test($screen, ['record' => $record->getRouteKey()]);
    }

    private function rawContent(Model $record): ?string
    {
        return DB::table($record->getTable())->where('id', $record->getKey())->value('content');
    }

    /** @param  array<int, array<string, mixed>>  $content */
    private function pageWith(array $content): Page
    {
        return Page::create([
            'organization_id' => $this->tenant->id,
            'title' => 'Strona',
            'slug' => 'strona',
            'layout' => PageLayout::DEFAULT,
            'content' => $content,
        ]);
    }

    /** @return array{type: string, data: array<string, mixed>} */
    private function html(string $html): array
    {
        return ['type' => 'custom_html', 'data' => ['html' => $html]];
    }

    /** @return array{type: string, data: array<string, mixed>} */
    private function quote(string $text): array
    {
        return ['type' => 'quote', 'data' => ['quote' => $text]];
    }

    /** @return array{type: string, data: array<string, mixed>} */
    private function text(string $html): array
    {
        return ['type' => 'text_block', 'data' => ['content' => $html]];
    }

    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        ksort($value);

        return array_map($this->sorted(...), $value);
    }
}
