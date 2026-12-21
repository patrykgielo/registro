<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkTargetSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Offer phase 2, step 2.1: what the link picker suggests. Only the current tenant's reachable targets,
 * grouped, limited, with the owner's `%` / `_` taken literally.
 */
class LinkTargetSearchTest extends TestCase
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

    private function search(string $term = '', ?Organization $org = null): array
    {
        $this->app->forgetScopedInstances();

        return $this->app->make(LinkTargetSearch::class)->search($term, $org ?? $this->org);
    }

    private function page(Organization $org, string $title, array $attributes = []): Page
    {
        return Page::withoutGlobalScope('organization')->create($attributes + [
            'organization_id' => $org->id,
            'title' => $title,
            'slug' => str($title)->slug()->toString(),
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
        ]);
    }

    private function category(Organization $org, string $name, bool $active = true): RentalCategory
    {
        return RentalCategory::factory()->create([
            'organization_id' => $org->id, 'name' => $name, 'slug' => str($name)->slug()->toString(), 'is_active' => $active,
        ]);
    }

    private function product(Organization $org, string $name, array $attributes = []): Service
    {
        return Service::factory()->itemRental()->create($attributes + [
            'organization_id' => $org->id, 'rental_category_id' => null, 'name' => $name, 'slug' => str($name)->slug()->toString(),
        ]);
    }

    public function test_results_are_grouped_by_type_with_type_id_keys(): void
    {
        $page = $this->page($this->org, 'Wypożyczalnia o nas');
        $category = $this->category($this->org, 'Wypożyczalnia narzędzi');
        $product = $this->product($this->org, 'Wypychacz');
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id, 'title' => 'Wypożycz taniej']);

        $results = $this->search('Wyp');

        $this->assertSame(['Katalog', 'Strony', 'Kategorie', 'Produkty', 'Promocje'], array_keys($results));
        $this->assertSame('Wypożyczalnia o nas', $results['Strony']["page:{$page->id}"]);
        $this->assertSame('Wypożyczalnia narzędzi', $results['Kategorie']["rental_category:{$category->id}"]);
        $this->assertSame('Wypychacz', $results['Produkty']["product:{$product->id}"]);
        $this->assertSame('Wypożycz taniej', $results['Promocje']["promotion:{$promotion->id}"]);
        $this->assertArrayHasKey('catalogue:rentals', $results['Katalog']);
    }

    public function test_only_the_current_tenants_targets_are_ever_suggested(): void
    {
        $this->page($this->other, 'Tajna strona konkurenta');
        $this->category($this->other, 'Tajna kategoria');
        $this->product($this->other, 'Tajny produkt');
        Promotion::factory()->active()->create(['organization_id' => $this->other->id, 'title' => 'Tajna promocja']);
        $this->page($this->org, 'Jawna strona');

        $results = $this->search('Tajn');
        $this->assertSame([], $results);

        $encoded = json_encode($this->search(''));
        $this->assertStringNotContainsString('Tajn', $encoded);
        $this->assertStringContainsString('Jawna strona', $encoded);
    }

    public function test_unreachable_targets_are_not_suggested(): void
    {
        $this->page($this->org, 'Szkic strony', ['published_at' => null]);
        $this->page($this->org, 'Przyszla strona', ['published_at' => now()->addWeek()]);
        $this->category($this->org, 'Nieaktywna kategoria', false);
        $this->product($this->org, 'Nieaktywny produkt', ['is_active' => false]);
        Promotion::factory()->expired()->create(['organization_id' => $this->org->id, 'title' => 'Stara promocja']);
        Promotion::factory()->inactive()->create(['organization_id' => $this->org->id, 'title' => 'Wylaczona promocja']);

        $this->assertSame([], $this->search('s'), 'nothing hidden is suggested');
    }

    public function test_each_group_is_limited(): void
    {
        foreach (range(1, 15) as $i) {
            $this->page($this->org, sprintf('Strona %02d', $i));
        }

        $this->assertCount(LinkTargetSearch::PER_GROUP, $this->search('Strona')['Strony']);
    }

    public function test_like_wildcards_typed_by_the_owner_are_literal(): void
    {
        $this->page($this->org, 'Rabat 50% na wszystko');
        $this->page($this->org, 'Zwykla strona');
        $this->page($this->org, 'Pod_kreslenie');

        $this->assertCount(1, $this->search('50%')['Strony'], '% matches only a percent sign');
        $this->assertSame(['Rabat 50% na wszystko'], array_values($this->search('%')['Strony']), 'a lone % is a percent sign, not every page');
        $this->assertCount(1, $this->search('Pod_k')['Strony']);
        $this->assertArrayNotHasKey('Strony', $this->search('Z_ykla'), '_ is not a one-character wildcard');
        $this->assertArrayNotHasKey('Strony', $this->search('!'));
    }

    public function test_on_mysql_the_search_ignores_case_and_diacritics(): void
    {
        if (\Illuminate\Support\Facades\DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('utf8mb4_unicode_ci collation: MySQL only (SQLite LIKE folds ASCII case only).');
        }

        $product = $this->product($this->org, 'Zagęszczarka płytowa');

        $this->assertArrayHasKey("product:{$product->id}", $this->search('zagesz')['Produkty']);
        $this->assertArrayHasKey("product:{$product->id}", $this->search('ZAGĘSZ')['Produkty']);
    }

    public function test_an_empty_term_returns_the_default_suggestions(): void
    {
        $this->page($this->org, 'O nas');
        $this->category($this->org, 'Wiertarki');

        $results = $this->search('');

        $this->assertArrayHasKey('Katalog', $results);
        $this->assertArrayHasKey('Strony', $results);
        $this->assertArrayHasKey('Kategorie', $results);
    }

    public function test_the_catalogue_follows_the_tenants_type(): void
    {
        $timeSlot = Organization::factory()->create(['booking_type' => 'time_slot']);
        $this->category($timeSlot, 'Kategoria cudzego typu');

        $results = $this->search('', $timeSlot);

        $this->assertArrayNotHasKey('Katalog', $results, 'no rentals, no visible services: no catalogue');
        $this->assertArrayNotHasKey('Kategorie', $results, 'categories exist only for rental tenants');
    }

    public function test_the_label_of_a_hidden_own_target_is_not_blank_and_a_foreign_one_is_anonymous(): void
    {
        $hidden = $this->category($this->org, 'Ukryta', false);
        $foreign = $this->category($this->other, 'Cudza tajna');
        $search = $this->app->make(LinkTargetSearch::class);

        $label = $search->label(new LinkRef('rental_category', $hidden->id), $this->org);
        $this->assertStringContainsString('Ukryta', $label);
        $this->assertStringContainsString('ukryta na stronie', $label);

        $this->assertSame('Cel niedostępny', $search->label(new LinkRef('rental_category', $foreign->id), $this->org));
        $this->assertSame('Cel niedostępny', $search->label(new LinkRef('page', 999999), $this->org));
        $this->assertSame('Nieznany rodzaj celu', $search->label(new LinkRef('martian', 1), $this->org));
    }
}
