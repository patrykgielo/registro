<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Resources\Pages\Pages\CreatePage;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\Organization;
use App\Models\Page;
use App\Models\User;
use Filament\Schemas\Components\Section;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The page form used to open on a 20rem empty rich-text editor with the page's real content — the blocks —
 * hidden in a collapsed section labelled "optional" underneath. On a homepage the blocks ARE the page.
 * Now: blocks come first and open; the text editor follows and folds away when the page is made of blocks.
 */
class PageFormBlocksFirstTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->org = Organization::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);
    }

    /** @return array<int, array{type: string, data: array<string, mixed>}> */
    private function blocks(): array
    {
        return [
            ['type' => 'quote', 'data' => ['quote' => 'Najlepsza wypożyczalnia w mieście', 'author' => 'Jan']],
            ['type' => 'text_block', 'data' => ['content' => '<p>Akapit <strong>pierwszy</strong>.</p>']],
        ];
    }

    private function page(array $attributes = []): Page
    {
        return Page::create($attributes + [
            'organization_id' => $this->org->id,
            'title' => 'Strona główna',
            'slug' => 'strona-glowna',
            'layout' => PageLayout::DEFAULT,
        ]);
    }

    private function edit(Page $page): Testable
    {
        return Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    }

    /** @return array<string, Section> top-level sections keyed by heading */
    private function sections(Testable $component): array
    {
        $sections = [];
        foreach ($component->instance()->getSchema('form')->getComponents(withHidden: true) as $schemaComponent) {
            if ($schemaComponent instanceof Section) {
                $sections[(string) $schemaComponent->getHeading()] = $schemaComponent;
            }
        }

        return $sections;
    }

    public function test_the_blocks_section_comes_before_the_text_section_and_the_featured_image(): void
    {
        $headings = array_keys($this->sections($this->edit($this->page(['content' => $this->blocks()]))));

        $this->assertSame(
            ['Podstawowe informacje', 'Sekcje strony', 'Tekst strony', 'Zdjęcie wyróżniające', 'SEO', 'Menu'],
            $headings,
        );
    }

    public function test_the_old_optional_blocks_section_is_gone(): void
    {
        $html = $this->edit($this->page(['content' => $this->blocks()]))->html();

        $this->assertStringNotContainsString('Zaawansowane bloki', $html);
        $this->assertStringNotContainsString('Dodatkowe bloki', $html);
        $this->assertStringNotContainsString('Dodatkowe sekcje', $html);
        $this->assertStringContainsString('Sekcje strony', $html);
    }

    public function test_a_page_made_of_blocks_opens_with_blocks_expanded_and_text_collapsed(): void
    {
        $sections = $this->sections($this->edit($this->page(['content' => $this->blocks()])));

        $this->assertFalse($sections['Sekcje strony']->isCollapsed());
        $this->assertTrue($sections['Sekcje strony']->isCollapsible());
        $this->assertTrue($sections['Tekst strony']->isCollapsed());
    }

    public function test_a_plain_text_page_opens_with_text_expanded_and_blocks_collapsed(): void
    {
        $sections = $this->sections($this->edit($this->page(['slug' => 'regulamin', 'title' => 'Regulamin', 'body' => '<p>Treść regulaminu</p>'])));

        $this->assertTrue($sections['Sekcje strony']->isCollapsed());
        $this->assertFalse($sections['Tekst strony']->isCollapsed());
    }

    public function test_a_page_with_both_keeps_both_expanded(): void
    {
        $sections = $this->sections($this->edit($this->page(['content' => $this->blocks(), 'body' => '<p>Dopisek</p>'])));

        $this->assertFalse($sections['Sekcje strony']->isCollapsed());
        $this->assertFalse($sections['Tekst strony']->isCollapsed());
    }

    public function test_an_empty_page_has_both_expanded(): void
    {
        $sections = $this->sections($this->edit($this->page()));

        $this->assertFalse($sections['Sekcje strony']->isCollapsed());
        $this->assertFalse($sections['Tekst strony']->isCollapsed());
    }

    public function test_a_new_page_has_both_sections_expanded(): void
    {
        $sections = $this->sections(Livewire::test(CreatePage::class));

        $this->assertFalse($sections['Sekcje strony']->isCollapsed());
        $this->assertFalse($sections['Tekst strony']->isCollapsed());
    }

    /**
     * The first save after hand-written data lets Filament fill the blocks' unset fields with null/false
     * (that is Filament, not the layout). What must hold: every stored value survives, and from then on
     * a save is byte-for-byte stable — moving the Builder to another section did not change its state path.
     */
    public function test_saving_without_changes_keeps_every_block_value_and_is_then_stable(): void
    {
        $page = $this->page(['content' => $this->blocks()]);

        $this->edit($page)->call('save')->assertHasNoFormErrors();
        $first = $page->fresh()->content;

        $this->assertCount(2, $first);
        $this->assertSame('quote', $first[0]['type']);
        $this->assertSame('Najlepsza wypożyczalnia w mieście', $first[0]['data']['quote']);
        $this->assertSame('Jan', $first[0]['data']['author']);
        $this->assertSame('text_block', $first[1]['type']);
        $this->assertSame('<p>Akapit <strong>pierwszy</strong>.</p>', $first[1]['data']['content']);

        $this->edit($page->fresh())->call('save')->assertHasNoFormErrors();

        $this->assertSame(json_encode($first), json_encode($page->fresh()->content));
    }

    public function test_editing_one_field_does_not_touch_the_blocks(): void
    {
        $page = $this->page(['content' => $this->blocks()]);
        $this->edit($page)->call('save')->assertHasNoFormErrors();
        $before = json_encode($page->fresh()->content);

        $this->edit($page->fresh())
            ->fillForm(['meta_title' => 'Nowy tytuł'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Nowy tytuł', $page->fresh()->meta_title);
        $this->assertSame($before, json_encode($page->fresh()->content));
    }

    public function test_the_form_state_still_lives_under_data_content(): void
    {
        $component = $this->edit($this->page(['content' => $this->blocks()]));

        $this->assertCount(2, $component->get('data.content'));
        $this->assertSame('Najlepsza wypożyczalnia w mieście', array_values($component->get('data.content'))[0]['data']['quote']);
    }
}
