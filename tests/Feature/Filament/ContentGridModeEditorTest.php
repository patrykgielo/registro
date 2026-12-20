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
use Tests\TestCase;

/**
 * The block editor's manual / automatic switch (offer phase 1, step 1.6). The regression that
 * matters most: a block saved BEFORE the switch existed has no `mode` key and must still open and save.
 */
class ContentGridModeEditorTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->organizations()->attach($this->org->id, ['role' => 'admin']);
    }

    /**
     * @param  array<string, mixed>  $blockData
     */
    private function pageWithBlock(array $blockData, ?Organization $org = null): Page
    {
        $org ??= $this->org;

        return Page::create([
            'organization_id' => $org->id,
            'title' => 'Oferta',
            'slug' => 'oferta',
            'layout' => PageLayout::DEFAULT,
            'content' => [['type' => 'content_grid', 'data' => $blockData + ['content_type' => 'services', 'columns' => '3']]],
        ]);
    }

    private function open(Page $page, ?Organization $org = null): Testable
    {
        session(['tenant_id' => ($org ?? $this->org)->id]);
        $this->actingAs($this->admin);

        return Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    }

    private function path(Testable $component, string $suffix = ''): string
    {
        foreach ($component->get('data.content') as $uuid => $block) {
            if ($block['type'] === 'content_grid') {
                return "data.content.{$uuid}.data".($suffix === '' ? '' : ".{$suffix}");
            }
        }

        $this->fail('no content_grid block in the form state');
    }

    /**
     * @return array<string, mixed>
     */
    private function savedBlock(Page $page): array
    {
        return $page->fresh()->content[0]['data'];
    }

    public function test_a_block_saved_before_the_switch_existed_opens_as_manual_and_saves(): void
    {
        $product = Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'rental_category_id' => null]);
        $page = $this->pageWithBlock(['content_items' => [$product->id]]);
        $this->assertArrayNotHasKey('mode', $page->content[0]['data']);

        $component = $this->open($page);

        $this->assertSame('manual', $component->get($this->path($component, 'mode')));

        $component->call('save')->assertHasNoErrors();

        $saved = $this->savedBlock($page);
        $this->assertSame('manual', $saved['mode']);
        $this->assertEquals([$product->id], $saved['content_items']);
        $this->assertArrayNotHasKey('query', $saved, 'the hidden criteria group is not written for a manual block');
    }

    public function test_a_manual_block_still_requires_picks(): void
    {
        $page = $this->pageWithBlock(['content_items' => []]);
        $component = $this->open($page);

        $component->call('save')->assertHasErrors([$this->path($component, 'content_items')]);
    }

    public function test_switching_to_automatic_saves_without_picks_and_writes_the_query_shape(): void
    {
        $product = Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'rental_category_id' => null]);
        $page = $this->pageWithBlock(['content_items' => [$product->id]]);
        $component = $this->open($page);

        $component
            ->set($this->path($component, 'mode'), 'query')
            ->set($this->path($component, 'query.only_new'), true)
            ->set($this->path($component, 'query.sort'), 'newest')
            ->set($this->path($component, 'query.limit'), 8)
            ->call('save')
            ->assertHasNoErrors();

        $saved = $this->savedBlock($page);
        $this->assertSame('query', $saved['mode']);
        $this->assertArrayNotHasKey('content_items', $saved, 'a hidden field is not written - the old picks leave the saved block');
        $this->assertArrayNotHasKey('categories_pruned', $saved['query']);
        $this->assertTrue($saved['query']['only_new']);
        $this->assertSame('newest', $saved['query']['sort']);
        $this->assertEquals(8, $saved['query']['limit']);
    }

    public function test_switching_back_to_manual_requires_picks_again(): void
    {
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['limit' => 6]]);
        $component = $this->open($page);

        $component->set($this->path($component, 'mode'), 'manual')
            ->call('save')
            ->assertHasErrors([$this->path($component, 'content_items')]);
    }

    public function test_the_picks_survive_a_round_trip_to_automatic_and_back_within_one_session(): void
    {
        $product = Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'rental_category_id' => null]);
        $page = $this->pageWithBlock(['content_items' => [$product->id]]);
        $component = $this->open($page);

        $component->set($this->path($component, 'mode'), 'query')
            ->set($this->path($component, 'mode'), 'manual')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals([$product->id], $this->savedBlock($page)['content_items']);
    }

    public function test_changing_the_content_type_resets_to_manual_and_clears_the_picks(): void
    {
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['limit' => 6]]);
        $component = $this->open($page);

        $component->set($this->path($component, 'content_type'), 'posts');

        $this->assertSame('manual', $component->get($this->path($component, 'mode')));
        $this->assertSame([], $component->get($this->path($component, 'content_items')));
    }

    public function test_the_automatic_mode_is_offered_for_products_only(): void
    {
        $page = $this->pageWithBlock(['content_type' => 'posts', 'content_items' => []]);
        $component = $this->open($page);
        $path = $this->path($component, 'mode');

        $this->assertStringNotContainsString($path, $component->html());

        $component->set($this->path($component, 'content_type'), 'services');
        $this->assertStringContainsString($path, $component->html());
    }

    public function test_a_category_deleted_after_the_block_was_saved_does_not_block_saving_the_page(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $gone = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['category_ids' => [$category->id, $gone->id], 'limit' => 6]]);
        $gone->delete();

        $component = $this->open($page);

        $this->assertEquals([$category->id], $component->get($this->path($component, 'query.category_ids')));
        $this->assertSame(1, $component->get($this->path($component, 'query.categories_pruned')));

        $component->call('save')->assertHasNoErrors();

        $saved = $this->savedBlock($page);
        $this->assertEquals([$category->id], $saved['query']['category_ids']);
        $this->assertArrayNotHasKey('categories_pruned', $saved['query'], 'the pruning marker is editor-only state');
    }

    public function test_an_inactive_category_stays_selectable_and_saves(): void
    {
        $inactive = RentalCategory::factory()->inactive()->create(['organization_id' => $this->org->id, 'name' => 'Wygaszona']);
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['category_ids' => [$inactive->id], 'limit' => 6]]);
        $component = $this->open($page);

        $component->call('save')->assertHasNoErrors();

        $this->assertEquals([$inactive->id], $this->savedBlock($page)['query']['category_ids']);
    }

    public function test_another_tenants_category_is_pruned_not_kept(): void
    {
        $foreign = RentalCategory::factory()->create(['organization_id' => Organization::factory()->create()->id]);
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['category_ids' => [$foreign->id], 'limit' => 6]]);
        $component = $this->open($page);

        $this->assertSame([], $component->get($this->path($component, 'query.category_ids')));
        $component->call('save')->assertHasNoErrors();
        $this->assertSame([], $this->savedBlock($page)['query']['category_ids']);
    }

    public function test_the_category_field_is_hidden_for_a_tenant_without_rentals(): void
    {
        $slotOrg = Organization::factory()->autoDetailing()->create();
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['limit' => 6]], $slotOrg);
        $component = $this->open($page, $slotOrg);

        $this->assertStringNotContainsString($this->path($component, 'query.category_ids'), $component->html());
        $this->assertStringContainsString($this->path($component, 'query.price_min'), $component->html());
    }

    public function test_the_category_field_is_visible_for_a_rental_tenant(): void
    {
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['limit' => 6]]);
        $component = $this->open($page);

        $this->assertStringContainsString($this->path($component, 'query.category_ids'), $component->html());
    }

    public function test_price_from_greater_than_price_to_is_an_error_on_the_field(): void
    {
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['limit' => 6]]);
        $component = $this->open($page);

        $component->set($this->path($component, 'query.price_min'), 200)
            ->set($this->path($component, 'query.price_max'), 100)
            ->call('save')
            ->assertHasErrors([$this->path($component, 'query.price_min')]);

        $component->set($this->path($component, 'query.price_max'), 300)
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_the_limit_must_be_between_one_and_twenty_four(): void
    {
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['limit' => 6]]);
        $component = $this->open($page);
        $limit = $this->path($component, 'query.limit');

        $component->set($limit, 0)->call('save')->assertHasErrors([$limit]);
        $component->set($limit, 25)->call('save')->assertHasErrors([$limit]);
        $component->set($limit, 24)->call('save')->assertHasNoErrors();
        $component->set($limit, 1)->call('save')->assertHasNoErrors();
    }

    public function test_the_see_all_link_must_be_a_safe_target(): void
    {
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['limit' => 6]]);
        $component = $this->open($page);
        $url = $this->path($component, 'query.see_all_url');

        $component->set($url, 'javascript:alert(1)')->call('save')->assertHasErrors([$url]);
        $component->set($url, '/wypozyczalnia')->call('save')->assertHasNoErrors();

        $this->assertSame('/wypozyczalnia', $this->savedBlock($page)['query']['see_all_url']);
    }

    public function test_a_stored_query_with_foreign_types_still_opens(): void
    {
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => 'nonsense']);

        $component = $this->open($page);

        $component->assertOk();
    }

    public function test_switching_an_existing_manual_block_to_automatic_fills_the_defaults_and_saves(): void
    {
        $product = Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'rental_category_id' => null]);
        $page = $this->pageWithBlock(['content_items' => [$product->id]]);
        $component = $this->open($page);

        $component->set($this->path($component, 'mode'), 'query');

        $this->assertEquals(6, $component->get($this->path($component, 'query.limit')), 'the field shows what the panel promises');
        $this->assertSame('manual', $component->get($this->path($component, 'query.sort')));

        $component->call('save')->assertHasNoErrors();

        $query = $this->savedBlock($page)['query'];
        $this->assertEquals(6, $query['limit']);
        $this->assertSame('manual', $query['sort']);
        $this->assertFalse($query['only_new']);
        $this->assertFalse($query['only_promo']);
    }

    public function test_switching_to_automatic_keeps_values_already_present(): void
    {
        $page = $this->pageWithBlock(['mode' => 'manual', 'content_items' => [], 'query' => ['limit' => 12, 'sort' => 'newest']]);
        $component = $this->open($page);

        $component->set($this->path($component, 'mode'), 'query');

        $this->assertEquals(12, $component->get($this->path($component, 'query.limit')));
        $this->assertSame('newest', $component->get($this->path($component, 'query.sort')));
    }

    public function test_a_query_block_stored_with_missing_keys_opens_with_defaults_and_saves(): void
    {
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['only_new' => true]]);
        $component = $this->open($page);

        $this->assertEquals(6, $component->get($this->path($component, 'query.limit')));

        $component->call('save')->assertHasNoErrors();

        $query = $this->savedBlock($page)['query'];
        $this->assertTrue($query['only_new']);
        $this->assertEquals(6, $query['limit']);
    }

    public function test_the_price_range_error_shows_on_both_fields_and_clears_from_both(): void
    {
        $page = $this->pageWithBlock(['mode' => 'query', 'query' => ['limit' => 6]]);
        $component = $this->open($page);
        $min = $this->path($component, 'query.price_min');
        $max = $this->path($component, 'query.price_max');

        $component->set($min, 200)->set($max, 100)
            ->call('save')
            ->assertHasErrors([$min, $max]);

        $component->set($max, 300)->call('save')->assertHasNoErrors();
    }

    public function test_manual_blocks_cost_no_diagnostics_and_at_most_one_category_lookup(): void
    {
        RentalCategory::factory()->count(3)->create(['organization_id' => $this->org->id]);
        $block = fn () => ['type' => 'content_grid', 'data' => ['content_type' => 'services', 'columns' => '3', 'content_items' => []]];
        $page = Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Trzy bloki',
            'slug' => 'trzy-bloki',
            'layout' => PageLayout::DEFAULT,
            'content' => [$block(), $block(), $block()],
        ]);

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->open($page);
        $sql = array_column(\Illuminate\Support\Facades\DB::getQueryLog(), 'query');
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertSame([], array_values(array_filter($sql, fn ($q) => str_contains($q, 'new_cnt') || str_contains($q, 'promotion_service'))), 'no diagnostics for a manual block');
        $this->assertLessThanOrEqual(1, count(array_filter($sql, fn ($q) => str_contains($q, 'rental_categories'))));
    }

    public function test_three_automatic_blocks_share_one_category_lookup(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $block = fn () => ['type' => 'content_grid', 'data' => ['content_type' => 'services', 'mode' => 'query', 'columns' => '3', 'query' => ['limit' => 6, 'category_ids' => [$category->id]]]];
        $page = Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Trzy automatyczne',
            'slug' => 'trzy-automatyczne',
            'layout' => PageLayout::DEFAULT,
            'content' => [$block(), $block(), $block()],
        ]);

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->open($page);
        $sql = array_column(\Illuminate\Support\Facades\DB::getQueryLog(), 'query');
        \Illuminate\Support\Facades\DB::disableQueryLog();

        // One options lookup (memoised) + one per diagnostics block for the hints - never one per field hook.
        $lookups = count(array_filter($sql, fn ($q) => str_contains($q, 'rental_categories') && str_contains($q, 'order by')));
        $this->assertSame(1, $lookups, 'the category option list is read once per request');
    }
}
