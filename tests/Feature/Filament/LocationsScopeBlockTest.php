<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** "Które oddziały" of a content grid showing branches. */
class LocationsScopeBlockTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Location $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);
        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);

        $this->branch = Location::factory()->create(['organization_id' => $this->org->id]);
    }

    /** @param array<string, mixed> $data */
    private function pageWith(array $data): Page
    {
        return Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Oddziały',
            'slug' => 'oddzialy',
            'layout' => PageLayout::DEFAULT,
            'content' => [['type' => 'content_grid', 'data' => $data + ['columns' => '3']]],
        ]);
    }

    /** @return array{Testable, string} the editor and the key of its only section */
    private function open(Page $page): array
    {
        $editor = Livewire::test(EditPage::class, ['record' => $page->getKey()]);

        return [$editor, (string) array_key_first($editor->get('data.content'))];
    }

    /** @return array<string, mixed> */
    private function saved(Page $page): array
    {
        return $page->fresh()->content[0]['data'];
    }

    public function test_a_block_saved_before_the_field_existed_opens_as_hand_picked_and_keeps_its_branches(): void
    {
        $page = $this->pageWith(['content_type' => 'locations', 'content_items' => [$this->branch->id]]);
        [$editor, $key] = $this->open($page);

        $editor->assertSet("data.content.{$key}.data.locations_scope", 'manual')
            ->assertFormFieldVisible("content.{$key}.data.content_items")
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('manual', $this->saved($page)['locations_scope']);
        $this->assertSame([$this->branch->id], $this->saved($page)['content_items']);
    }

    public function test_an_unknown_stored_value_opens_as_hand_picked(): void
    {
        foreach (['everything', ['all']] as $index => $value) {
            $page = $this->pageWith(['content_type' => 'locations', 'content_items' => [$this->branch->id], 'locations_scope' => $value]);
            [$editor, $key] = $this->open($page);

            $editor->assertSet("data.content.{$key}.data.locations_scope", 'manual')->call('save')->assertHasNoFormErrors();
            $this->assertSame('manual', $this->saved($page)['locations_scope']);

            $page->delete();
        }
    }

    public function test_choosing_branches_shows_all_active_ones_without_picking(): void
    {
        $page = $this->pageWith(['content_type' => 'posts', 'content_items' => []]);
        [$editor, $key] = $this->open($page);

        $editor->set("data.content.{$key}.data.content_type", 'locations')
            ->assertSet("data.content.{$key}.data.locations_scope", 'all')
            ->assertFormFieldHidden("content.{$key}.data.content_items")
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('all', $this->saved($page)['locations_scope']);
    }

    public function test_hand_picked_branches_are_still_required(): void
    {
        $page = $this->pageWith(['content_type' => 'locations', 'content_items' => [], 'locations_scope' => 'all']);
        [$editor, $key] = $this->open($page);

        $editor->set("data.content.{$key}.data.locations_scope", 'manual')
            ->call('save')
            ->assertHasFormErrors(["content.{$key}.data.content_items"]);
    }

    public function test_only_a_branch_grid_has_the_field(): void
    {
        $page = $this->pageWith(['content_type' => 'locations', 'locations_scope' => 'all']);
        [$editor, $key] = $this->open($page);

        $editor->assertFormFieldVisible("content.{$key}.data.locations_scope")
            ->set("data.content.{$key}.data.content_type", 'posts')
            ->assertFormFieldHidden("content.{$key}.data.locations_scope")
            ->assertFormFieldVisible("content.{$key}.data.content_items");
    }

    public function test_the_header_names_all_branches_and_asks_for_nothing(): void
    {
        [$editor] = $this->open($this->pageWith(['content_type' => 'locations', 'locations_scope' => 'all']));
        $html = $editor->html();

        $this->assertStringContainsString('Wszystkie aktywne oddziały', $html);
        $this->assertStringNotContainsString('Wybierz elementy', $html);
    }

    public function test_the_header_of_a_hand_picked_grid_still_asks_for_branches(): void
    {
        [$editor] = $this->open($this->pageWith(['content_type' => 'locations']));
        $html = $editor->html();

        $this->assertStringContainsString('>Wybierz elementy</span>', $html);
        $this->assertStringNotContainsString('Wszystkie aktywne oddziały', $html);
    }
}
