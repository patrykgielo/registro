<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkResolver;
use App\Support\Cms\LinkTargetMatcher;
use App\Support\Seo\SitemapBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Offer phase 3, fix round: a rental item's public address contains its category's slug, so a category of
 * ANOTHER organization must never get there. Two layers are pinned here:
 *
 *  - writes: the model refuses a foreign `rental_category_id` on create as well as on update
 *    (the panel form is covered by ServiceFormForeignCategoryTest);
 *  - reads: a LEGACY row that already holds a foreign category (planted with a raw UPDATE, which is
 *    what an old import or a hand-edit leaves behind) is treated as "no category" everywhere - the item
 *    is served at /wypozyczalnia/produkt/{slug}, and publicUrl(), breadcrumbs, link resolver and sitemap
 *    all say so, instead of the page linking to one address and answering at another.
 */
class RentalCategoryTenantGuardTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://wyp.registro.local';

    private Organization $org;

    private Organization $other;

    private RentalCategory $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        $this->org = Organization::factory()->equipmentRental()->create(['slug' => 'wyp', 'owner_id' => User::factory()]);
        $this->other = Organization::factory()->equipmentRental()->create(['slug' => 'inny', 'owner_id' => User::factory()]);
        $this->foreign = RentalCategory::create([
            'organization_id' => $this->other->id, 'name' => 'Cudza Kategoria', 'slug' => 'cudza-kat', 'is_active' => true,
        ]);
    }

    /** @param array<string, mixed> $state */
    private function rental(string $slug, array $state = []): Service
    {
        return Service::factory()->itemRental()->create($state + [
            'organization_id' => $this->org->id,
            'rental_category_id' => null,
            'slug' => $slug,
            'name' => "Produkt {$slug}",
            'is_active' => true,
        ]);
    }

    /** A legacy row: a foreign category written behind the model's back. */
    private function legacyRowWithForeignCategory(string $slug = 'stary'): Service
    {
        $service = $this->rental($slug);
        DB::table('services')->where('id', $service->id)->update(['rental_category_id' => $this->foreign->id]);

        return Service::withoutGlobalScopes()->findOrFail($service->id);
    }

    // ------------------------------------------------------------------ writes

    public function test_the_model_refuses_another_organizations_category_on_create(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->rental('nowy', ['rental_category_id' => $this->foreign->id]);
    }

    public function test_the_model_refuses_another_organizations_category_on_update(): void
    {
        $service = $this->rental('nowy');

        try {
            $service->update(['rental_category_id' => $this->foreign->id]);
            $this->fail('the cross-tenant category was accepted');
        } catch (InvalidArgumentException) {
            $this->assertNull(Service::withoutGlobalScopes()->find($service->id)->rental_category_id);
        }
    }

    public function test_the_model_still_accepts_its_own_organizations_category(): void
    {
        $own = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Moja', 'slug' => 'moja', 'is_active' => true]);

        $created = $this->rental('nowy', ['rental_category_id' => $own->id]);
        $this->assertSame($own->id, $created->fresh()->rental_category_id);

        $moved = $this->rental('inny-prod');
        $moved->update(['rental_category_id' => $own->id]);
        $this->assertSame($own->id, $moved->fresh()->rental_category_id);
    }

    // ------------------------------------------------------------------ reads: one address, everywhere

    public function test_public_url_of_a_legacy_row_ignores_the_foreign_category(): void
    {
        $service = $this->legacyRowWithForeignCategory();

        $this->assertNull($service->publicCategory());
        $this->assertSame('/wypozyczalnia/produkt/stary', $service->publicUrl(false));
    }

    public function test_a_legacy_row_is_served_where_public_url_points_and_not_under_the_foreign_category(): void
    {
        $this->legacyRowWithForeignCategory();

        $this->get(self::HOST.'/wypozyczalnia/produkt/stary')->assertOk()->assertSee('Produkt stary');
        $this->get(self::HOST.'/wypozyczalnia/cudza-kat/stary')->assertNotFound();
    }

    public function test_the_breadcrumb_of_a_legacy_row_names_no_foreign_category(): void
    {
        $this->legacyRowWithForeignCategory();

        $html = $this->get(self::HOST.'/wypozyczalnia/produkt/stary')->assertOk()->getContent();

        $this->assertStringNotContainsString('Cudza Kategoria', $html);
        $this->assertStringNotContainsString('cudza-kat', $html);
    }

    public function test_the_listing_links_a_legacy_row_to_the_address_that_answers(): void
    {
        $this->legacyRowWithForeignCategory();

        $html = $this->get(self::HOST.'/wypozyczalnia')->assertOk()->getContent();

        $this->assertStringContainsString('/wypozyczalnia/produkt/stary', $html);
        $this->assertStringNotContainsString('cudza-kat', $html);
    }

    public function test_the_link_resolver_never_emits_another_tenants_category_slug(): void
    {
        $service = $this->legacyRowWithForeignCategory();
        $resolver = app(LinkResolver::class);

        $resolution = $resolver->resolve(new LinkRef('product', $service->id), $this->org);

        $this->assertTrue($resolution->isOk());
        $this->assertSame('/wypozyczalnia/produkt/stary', $resolution->path);
        $this->assertStringNotContainsString('cudza-kat', (string) $resolution->path);
    }

    public function test_the_matcher_agrees_with_the_resolver_on_a_legacy_row(): void
    {
        $service = $this->legacyRowWithForeignCategory();
        $matcher = app(LinkTargetMatcher::class);

        $ref = $matcher->match('/wypozyczalnia/produkt/stary', $this->org);
        $this->assertSame($service->id, $ref?->id);
        $this->assertNull($matcher->match('/wypozyczalnia/cudza-kat/stary', $this->org), 'the foreign category is not part of this tenant\'s address');
    }

    public function test_the_sitemap_lists_a_legacy_row_at_the_address_that_answers(): void
    {
        $this->legacyRowWithForeignCategory();

        $xml = (new SitemapBuilder)->build($this->org);

        $this->assertStringContainsString('/wypozyczalnia/produkt/stary', $xml);
        $this->assertStringNotContainsString('cudza-kat', $xml);
    }

    public function test_the_product_json_ld_of_a_legacy_row_carries_the_address_that_answers(): void
    {
        $service = $this->legacyRowWithForeignCategory();

        $response = $this->get(self::HOST.'/wypozyczalnia/produkt/stary')->assertOk();
        $schema = json_decode($response->viewData('schemaService'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($service->publicUrl(), $schema['url']);
        $this->assertStringNotContainsString('cudza-kat', $response->viewData('schemaBreadcrumbs'));
    }

    public function test_a_row_without_a_slug_does_not_break_a_listing(): void
    {
        $service = $this->rental('bez-sluga');
        DB::table('services')->where('id', $service->id)->update(['slug' => null]);
        $service = Service::withoutGlobalScopes()->findOrFail($service->id);

        // The old card fell back to the id. That address is a 404 (routes bind by slug), but nothing throws.
        $this->assertSame('/wypozyczalnia/produkt/'.$service->id, $service->publicUrl(false));

        $slot = Service::factory()->create(['organization_id' => $this->org->id, 'name' => 'Usługa bez sluga', 'is_active' => true, 'published_at' => now()->subDay()]);
        DB::table('services')->where('id', $slot->id)->update(['slug' => null]);
        $this->assertSame('/uslugi/'.$slot->id, Service::withoutGlobalScopes()->findOrFail($slot->id)->publicUrl(false));
    }
}
