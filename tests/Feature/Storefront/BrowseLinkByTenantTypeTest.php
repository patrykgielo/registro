<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Offer phase 3, D10: the "browse" button of the empty cart and the empty order list leads to the
 * rental catalogue for a rental business and to /uslugi (which lists both kinds) otherwise - and the
 * wording follows the tenant type, in both languages.
 */
class BrowseLinkByTenantTypeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);
    }

    /**
     * Only tenants with rentals switched on: the cart and the order list sit behind CheckRentalEnabled, so a
     * time-slot business is redirected away from both (its wording is pinned in TerminologyTest).
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function tenants(): array
    {
        return [
            'rental' => ['item_rental', '/wypozyczalnia', 'Przeglądaj produkty', 'Browse products'],
            'mixed' => ['both', '/uslugi', 'Przeglądaj ofertę', 'Browse our offer'],
        ];
    }

    private function emptyPage(string $bookingType, string $route, string $locale): string
    {
        app()->setLocale($locale);
        $org = Organization::factory()->create(['slug' => 'sklep', 'booking_type' => $bookingType, 'owner_id' => User::factory()]);
        $user = User::factory()->create();

        return $this->actingAs($user)->get("http://{$org->slug}.registro.local{$route}")->assertOk()->getContent();
    }

    private function browseButton(string $html, string $expectedPath, string $label): void
    {
        $this->assertMatchesRegularExpression(
            '#<a[^>]*href="[^"]*'.preg_quote($expectedPath, '#').'"[^>]*>\s*(?:<[^>]+>\s*)*'.preg_quote($label, '#').'#u',
            $html,
            "a link to {$expectedPath} labelled \"{$label}\""
        );
    }

    #[DataProvider('tenants')]
    public function test_the_empty_order_list_links_to_the_right_catalogue(string $type, string $path, string $pl, string $en): void
    {
        $this->browseButton($this->emptyPage($type, '/moje-zamowienia', 'pl'), $path, $pl);
    }

    #[DataProvider('tenants')]
    public function test_the_empty_order_list_wording_follows_the_locale(string $type, string $path, string $pl, string $en): void
    {
        $this->browseButton($this->emptyPage($type, '/moje-zamowienia', 'en'), $path, $en);
    }

    public function test_the_empty_cart_of_a_rental_business_links_to_the_catalogue_and_names_products(): void
    {
        $html = $this->emptyPage('item_rental', '/koszyk', 'pl');

        $this->browseButton($html, '/wypozyczalnia', 'Przeglądaj produkty');
        $this->assertStringContainsString('Przeglądaj nasze produkty', $html);
        $this->assertStringNotContainsString('Przeglądaj nasze usługi', $html);
    }

    public function test_the_empty_cart_of_a_mixed_business_links_to_uslugi_and_names_the_offer(): void
    {
        $html = $this->emptyPage('both', '/koszyk', 'en');

        $this->browseButton($html, '/uslugi', 'Browse our offer');
        $this->assertStringContainsString('Browse our offer and add something', $html);
    }
}
