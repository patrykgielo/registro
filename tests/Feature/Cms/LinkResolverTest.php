<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\PageLayout;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\Setting;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkResolver;
use App\Support\Cms\LinkStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Offer phase 2, step 2.1: a stored pointer is resolved to a fresh relative path at render time, an
 * unreachable target gives `null` (render nothing), another tenant's object is inert.
 */
class LinkResolverTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Organization $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->itemRental()->create();
        $this->other = Organization::factory()->itemRental()->create();
    }

    private function resolver(): LinkResolver
    {
        // One resolver instance memoises per request; tests that change data in between need a clean one.
        $this->app->forgetScopedInstances();

        return $this->app->make(LinkResolver::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function page(Organization $org, string $slug, array $attributes = []): Page
    {
        return Page::withoutGlobalScope('organization')->create($attributes + [
            'organization_id' => $org->id,
            'title' => 'Strona '.$slug,
            'slug' => $slug,
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
        ]);
    }

    private function category(Organization $org, string $slug, bool $active = true): RentalCategory
    {
        return RentalCategory::factory()->create([
            'organization_id' => $org->id,
            'name' => 'Kategoria '.$slug,
            'slug' => $slug,
            'is_active' => $active,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(Organization $org, string $slug, array $attributes = []): Service
    {
        return Service::factory()->itemRental()->create([
            'organization_id' => $org->id,
            'rental_category_id' => null,
            'name' => 'Produkt '.$slug,
            'slug' => $slug,
        ] + $attributes);
    }

    private function href(LinkRef $ref, ?Organization $org = null): ?string
    {
        return $this->resolver()->hrefFor('/zapisany', $ref->toArray(), $org ?? $this->org);
    }

    public function test_every_type_resolves_to_a_relative_path_without_host(): void
    {
        $page = $this->page($this->org, 'o-nas');
        $category = $this->category($this->org, 'wiertarki');
        $product = $this->product($this->org, 'wiertarka-x');
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id, 'slug' => 'wiosna']);

        $this->assertSame('/o-nas', $this->href(new LinkRef('page', $page->id)));
        $this->assertSame('/wypozyczalnia/wiertarki', $this->href(new LinkRef('rental_category', $category->id)));
        $this->assertSame('/wypozyczalnia/produkt/wiertarka-x', $this->href(new LinkRef('product', $product->id)));
        $this->assertSame('/promocje/wiosna', $this->href(new LinkRef('promotion', $promotion->id)));
        $this->assertSame('/wypozyczalnia', $this->href(LinkRef::catalogue('rentals')));
        $this->assertSame('/uslugi', $this->href(LinkRef::catalogue('services')));
    }

    public function test_the_homepage_resolves_to_the_site_root(): void
    {
        $home = $this->page($this->org, 'strona-glowna');
        Setting::withoutGlobalScope('organization')->create([
            'organization_id' => $this->org->id, 'group' => 'cms', 'key' => 'homepage_page_id', 'value' => [$home->id],
        ]);

        $this->assertSame('/', $this->href(new LinkRef('page', $home->id)));
    }

    public function test_a_slug_change_changes_the_path_without_touching_the_stored_block(): void
    {
        $category = $this->category($this->org, 'wiertarki');
        $ref = new LinkRef('rental_category', $category->id);
        $this->assertSame('/wypozyczalnia/wiertarki', $this->href($ref));

        $category->update(['slug' => 'wiertarki-i-mlotowiertarki']);

        $this->assertSame('/wypozyczalnia/wiertarki-i-mlotowiertarki', $this->href($ref));
    }

    public function test_unreachable_targets_resolve_to_null_with_a_reason(): void
    {
        $draft = $this->page($this->org, 'szkic', ['published_at' => null]);
        $future = $this->page($this->org, 'przyszla', ['published_at' => now()->addWeek()]);
        $inactiveCategory = $this->category($this->org, 'nieaktywna', false);
        $inactiveProduct = $this->product($this->org, 'nieaktywny', ['is_active' => false]);
        $expired = Promotion::factory()->expired()->create(['organization_id' => $this->org->id, 'slug' => 'po-terminie']);
        $off = Promotion::factory()->inactive()->create(['organization_id' => $this->org->id, 'slug' => 'wylaczona']);

        foreach ([
            new LinkRef('page', $draft->id),
            new LinkRef('page', $future->id),
            new LinkRef('rental_category', $inactiveCategory->id),
            new LinkRef('product', $inactiveProduct->id),
            new LinkRef('promotion', $expired->id),
            new LinkRef('promotion', $off->id),
        ] as $ref) {
            $this->assertNull($this->href($ref), $ref->key());

            $resolution = $this->resolver()->resolve($ref, $this->org);
            $this->assertSame(LinkStatus::Hidden, $resolution->status, $ref->key());
            $this->assertNotNull($resolution->path, 'the cache path is still known for a hidden target');
            $this->assertNotEmpty($resolution->reason);
        }
    }

    public function test_deleted_targets_are_missing(): void
    {
        $page = $this->page($this->org, 'znika');
        $ref = new LinkRef('page', $page->id);
        $this->assertSame('/znika', $this->href($ref));

        $page->delete();

        $this->assertNull($this->href($ref));
        $this->assertSame(LinkStatus::Missing, $this->resolver()->resolve($ref, $this->org)->status);
    }

    public function test_the_catalogue_follows_the_tenants_type_and_stock(): void
    {
        $services = Organization::factory()->create(['booking_type' => 'time_slot']);

        $this->assertNull($this->href(LinkRef::catalogue('rentals'), $services), 'a tenant without rentals has no rental catalogue');
        $this->assertNull($this->href(LinkRef::catalogue('services'), $services), 'no visible service yet');

        $this->assertSame('/wypozyczalnia', $this->href(LinkRef::catalogue('rentals'), $this->org));
    }

    public function test_another_tenants_objects_are_inert(): void
    {
        $foreignPage = $this->page($this->other, 'cudza');
        $foreignCategory = $this->category($this->other, 'cudza-kategoria');
        $foreignProduct = $this->product($this->other, 'cudzy-produkt');
        $foreignPromotion = Promotion::factory()->active()->create(['organization_id' => $this->other->id]);

        foreach ([
            new LinkRef('page', $foreignPage->id),
            new LinkRef('rental_category', $foreignCategory->id),
            new LinkRef('product', $foreignProduct->id),
            new LinkRef('promotion', $foreignPromotion->id),
        ] as $ref) {
            $this->assertNull($this->href($ref), $ref->key());
            $this->assertSame(LinkStatus::Missing, $this->resolver()->resolve($ref, $this->org)->status);
        }
    }

    public function test_the_tenant_filter_does_not_depend_on_the_global_scope(): void
    {
        $foreignPage = $this->page($this->other, 'cudza');
        $ownPage = $this->page($this->org, 'wlasna');

        // The queue / artisan situation: the model's tenant scope does nothing at all.
        $original = $this->app['env'];
        $this->app->instance('env', 'production');

        try {
            $this->assertNull($this->href(new LinkRef('page', $foreignPage->id)));
            $this->assertSame('/wlasna', $this->href(new LinkRef('page', $ownPage->id)));
        } finally {
            $this->app->instance('env', $original);
        }
    }

    public function test_without_a_pointer_the_stored_text_behaves_as_before(): void
    {
        $resolver = $this->resolver();

        $this->assertSame('/wypozyczalnia', $resolver->hrefFor('/wypozyczalnia', null));
        $this->assertSame('https://example.com/a', $resolver->hrefFor('https://example.com/a', null));
        $this->assertSame('#', $resolver->hrefFor('javascript:alert(1)', null));
        $this->assertSame('#', $resolver->hrefFor(null, null));
        $this->assertSame('#', $resolver->hrefFor('', null));
    }

    public function test_a_malformed_or_unknown_pointer_falls_back_to_the_stored_text(): void
    {
        $resolver = $this->resolver();

        foreach (['page:1', ['type' => 'page', 'id' => 'x'], ['type' => 'page'], 7] as $garbage) {
            $this->assertSame('/zapisany', $resolver->hrefFor('/zapisany', $garbage), var_export($garbage, true));
        }

        // Written by other code: not verified as unreachable, only unrecognised.
        $this->assertSame('/zapisany', $resolver->hrefFor('/zapisany', ['type' => 'location', 'id' => 4]));
        $this->assertSame('#', $resolver->hrefFor('javascript:alert(1)', ['type' => 'location', 'id' => 4]));
    }

    public function test_a_valid_pointer_wins_over_a_hostile_stored_text(): void
    {
        $page = $this->page($this->org, 'o-nas');

        $this->assertSame('/o-nas', $this->resolver()->hrefFor('javascript:alert(1)', ['type' => 'page', 'id' => $page->id], $this->org));
    }

    public function test_the_href_helper_reads_the_pointer_next_to_the_field(): void
    {
        $page = $this->page($this->org, 'o-nas');

        $button = ['text' => 'X', 'url' => '/stare', 'url_ref' => ['type' => 'page', 'id' => $page->id]];

        $this->assertSame('/o-nas', $this->resolver()->href($button, 'url', $this->org));
        $this->assertSame('/stare', $this->resolver()->href(['url' => '/stare'], 'url', $this->org));
    }

    public function test_a_pointer_without_a_tenant_renders_nothing(): void
    {
        $page = $this->page($this->org, 'o-nas');

        $this->assertNull($this->resolver()->hrefFor('/o-nas', ['type' => 'page', 'id' => $page->id]));
    }

    public function test_the_number_of_queries_depends_on_the_types_not_on_the_number_of_links(): void
    {
        $pages = collect(range(1, 10))->map(fn (int $i) => $this->page($this->org, "strona-{$i}"));
        $categories = collect(range(1, 5))->map(fn (int $i) => $this->category($this->org, "kat-{$i}"));

        $blocks = [
            ['type' => 'hero', 'data' => ['cta_buttons' => $pages->take(6)->map(fn ($p) => ['text' => 'x', 'url' => '/x', 'url_ref' => ['type' => 'page', 'id' => $p->id]])->all()]],
            ['type' => 'cta_banner', 'data' => ['cta_buttons' => $pages->slice(6)->map(fn ($p) => ['text' => 'x', 'url' => '/x', 'url_ref' => ['type' => 'page', 'id' => $p->id]])->values()->all()]],
            ['type' => 'content_grid', 'data' => ['query' => ['see_all_url' => '/x', 'see_all_url_ref' => ['type' => 'rental_category', 'id' => $categories[0]->id]]]],
            ['type' => 'cta', 'data' => ['button_url' => '/x', 'button_url_ref' => ['type' => 'rental_category', 'id' => $categories[1]->id]]],
        ];

        $resolver = $this->resolver();

        DB::enableQueryLog();
        $resolver->warmBlocks($blocks, $this->org);
        $warm = count(DB::getQueryLog());

        foreach ($pages as $page) {
            $this->assertSame('/'.$page->slug, $resolver->hrefFor('/x', ['type' => 'page', 'id' => $page->id], $this->org));
        }

        $this->assertSame('/wypozyczalnia/kat-1', $resolver->hrefFor('/x', ['type' => 'rental_category', 'id' => $categories[0]->id], $this->org));
        DB::disableQueryLog();

        // pages: the homepage setting + the pages; categories: one query. Reading afterwards costs none.
        $this->assertLessThanOrEqual(4, $warm);
        $this->assertCount($warm, DB::getQueryLog(), 'reading warmed pointers must not query again');
    }

    public function test_a_page_with_thousands_of_pointers_costs_a_bounded_number_of_queries(): void
    {
        $own = $this->page($this->org, 'wlasna');
        $buttons = [['text' => 'x', 'url' => '/x', 'url_ref' => ['type' => 'page', 'id' => $own->id]]];
        for ($id = 100000; $id < 105000; $id++) {
            $buttons[] = ['text' => 'x', 'url' => '/x', 'url_ref' => ['type' => 'product', 'id' => $id]];
            $buttons[] = ['text' => 'x', 'url' => '/x', 'url_ref' => ['type' => 'page', 'id' => $id]];
        }
        $blocks = [['type' => 'hero', 'data' => ['cta_buttons' => $buttons]]];
        $resolver = $this->resolver();

        DB::enableQueryLog();
        $resolver->warmBlocks($blocks, $this->org);
        foreach ($buttons as $button) {
            $resolver->hrefFor('/x', $button['url_ref'], $this->org);
        }
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // 200 distinct pointers at most, 100 ids per query, at most two queries per product chunk.
        $this->assertLessThanOrEqual(10, $queries, 'thousands of pointers must not mean thousands of queries');
        $this->assertSame('/wlasna', $resolver->hrefFor('/x', $button0 = $buttons[0]['url_ref'], $this->org));
        $this->assertNotNull($button0);
    }

    public function test_the_resolver_is_scoped_and_does_not_leak_between_requests(): void
    {
        $page = $this->page($this->org, 'o-nas');
        $ref = ['type' => 'page', 'id' => $page->id];

        $first = $this->resolver();
        $this->assertSame('/o-nas', $first->hrefFor('/x', $ref, $this->org));

        $page->update(['published_at' => null]);

        $this->assertSame('/o-nas', $first->hrefFor('/x', $ref, $this->org), 'same request: memoised');

        $this->app->forgetScopedInstances();
        $this->assertNull($this->app->make(LinkResolver::class)->hrefFor('/x', $ref, $this->org), 'next request: fresh');
    }
}
