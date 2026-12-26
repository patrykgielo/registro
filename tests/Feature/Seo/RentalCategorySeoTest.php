<?php

declare(strict_types=1);

namespace Tests\Feature\Seo;

use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use SimpleXMLElement;
use Tests\Feature\Rental\CategoryPageTestHelpers;
use Tests\TestCase;

/** Offer phase 4A: canonical, robots, JSON-LD, title, description and sitemap date of a category page. */
class RentalCategorySeoTest extends TestCase
{
    use CategoryPageTestHelpers;
    use RefreshDatabase;

    private const URL = self::HOST.'/wypozyczalnia/narzedzia';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCategoryPage();
        Cache::flush();
    }

    /** @return array<string, array<string, mixed>> JSON-LD blocks of the page, keyed by @type */
    private function jsonLd(TestResponse $response): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $response->getContent(), $matches);

        $blocks = [];
        foreach ($matches[1] as $json) {
            $node = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $blocks[$node['@type']] = $node;
        }

        return $blocks;
    }

    private function assertHead(TestResponse $response, string $canonical, bool $noindex, string $message): void
    {
        $response->assertOk();
        $this->assertSame($canonical, $response->viewData('canonicalUrl'), $message);
        $this->assertSame($noindex ? 'noindex, follow' : null, $response->viewData('robots'), $message);

        $html = $response->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.e($canonical).'">', $html, $message);
        $this->assertSame(1, substr_count($html, 'rel="canonical"'), $message);
        $this->assertSame($noindex, str_contains($html, '<meta name="robots" content="noindex, follow">'), $message);
    }

    public function test_canonical_and_robots_for_every_kind_of_address(): void
    {
        $this->products(30);

        foreach ([
            '' => [self::URL, false],
            'page=1' => [self::URL, false],
            'page=2' => [self::URL.'?page=2', false],
            'sort=price_asc' => [self::URL, false],
            'sort=price_asc&page=2' => [self::URL, false],
            'sort=nonsense&page=2' => [self::URL.'?page=2', false],
            'q=produkt' => [self::URL, true],
            'q=produkt&page=2' => [self::URL, true],
            'available=1' => [self::URL, true],
            'available=1&sort=newest&page=2' => [self::URL, true],
            'utm_source=x' => [self::URL, false],
        ] as $query => [$canonical, $noindex]) {
            $this->assertHead($this->page($query), $canonical, $noindex, "query: {$query}");
        }
    }

    public function test_an_empty_category_is_not_indexed_and_lists_nothing_in_json_ld(): void
    {
        $response = $this->page();

        $this->assertHead($response, self::URL, true, 'empty category');
        $this->assertSame(['BreadcrumbList'], array_keys($this->jsonLd($response)));
    }

    public function test_json_ld_lists_the_products_of_the_page_with_continuous_positions(): void
    {
        $this->products(26);

        $blocks = $this->jsonLd($this->page('page=2')->assertOk());
        $list = $blocks['CollectionPage']['mainEntity']['itemListElement'];

        $this->assertSame([25, 26], array_column($list, 'position'));
        $this->assertSame(
            Service::where('name', 'like', 'Produkt 2%')->orderBy('sort_order')->get()->slice(-2)->map->publicUrl()->values()->all(),
            array_column($list, 'url')
        );
        $this->assertStringStartsWith(self::URL.'/produkt-25-', $list[0]['url']);
        $this->assertSame(self::URL.'?page=2', $blocks['CollectionPage']['url']);
        $this->assertSame('Narzedzia', $blocks['CollectionPage']['name']);
        $this->assertSame(
            [self::HOST, self::HOST.'/wypozyczalnia', self::URL],
            array_column($blocks['BreadcrumbList']['itemListElement'], 'item')
        );

        $this->assertArrayHasKey('CollectionPage', $this->jsonLd($this->page('sort=newest')));

        foreach (['q=produkt', 'available=1'] as $query) {
            $response = $this->page($query)->assertOk();

            $this->assertNull($response->viewData('schemaBreadcrumbs'), $query);
            $this->assertNull($response->viewData('schemaCollection'), $query);
            $this->assertSame([], $this->jsonLd($response), $query);
        }
    }

    public function test_a_closing_script_tag_in_a_name_cannot_leave_the_json_ld_block(): void
    {
        $name = 'Zle </script><script>alert(1)</script> "nazwa" & co';
        $this->category->update(['name' => $name]);
        $this->product('Mlot');

        $response = $this->page()->assertOk();

        // No raw `<` at all: `json_encode` alone already writes `<\/script>`, which would hide a
        // missing JSON_HEX_TAG (`<!--<script>` still derails the HTML parser).
        $this->assertStringNotContainsString('<', $response->viewData('schemaBreadcrumbs'));
        $this->assertStringNotContainsString('<', $response->viewData('schemaCollection'));
        $response->assertDontSee('<script>alert(1)</script>', false);
        $this->assertSame($name, $this->jsonLd($response)['CollectionPage']['name']);
    }

    public function test_the_title_carries_the_page_number_from_page_two(): void
    {
        $this->products(26);
        $first = $this->page()->viewData('metaTitle');

        // "name — the tenant's brand", as on every other page.
        $this->assertSame('Narzedzia — '.$this->org->name, $first);
        $this->assertSame(
            $first.' — '.__('rentals.category.page_suffix', ['page' => 2]),
            $this->page('page=2')->viewData('metaTitle')
        );
        $this->assertStringContainsString('2', __('rentals.category.page_suffix', ['page' => 2]));

        $this->category->update(['meta_title' => 'Wypozycz narzedzia']);

        $this->assertSame('Wypozycz narzedzia', $this->page()->viewData('metaTitle'));
    }

    public function test_the_meta_description_falls_back_to_the_description_and_is_cut_to_160(): void
    {
        $this->assertNull($this->page()->viewData('metaDescription'));

        $this->category->update(['description' => '   ', 'meta_description' => '']);
        $this->page()->assertDontSee('name="description"', false);
        $this->assertNull($this->page()->viewData('metaDescription'));

        $this->category->update(['description' => "Krotki\nopis  kategorii."]);
        $this->assertSame('Krotki opis kategorii.', $this->page()->viewData('metaDescription'));

        $this->category->update(['description' => str_repeat('a', 160)]);
        $this->assertSame(str_repeat('a', 160), $this->page()->viewData('metaDescription'));

        $this->category->update(['description' => str_repeat('b', 400)]);
        $this->assertSame(160, mb_strlen($this->page()->viewData('metaDescription')));

        $this->category->update(['meta_description' => 'Opis dla wyszukiwarki.']);
        $this->assertSame('Opis dla wyszukiwarki.', $this->page()->viewData('metaDescription'));
    }

    // ------------------------------------------------------------------ sitemap

    /** @return array<string, ?string> loc => lastmod */
    private function sitemap(): array
    {
        Cache::flush();
        $xml = new SimpleXMLElement($this->get(self::HOST.'/sitemap.xml')->assertOk()->getContent());

        $urls = [];
        foreach ($xml->url as $url) {
            $urls[(string) $url->loc] = isset($url->lastmod) ? (string) $url->lastmod : null;
        }

        return $urls;
    }

    public function test_the_category_lastmod_is_the_later_of_its_edit_and_the_newest_visible_product(): void
    {
        $edited = now()->subDays(10)->startOfSecond();
        $added = now()->subDays(5)->startOfSecond();
        DB::table('rental_categories')->where('id', $this->category->id)->update(['updated_at' => $edited]);

        // Added long ago, but its stock moved today: that must not move the category's date.
        $this->product('Stary', ['created_at' => now()->subDays(30), 'updated_at' => now()]);

        $this->assertSame($edited->toAtomString(), $this->sitemap()[self::URL]);

        $this->product('Nowy', ['created_at' => $added]);
        $this->product('Ukryty', ['created_at' => now()->subDay(), 'is_active' => false]);

        $other = Organization::factory()->equipmentRental()->create(['slug' => 'cudzy', 'owner_id' => User::factory()]);
        $foreign = $this->product('Cudzy', ['organization_id' => $other->id, 'rental_category_id' => null, 'created_at' => now()->subDay()]);
        Service::withoutGlobalScope('organization')->whereKey($foreign->id)->toBase()->update(['rental_category_id' => $this->category->id]);

        $this->assertSame($added->toAtomString(), $this->sitemap()[self::URL]);
    }

    public function test_the_sitemap_query_count_does_not_grow_with_the_number_of_categories(): void
    {
        $this->product('Mlot');
        $this->sitemap();

        DB::enableQueryLog();
        $this->sitemap();
        $one = count(DB::getQueryLog());

        DB::disableQueryLog();
        foreach (range(1, 5) as $i) {
            $this->product("Inny {$i}", ['rental_category_id' => $this->category("kategoria-{$i}")->id]);
        }
        $this->sitemap();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $six = $this->sitemap();
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertArrayHasKey(self::HOST.'/wypozyczalnia/kategoria-5', $six);
        $this->assertSame($one, $many, "1 category: {$one} queries, 6 categories: {$many}");
    }
}
