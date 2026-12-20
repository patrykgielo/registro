<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\Organization;
use App\Models\Page;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Cms\Concerns\BuildsGridCatalogue;
use Tests\TestCase;

/**
 * The read-out under the criteria, rendered in the real page editor (offer phase 1, step 1.7): it
 * follows the fields without a reload, shows what is missing in the data, and never breaks the form.
 */
class ContentGridDiagnosisRenderTest extends TestCase
{
    use BuildsGridCatalogue;
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 12:00:00');
        $this->org = Organization::factory()->equipmentRental()->create();
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->organizations()->attach($this->org->id, ['role' => 'admin']);
    }

    /**
     * @param  array<string, mixed>  $blockData
     */
    private function open(array $blockData): Testable
    {
        $page = Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Oferta',
            'slug' => 'oferta',
            'layout' => PageLayout::DEFAULT,
            'content' => [['type' => 'content_grid', 'data' => $blockData + ['content_type' => 'services', 'columns' => '3']]],
        ]);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($this->admin);

        return Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    }

    private function path(Testable $component, string $suffix): string
    {
        foreach ($component->get('data.content') as $uuid => $block) {
            if ($block['type'] === 'content_grid') {
                return "data.content.{$uuid}.data.{$suffix}";
            }
        }

        $this->fail('no content_grid block');
    }

    public function test_the_panel_shows_how_many_products_match(): void
    {
        foreach (range(1, 3) as $i) {
            $this->rental($this->org);
        }

        $component = $this->open(['mode' => 'query', 'query' => ['limit' => 6]]);

        $component->assertSee('Pasuje 3 produkty — na stronie pokażemy 3');
    }

    public function test_changing_a_field_refreshes_the_panel_with_the_newest_date(): void
    {
        $this->backdate($this->rental($this->org), createdDaysAgo: 43);
        $component = $this->open(['mode' => 'query', 'query' => ['limit' => 6]]);

        $component->assertDontSee('najnowszy: 07.11.2026');

        $component->set($this->path($component, 'query.only_new'), true);

        $component->assertSee('Żaden produkt nie został dodany w ostatnich 30 dniach (najnowszy: 07.11.2026).');
        $component->assertSee('Ten blok nie wyświetli się na stronie: żaden produkt nie spełnia kryteriów.');
    }

    public function test_the_number_grows_after_a_product_is_added_without_reloading(): void
    {
        $this->rental($this->org);
        $component = $this->open(['mode' => 'query', 'query' => ['limit' => 6]]);
        $component->assertSee('Pasuje 1 produkt');

        $this->rental($this->org);
        // A real Livewire round trip is a fresh PHP request with a fresh container; the test reuses
        // one, so drop the request-scoped memo the way php-fpm would.
        $this->app->forgetScopedInstances();
        $component->set($this->path($component, 'query.limit'), 7);

        $component->assertSee('Pasuje 2 produkty');
    }

    public function test_the_missing_data_hints_for_promotions_are_shown(): void
    {
        $this->rental($this->org);
        $component = $this->open(['mode' => 'query', 'query' => ['limit' => 6, 'only_promo' => true]]);

        $component->assertSee('Nie masz jeszcze promocji');
    }

    public function test_the_funnel_is_rendered(): void
    {
        $this->rental($this->org);
        $component = $this->open(['mode' => 'query', 'query' => ['limit' => 6, 'only_featured' => true]]);

        $component->assertSee('Widoczne w sklepie');
        $component->assertSee('polecane');
    }

    public function test_there_is_no_panel_for_a_manual_block(): void
    {
        $this->rental($this->org);
        $component = $this->open(['content_items' => []]);

        $component->assertDontSee('Pasuje 1 produkt');
        $component->assertDontSee('data-testid="content-grid-diagnosis"', false);
    }

    public function test_an_empty_shop_is_explained(): void
    {
        $component = $this->open(['mode' => 'query', 'query' => ['limit' => 6]]);

        $component->assertSee('W sklepie nie ma jeszcze widocznych produktów');
    }

    public function test_a_deleted_category_is_reported_and_does_not_break_the_panel(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $gone = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $this->rental($this->org, ['rental_category_id' => $category->id]);
        $gone->delete();

        $component = $this->open(['mode' => 'query', 'query' => ['limit' => 6, 'category_ids' => [$category->id, $gone->id]]]);

        $component->assertSee('Usunięto kategorię, której już nie ma.');
        $component->assertSee('Pasuje 1 produkt');
    }

    public function test_a_corrupted_stored_query_does_not_break_the_panel(): void
    {
        $this->rental($this->org);

        $component = $this->open(['mode' => 'query', 'query' => 'nonsense']);

        $component->assertOk();
        $component->assertSee('Pasuje 1 produkt');
    }

    public function test_saving_with_an_empty_result_is_allowed(): void
    {
        $this->rental($this->org);
        $component = $this->open(['mode' => 'query', 'query' => ['limit' => 6]]);

        $component->set($this->path($component, 'query.only_featured'), true)
            ->call('save')
            ->assertHasNoErrors();

        $component->assertSee('Ten blok nie wyświetli się na stronie');
    }

    public function test_the_panel_does_not_leak_another_tenants_products(): void
    {
        $other = Organization::factory()->equipmentRental()->create();
        foreach (range(1, 4) as $i) {
            Service::factory()->itemRental()->create(['organization_id' => $other->id, 'rental_category_id' => null]);
        }
        $this->rental($this->org);

        $component = $this->open(['mode' => 'query', 'query' => ['limit' => 6]]);

        $component->assertSee('Pasuje 1 produkt');
    }
}
