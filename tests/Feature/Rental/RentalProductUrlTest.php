<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use App\Notifications\InquiryReceivedNotification;
use App\Support\Inquiries\InquiryFormGuard;
use App\Support\Settings\SettingsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Offer phase 3 (3.5, D2-D5): a rental item lives at /wypozyczalnia/{kategoria}/{produkt} (or
 * /wypozyczalnia/produkt/{produkt} without a category), a time-slot service at /uslugi/{slug}, and the
 * wrong shape is a 404 - no redirects. Real Host header through the real ResolveTenant, never a fake.
 */
class RentalProductUrlTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private RentalCategory $category;

    private const HOST = 'http://wyp.registro.local';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        $this->org = Organization::factory()->equipmentRental()->create(['slug' => 'wyp', 'owner_id' => User::factory()]);
        $this->category = $this->category('narzedzia');
    }

    private function category(string $slug, bool $active = true, ?Organization $org = null): RentalCategory
    {
        return RentalCategory::create([
            'organization_id' => ($org ?? $this->org)->id,
            'name' => ucfirst($slug),
            'slug' => $slug,
            'is_active' => $active,
        ]);
    }

    /** @param array<string, mixed> $state */
    private function rental(string $slug, ?RentalCategory $category = null, array $state = [], ?Organization $org = null): Service
    {
        return Service::factory()->itemRental()->create($state + [
            'organization_id' => ($org ?? $this->org)->id,
            'rental_category_id' => $category?->id,
            'slug' => $slug,
            'name' => "Produkt {$slug}",
            'is_active' => true,
        ]);
    }

    /** @param array<string, mixed> $state */
    private function slotService(string $slug, array $state = [], ?Organization $org = null): Service
    {
        return Service::factory()->create($state + [
            'organization_id' => ($org ?? $this->org)->id,
            'slug' => $slug,
            'name' => "Usługa {$slug}",
            'is_active' => true,
            'published_at' => now()->subDay(),
        ]);
    }

    private function page(string $path): \Illuminate\Testing\TestResponse
    {
        return parent::get(self::HOST.$path);
    }

    // ------------------------------------------------------------------ the one URL builder

    public function test_public_url_has_one_shape_per_item_type(): void
    {
        $withCategory = $this->rental('wiertarka', $this->category);
        $without = $this->rental('mlot');
        $slot = $this->slotService('mycie');

        $this->assertSame('/wypozyczalnia/narzedzia/wiertarka', $withCategory->publicUrl(false));
        $this->assertSame('/wypozyczalnia/produkt/mlot', $without->publicUrl(false));
        $this->assertSame('/uslugi/mycie', $slot->publicUrl(false));
        $this->assertSame(url('/wypozyczalnia/narzedzia/wiertarka'), $withCategory->publicUrl(), 'absolute by default');
    }

    public function test_the_shape_follows_the_item_not_the_tenant_type(): void
    {
        $both = Organization::factory()->create(['slug' => 'mix', 'booking_type' => 'both', 'owner_id' => User::factory()]);
        $category = $this->category('kompresory', true, $both);
        $rental = $this->rental('kompresor', $category, [], $both);
        $slot = $this->slotService('mycie-mix', [], $both);

        $this->assertSame('/wypozyczalnia/kompresory/kompresor', $rental->publicUrl(false));
        $this->assertSame('/uslugi/mycie-mix', $slot->publicUrl(false));

        parent::get('http://mix.registro.local/wypozyczalnia/kompresory/kompresor')->assertOk()->assertSee('Produkt kompresor');
        parent::get('http://mix.registro.local/uslugi/mycie-mix')->assertOk()->assertSee('Usługa mycie-mix');
    }

    // ------------------------------------------------------------------ the routes

    public function test_a_rental_item_with_a_category_is_served_under_its_category(): void
    {
        $this->rental('wiertarka', $this->category);

        $this->page('/wypozyczalnia/narzedzia/wiertarka')->assertOk()->assertSee('Produkt wiertarka');
    }

    public function test_a_rental_item_without_a_category_is_served_under_produkt(): void
    {
        $this->rental('mlot');

        $this->page('/wypozyczalnia/produkt/mlot')->assertOk()->assertSee('Produkt mlot');
    }

    public function test_a_product_under_another_category_is_a_404(): void
    {
        $this->category('ogrod');
        $this->rental('wiertarka', $this->category);

        $this->page('/wypozyczalnia/ogrod/wiertarka')->assertNotFound();
    }

    public function test_a_categorised_product_is_not_served_under_produkt(): void
    {
        $this->rental('wiertarka', $this->category);

        $this->page('/wypozyczalnia/produkt/wiertarka')->assertNotFound();
    }

    public function test_an_uncategorised_product_is_not_served_under_a_category(): void
    {
        $this->rental('mlot');

        $this->page('/wypozyczalnia/narzedzia/mlot')->assertNotFound();
    }

    public function test_the_old_uslugi_address_of_a_rental_item_is_a_404_with_or_without_a_category(): void
    {
        $this->rental('wiertarka', $this->category);
        $this->rental('mlot');

        $this->page('/uslugi/wiertarka')->assertNotFound();
        $this->page('/uslugi/mlot')->assertNotFound();
    }

    public function test_a_time_slot_service_stays_under_uslugi_and_is_a_404_under_wypozyczalnia(): void
    {
        // Even a stray category id on a time-slot row must not make it reachable there.
        $this->slotService('mycie', ['rental_category_id' => $this->category->id]);

        $this->page('/uslugi/mycie')->assertOk()->assertSee('Usługa mycie');
        $this->page('/wypozyczalnia/produkt/mycie')->assertNotFound();
        $this->page('/wypozyczalnia/narzedzia/mycie')->assertNotFound();
    }

    public function test_an_inactive_rental_item_is_a_404_on_both_shapes(): void
    {
        $this->rental('wiertarka', $this->category, ['is_active' => false]);
        $this->rental('mlot', null, ['is_active' => false]);

        $this->page('/wypozyczalnia/narzedzia/wiertarka')->assertNotFound();
        $this->page('/wypozyczalnia/produkt/mlot')->assertNotFound();
    }

    public function test_another_tenants_product_is_not_reachable_through_this_tenants_host(): void
    {
        $other = Organization::factory()->equipmentRental()->create(['slug' => 'inny', 'owner_id' => User::factory()]);
        $otherCategory = $this->category('narzedzia', true, $other);
        $this->rental('cudzy', $otherCategory, [], $other);
        $this->rental('cudzy-bez', null, [], $other);

        $this->page('/wypozyczalnia/narzedzia/cudzy')->assertNotFound();
        $this->page('/wypozyczalnia/produkt/cudzy-bez')->assertNotFound();
    }

    public function test_a_third_segment_that_is_not_a_product_is_still_a_404(): void
    {
        $this->page('/wypozyczalnia/jakis-slug/kontakt')->assertNotFound();
        $this->page('/wypozyczalnia/narzedzia/nie-ma')->assertNotFound();
        $this->page('/wypozyczalnia/produkt/nie-ma')->assertNotFound();
    }

    public function test_the_category_page_still_works_and_lists_links_to_the_new_addresses(): void
    {
        $this->rental('wiertarka', $this->category);

        $html = $this->page('/wypozyczalnia/narzedzia')->assertOk()->getContent();

        $this->assertStringContainsString('/wypozyczalnia/narzedzia/wiertarka', $html);
        $this->assertStringNotContainsString('/uslugi/wiertarka', $html);
    }

    // ------------------------------------------------------------------ inactive category (D7)

    public function test_a_product_in_an_inactive_category_stays_reachable_under_its_category(): void
    {
        $inactive = $this->category('wycofane', false);
        $this->rental('stary', $inactive);

        $this->page('/wypozyczalnia/wycofane')->assertNotFound(); // the category page itself: unchanged
        $this->page('/wypozyczalnia/wycofane/stary')->assertOk()->assertSee('Produkt stary');
    }

    // ------------------------------------------------------------------ breadcrumbs (3.4)

    /** @return array<int, array{name: string, item: string}> */
    private function breadcrumbJsonLd(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

        foreach ($matches[1] as $json) {
            $decoded = json_decode($json, true);
            if (($decoded['@type'] ?? null) === 'BreadcrumbList') {
                return array_map(fn (array $i) => ['name' => $i['name'], 'item' => $i['item']], $decoded['itemListElement']);
            }
        }

        $this->fail('no BreadcrumbList JSON-LD on the page');
    }

    public function test_the_breadcrumb_of_a_categorised_rental_item_runs_home_wypozyczalnia_category_product(): void
    {
        $service = $this->rental('wiertarka', $this->category);

        $response = $this->page('/wypozyczalnia/narzedzia/wiertarka')->assertOk();
        $html = $response->getContent();

        $this->assertSame([
            ['name' => __('common.home'), 'item' => route('home')],
            ['name' => __('rentals.title'), 'item' => route('rental.index')],
            ['name' => 'Narzedzia', 'item' => route('rental.category', 'narzedzia')],
            ['name' => 'Produkt wiertarka', 'item' => $service->publicUrl()],
        ], $this->breadcrumbJsonLd($html));

        $nav = $this->breadcrumbNav($html);
        $this->assertStringContainsString(route('rental.index'), $nav);
        $this->assertStringContainsString(route('rental.category', 'narzedzia'), $nav);
        $this->assertStringNotContainsString(route('services.index'), $nav, 'a rental item is not under "Usługi"');
    }

    public function test_the_breadcrumb_of_an_uncategorised_rental_item_skips_the_category(): void
    {
        $service = $this->rental('mlot');

        $html = $this->page('/wypozyczalnia/produkt/mlot')->assertOk()->getContent();

        $this->assertSame([
            ['name' => __('common.home'), 'item' => route('home')],
            ['name' => __('rentals.title'), 'item' => route('rental.index')],
            ['name' => 'Produkt mlot', 'item' => $service->publicUrl()],
        ], $this->breadcrumbJsonLd($html));
    }

    public function test_the_breadcrumb_of_a_time_slot_service_is_unchanged(): void
    {
        $service = $this->slotService('mycie');

        $html = $this->page('/uslugi/mycie')->assertOk()->getContent();

        $this->assertSame([
            ['name' => __('common.home'), 'item' => route('home')],
            ['name' => __('services.show.breadcrumb_services'), 'item' => route('services.index')],
            ['name' => 'Usługa mycie', 'item' => $service->publicUrl()],
        ], $this->breadcrumbJsonLd($html));
    }

    public function test_an_inactive_category_is_text_in_the_breadcrumb_and_absent_from_the_json_ld(): void
    {
        $inactive = $this->category('wycofane', false);
        $service = $this->rental('stary', $inactive);

        $html = $this->page('/wypozyczalnia/wycofane/stary')->assertOk()->getContent();
        $nav = $this->breadcrumbNav($html);

        $this->assertStringContainsString('Wycofane', $nav, 'the category is still named');
        $this->assertStringNotContainsString(route('rental.category', 'wycofane'), $nav, 'but not linked');
        $this->assertSame([
            ['name' => __('common.home'), 'item' => route('home')],
            ['name' => __('rentals.title'), 'item' => route('rental.index')],
            ['name' => 'Produkt stary', 'item' => $service->publicUrl()],
        ], $this->breadcrumbJsonLd($html));
    }

    public function test_the_product_json_ld_and_og_url_carry_the_new_address(): void
    {
        $service = $this->rental('wiertarka', $this->category);

        $response = $this->page('/wypozyczalnia/narzedzia/wiertarka')->assertOk();
        $schema = json_decode($response->viewData('schemaService'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($service->publicUrl(), $schema['url']);
        $this->assertSame('Product', $schema['@type']);
        $response->assertSee('<meta property="og:url" content="'.$service->publicUrl().'">', false);
    }

    private function breadcrumbNav(string $html): string
    {
        $this->assertSame(1, preg_match('#<nav[^>]*aria-label="Breadcrumb".*?</nav>#s', $html, $m));

        return $m[0];
    }

    // ------------------------------------------------------------------ the inquiry form keeps working

    public function test_the_price_inquiry_post_still_accepts_a_rental_item(): void
    {
        // A form action, not a page: it stays at /uslugi/{slug}/zapytaj for both kinds of item
        // (the rental page's own form posts there), so it is NOT part of the 404 rule above.
        Notification::fake();
        $this->app['request']->attributes->set('tenant', $this->org);
        app(SettingsManager::class)->set('checkout.inquiry_email', 'biuro@example.com');
        $this->rental('wycena', $this->category, ['price_on_request' => true]);

        $token = app(InquiryFormGuard::class)->token();
        $this->travel(10)->seconds();

        $this->postJson(self::HOST.'/uslugi/wycena/zapytaj', [
            'name' => 'Jan Kowalski',
            'email' => 'jan@example.com',
            'phone' => '500100200',
            'message' => 'Ile za tydzień?',
            'form_token' => $token,
        ])->assertOk()->assertJson(['success' => true]);

        Notification::assertSentOnDemand(InquiryReceivedNotification::class);
    }
}
