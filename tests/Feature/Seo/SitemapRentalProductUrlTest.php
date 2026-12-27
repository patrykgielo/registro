<?php

declare(strict_types=1);

namespace Tests\Feature\Seo;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use SimpleXMLElement;
use Tests\TestCase;

/** Offer phase 3: the sitemap lists a rental item at its new address and nothing at the old one. */
class SitemapRentalProductUrlTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<int, string> */
    private function locs(string $slug): array
    {
        $xml = new SimpleXMLElement($this->get("http://{$slug}.registro.local/sitemap.xml")->assertOk()->getContent());
        $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        return array_map('strval', $xml->xpath('//s:url/s:loc') ?: []);
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);
        Cache::flush();
    }

    public function test_rental_items_are_listed_with_the_category_in_the_address(): void
    {
        $org = Organization::factory()->create(['slug' => 'mix', 'booking_type' => 'both', 'owner_id' => User::factory()]);
        $category = RentalCategory::create(['organization_id' => $org->id, 'name' => 'Narzędzia', 'slug' => 'narzedzia', 'is_active' => true]);
        $base = 'http://mix.registro.local';

        foreach ([['wiertarka', $category->id], ['mlot', null]] as [$slug, $categoryId]) {
            Service::factory()->itemRental()->create([
                'organization_id' => $org->id, 'rental_category_id' => $categoryId, 'slug' => $slug, 'name' => $slug, 'is_active' => true,
            ]);
        }
        Service::factory()->create([
            'organization_id' => $org->id, 'slug' => 'mycie', 'name' => 'Mycie', 'is_active' => true, 'published_at' => now()->subDay(),
        ]);

        $locs = $this->locs('mix');

        $this->assertContains("{$base}/wypozyczalnia/narzedzia/wiertarka", $locs);
        $this->assertContains("{$base}/wypozyczalnia/produkt/mlot", $locs);
        $this->assertContains("{$base}/uslugi/mycie", $locs, 'a time-slot service keeps /uslugi');
        $this->assertNotContains("{$base}/uslugi/wiertarka", $locs);
        $this->assertNotContains("{$base}/uslugi/mlot", $locs);
    }

    public function test_a_category_of_another_tenant_never_leaks_into_an_address(): void
    {
        $mine = Organization::factory()->equipmentRental()->create(['slug' => 'moj', 'owner_id' => User::factory()]);
        $other = Organization::factory()->equipmentRental()->create(['slug' => 'cudzy', 'owner_id' => User::factory()]);
        $foreign = RentalCategory::create(['organization_id' => $other->id, 'name' => 'Cudza', 'slug' => 'cudza', 'is_active' => true]);

        // A row pointing at another tenant's category (the model guard forbids it on update; a raw
        // import or an old row could still hold it): the address must not borrow that slug.
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $mine->id, 'rental_category_id' => null, 'slug' => 'sprzet', 'name' => 'Sprzęt', 'is_active' => true,
        ]);
        Service::withoutGlobalScope('organization')->whereKey($service->id)->toBase()->update(['rental_category_id' => $foreign->id]);

        $locs = $this->locs('moj');

        $this->assertNotContains('http://moj.registro.local/wypozyczalnia/cudza/sprzet', $locs);
    }
}
