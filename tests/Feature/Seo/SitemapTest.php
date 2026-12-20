<?php

declare(strict_types=1);

namespace Tests\Feature\Seo;

use App\Models\Category;
use App\Models\Organization;
use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Post;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use SimpleXMLElement;
use Tests\TestCase;

/**
 * Feature tests for GET /sitemap.xml.
 *
 * Also serves as a regression test for VULN-003 (see
 * app/docs/security/vulnerabilities/VULN-003-root-domain-tenant-bypass.md):
 * the sitemap route queries tenant-owned content models, so it MUST 404 on
 * the bare root domain via RequireTenant, exactly like every other content
 * route in routes/web.php.
 */
class SitemapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);
        Cache::flush();
    }

    private function createTenantWithContent(string $slugPrefix): Organization
    {
        $owner = User::factory()->create();
        $org = Organization::create([
            'name' => ucfirst($slugPrefix).' Salon',
            'slug' => $slugPrefix,
            'booking_type' => 'time_slot',
            'owner_id' => $owner->id,
        ]);

        Page::create([
            'organization_id' => $org->id,
            'title' => "{$slugPrefix} page",
            'slug' => "{$slugPrefix}-page",
            'published_at' => now()->subDay(),
        ]);

        $postCategory = Category::create([
            'organization_id' => $org->id,
            'name' => "{$slugPrefix} post category",
            'slug' => "{$slugPrefix}-post-category",
            'type' => 'post',
        ]);

        Post::create([
            'organization_id' => $org->id,
            'title' => "{$slugPrefix} post",
            'slug' => "{$slugPrefix}-post",
            'category_id' => $postCategory->id,
            'published_at' => now()->subDay(),
        ]);

        $portfolioCategory = Category::create([
            'organization_id' => $org->id,
            'name' => "{$slugPrefix} portfolio category",
            'slug' => "{$slugPrefix}-portfolio-category",
            'type' => 'portfolio',
        ]);

        PortfolioItem::create([
            'organization_id' => $org->id,
            'title' => "{$slugPrefix} portfolio item",
            'slug' => "{$slugPrefix}-portfolio-item",
            'category_id' => $portfolioCategory->id,
            'published_at' => now()->subDay(),
        ]);

        Service::factory()->create([
            'organization_id' => $org->id,
            'slug' => "{$slugPrefix}-service",
            'is_active' => true,
            'published_at' => now()->subDay(),
        ]);

        return $org;
    }

    /**
     * Parses the sitemap XML and returns the `<loc>` values as strings,
     * asserting the document is well-formed along the way. Namespace
     * registration is required because `<urlset>` declares a default
     * xmlns — an unprefixed `//url/loc` xpath silently matches nothing.
     *
     * @return array<int, string>
     */
    private function extractLocs(string $xmlContent): array
    {
        $xml = simplexml_load_string($xmlContent);
        $this->assertNotFalse($xml, 'Sitemap response is not well-formed XML');
        $this->assertSame('urlset', $xml->getName());

        $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        return array_map(
            fn (SimpleXMLElement $loc) => (string) $loc,
            $xml->xpath('//s:url/s:loc')
        );
    }

    public function test_sitemap_returns_valid_xml_with_tenant_content_urls_on_subdomain(): void
    {
        $org = $this->createTenantWithContent('acme');

        $response = $this->get("http://{$org->slug}.registro.local/sitemap.xml");

        $response->assertOk();
        $this->assertStringStartsWith('application/xml', $response->headers->get('Content-Type'));

        $locs = $this->extractLocs($response->getContent());

        $this->assertContains("http://{$org->slug}.registro.local/acme-page", $locs);
        $this->assertContains("http://{$org->slug}.registro.local/aktualnosci/acme-post", $locs);
        $this->assertContains("http://{$org->slug}.registro.local/aktualnosci/kategoria/acme-post-category", $locs);
        $this->assertContains("http://{$org->slug}.registro.local/portfolio/acme-portfolio-item", $locs);
        $this->assertContains("http://{$org->slug}.registro.local/portfolio/kategoria/acme-portfolio-category", $locs);
        $this->assertContains("http://{$org->slug}.registro.local/uslugi/acme-service", $locs);
    }

    public function test_sitemap_returns_404_on_root_domain(): void
    {
        $this->get('http://registro.local/sitemap.xml')
            ->assertNotFound();
    }

    public function test_sitemaps_do_not_leak_urls_between_tenants(): void
    {
        $orgA = $this->createTenantWithContent('tenanta');
        $orgB = $this->createTenantWithContent('tenantb');

        $locsA = $this->extractLocs(
            $this->get("http://{$orgA->slug}.registro.local/sitemap.xml")->getContent()
        );

        $locsB = $this->extractLocs(
            $this->get("http://{$orgB->slug}.registro.local/sitemap.xml")->getContent()
        );

        $this->assertNotEmpty($locsA);
        $this->assertNotEmpty($locsB);

        foreach ($locsA as $loc) {
            $this->assertStringNotContainsString('tenantb', $loc);
        }

        foreach ($locsB as $loc) {
            $this->assertStringNotContainsString('tenanta', $loc);
        }

        $this->assertEmpty(array_intersect($locsA, $locsB));
    }

    private function rentalTenant(string $slug): Organization
    {
        return Organization::create([
            'name' => ucfirst($slug).' Rental',
            'slug' => $slug,
            'booking_type' => 'item_rental',
            'owner_id' => User::factory()->create()->id,
        ]);
    }

    private function rentalProduct(Organization $org, RentalCategory $category, string $slug, bool $active = true): Service
    {
        return Service::factory()->itemRental()->create([
            'organization_id' => $org->id,
            'rental_category_id' => $category->id,
            'slug' => $slug,
            'is_active' => $active,
        ]);
    }

    private function category(Organization $org, string $slug, bool $active = true): RentalCategory
    {
        return RentalCategory::create([
            'organization_id' => $org->id,
            'name' => $slug,
            'slug' => $slug,
            'is_active' => $active,
        ]);
    }

    /** @return array<int, string> */
    private function locsOf(Organization $org): array
    {
        return $this->extractLocs($this->get("http://{$org->slug}.registro.local/sitemap.xml")->getContent());
    }

    public function test_sitemap_lists_the_catalogue_indexes_categories_and_promotions_of_a_rental_tenant(): void
    {
        $org = $this->rentalTenant('wypo');
        $full = $this->category($org, 'elektronarzedzia');
        $this->rentalProduct($org, $full, 'mlot');
        $this->category($org, 'pusta');
        $this->category($org, 'wylaczona', active: false);
        $this->rentalProduct($org, $this->category($org, 'wylaczona-z-produktem', active: false), 'wiertarka');

        $locs = $this->locsOf($org);
        $base = "http://{$org->slug}.registro.local";

        $this->assertContains("{$base}/uslugi", $locs);
        $this->assertContains("{$base}/wypozyczalnia", $locs);
        $this->assertContains("{$base}/wypozyczalnia/elektronarzedzia", $locs);
        $this->assertNotContains("{$base}/wypozyczalnia/pusta", $locs, 'an empty category is a thin page');
        $this->assertNotContains("{$base}/wypozyczalnia/wylaczona", $locs);
        $this->assertNotContains("{$base}/wypozyczalnia/wylaczona-z-produktem", $locs, 'showCategory 404s an inactive category');
    }

    public function test_sitemap_omits_the_indexes_when_the_catalogue_is_empty(): void
    {
        $org = $this->rentalTenant('pusty');
        $this->category($org, 'bez-produktow');
        $this->rentalProduct($org, $this->category($org, 'z-nieaktywnym'), 'wylaczony', active: false);

        $locs = $this->locsOf($org);
        $base = "http://{$org->slug}.registro.local";

        $this->assertNotContains("{$base}/uslugi", $locs);
        $this->assertNotContains("{$base}/wypozyczalnia", $locs);
        $this->assertNotContains("{$base}/wypozyczalnia/bez-produktow", $locs);
        $this->assertNotContains("{$base}/wypozyczalnia/z-nieaktywnym", $locs);
    }

    public function test_a_time_slot_tenant_gets_the_services_index_but_never_the_rental_catalogue(): void
    {
        $org = $this->createTenantWithContent('salon');

        $locs = $this->locsOf($org);
        $base = "http://{$org->slug}.registro.local";

        $this->assertContains("{$base}/uslugi", $locs);
        $this->assertNotContains("{$base}/wypozyczalnia", $locs);
    }

    public function test_sitemap_lists_only_active_and_currently_valid_promotions(): void
    {
        $org = $this->rentalTenant('promo');
        $make = fn (string $slug, array $state): Promotion => Promotion::create(['organization_id' => $org->id, 'title' => $slug, 'slug' => $slug] + $state);

        $make('aktualna', ['active' => true, 'valid_from' => now()->subDay(), 'valid_until' => now()->addDay()]);
        $make('bezterminowa', ['active' => true]);
        $make('wygasla', ['active' => true, 'valid_until' => now()->subDay()]);
        $make('przyszla', ['active' => true, 'valid_from' => now()->addDay()]);
        $make('wylaczona', ['active' => false]);

        $locs = $this->locsOf($org);
        $base = "http://{$org->slug}.registro.local";

        $this->assertContains("{$base}/promocje/aktualna", $locs);
        $this->assertContains("{$base}/promocje/bezterminowa", $locs);
        $this->assertNotContains("{$base}/promocje/wygasla", $locs);
        $this->assertNotContains("{$base}/promocje/przyszla", $locs);
        $this->assertNotContains("{$base}/promocje/wylaczona", $locs);
    }

    public function test_the_new_entries_do_not_leak_between_tenants(): void
    {
        $a = $this->rentalTenant('alfa');
        $b = $this->rentalTenant('beta');

        $this->rentalProduct($a, $this->category($a, 'kategoria-alfa'), 'produkt-alfa');
        Promotion::create(['organization_id' => $a->id, 'title' => 'p', 'slug' => 'promocja-alfa', 'active' => true]);
        $this->rentalProduct($b, $this->category($b, 'kategoria-beta'), 'produkt-beta');
        Promotion::create(['organization_id' => $b->id, 'title' => 'p', 'slug' => 'promocja-beta', 'active' => true]);

        $locsA = $this->locsOf($a);
        $locsB = $this->locsOf($b);

        $this->assertContains('http://alfa.registro.local/wypozyczalnia/kategoria-alfa', $locsA);
        $this->assertContains('http://alfa.registro.local/promocje/promocja-alfa', $locsA);
        $this->assertContains('http://beta.registro.local/wypozyczalnia/kategoria-beta', $locsB);

        foreach ($locsA as $loc) {
            $this->assertStringNotContainsString('beta', $loc);
        }

        foreach ($locsB as $loc) {
            $this->assertStringNotContainsString('alfa', $loc);
        }
    }
}
