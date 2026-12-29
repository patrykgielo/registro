<?php

declare(strict_types=1);

namespace Tests\Feature\Contact;

use App\Models\Location;
use App\Models\Organization;
use App\Models\Page;
use App\Models\User;
use App\Support\LocationContext;
use App\Support\Storefront\ContactChrome;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Inquiries\CreatesInquiryTenants;
use Tests\TestCase;

/** Package 6C: which contact elements the storefront prints, and where each value comes from. */
class ContactChromeTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    private const DOCK_ROUTES = [
        'home',
        'page.show',
        'portfolio.category',
        'portfolio.show',
        'post.category',
        'post.show',
        'promotion.show',
        'rental.category',
        'rental.index',
        'rental.product',
        'rental.product.uncategorised',
        'service.show',
        'services.index',
    ];

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.tenant_slug' => null]);
        app()->setLocale('pl');
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'Europe/Warsaw'));

        $this->org = $this->organization('pasek');
        $this->actingFor($this->org);
    }

    private function actingFor(Organization $organization): void
    {
        request()->attributes->set('tenant', $organization);
        app()->forgetScopedInstances();
    }

    public function test_the_address_comes_in_lines_a_break_may_fall_between(): void
    {
        Location::factory()->create([
            'organization_id' => $this->org->id, 'name' => 'Centrum', 'is_active' => true,
            'street' => 'Prosta', 'building' => '1', 'postal_code' => '00-001', 'city' => 'Warszawa',
        ]);

        $branch = $this->chrome()->branches[0];

        $this->assertSame(['Prosta 1', '00-001 Warszawa'], $branch->addressLines);
        $this->assertSame('Prosta 1, 00-001 Warszawa', $branch->address);

        Location::query()->update(['street' => null, 'building' => null]);
        app(LocationContext::class)->refresh();

        $this->assertSame(['00-001 Warszawa'], $this->chrome()->branches[0]->addressLines);
    }

    /** Every call stands for a new request on the named route. */
    private function chrome(string $route = 'home'): ContactChrome
    {
        request()->attributes->remove('storefront.contact_chrome');
        app()->forgetScopedInstances();
        $this->onRoute($route);

        return ContactChrome::current();
    }

    private function onRoute(string $name): void
    {
        $route = Route::getRoutes()->getByName($name);
        $this->assertNotNull($route, "No route named {$name}");
        request()->setRouteResolver(fn () => $route);
    }

    /** @param  array<string, mixed>  $state */
    private function branch(array $state = [], ?Organization $organization = null): Location
    {
        return Location::factory()->create($state + [
            'organization_id' => ($organization ?? $this->org)->id,
            'name' => 'Centrum',
            'street' => 'Leśna',
            'building' => '7',
            'postal_code' => '30-001',
            'city' => 'Kraków',
            'latitude' => null,
            'longitude' => null,
            'phone' => '600 100 200',
            'email' => null,
            'sort_order' => 1,
            'opening_hours' => [['label' => 'Pon-Pt', 'hours' => '7-17']],
        ]);
    }

    /** @return array<string, bool> */
    private function flags(ContactChrome $chrome): array
    {
        return [
            'bar' => $chrome->showBar,
            'barOnPhone' => $chrome->showBarOnPhone,
            'switcherInHeader' => $chrome->showSwitcherInHeader,
            'call' => $chrome->canCall,
            'ask' => $chrome->canAsk,
            'dock' => $chrome->showDock,
        ];
    }

    /** @return array<string, bool> */
    private function expected(bool $bar, bool $barOnPhone, bool $switcherInHeader, bool $call, bool $ask, bool $dock): array
    {
        return compact('bar', 'barOnPhone', 'switcherInHeader', 'call', 'ask', 'dock');
    }

    public function test_without_a_company_everything_is_off(): void
    {
        request()->attributes->remove('tenant');
        request()->attributes->set('tenant_resolution_attempted', true);

        $chrome = $this->chrome();

        $this->assertNull($chrome->phone);
        $this->assertNull($chrome->branch);
        $this->assertSame([], $chrome->branches);
        $this->assertNull($chrome->companyAddress);
        $this->assertSame($this->expected(false, false, false, false, false, false), $this->flags($chrome));
    }

    public function test_one_branch_with_phone_and_hours(): void
    {
        $location = $this->branch();

        $chrome = $this->chrome();

        $this->assertSame('600 100 200', $chrome->phone);
        $this->assertSame('tel:600100200', $chrome->phoneHref);
        $this->assertFalse($chrome->switcher);
        $this->assertNull($chrome->companyAddress);
        $this->assertCount(1, $chrome->branches);
        $this->assertSame($chrome->branches[0], $chrome->branch);
        $this->assertSame($location->id, $chrome->branch->id);
        $this->assertSame('Centrum', $chrome->branch->name);
        $this->assertTrue($chrome->branch->selected);
        $this->assertTrue($chrome->branch->hasPanel);
        $this->assertSame('Leśna 7, 30-001 Kraków', $chrome->branch->address);
        $this->assertSame('https://www.google.com/maps/dir/?api=1&destination=Le%C5%9Bna%207%2C%2030-001%20Krak%C3%B3w', $chrome->branch->routeUrl);
        $this->assertSame('Otwarte do 17:00', $chrome->branch->hours->state);
        $this->assertSame($this->expected(true, true, false, true, true, true), $this->flags($chrome));
    }

    public function test_hours_of_the_branch_and_the_number_of_the_company(): void
    {
        $this->branch(['phone' => null]);
        $this->setting($this->org, 'contact.phone', '500 100 200 / 600 100 200');

        $chrome = $this->chrome();

        $this->assertSame('tel:500100200', $chrome->phoneHref);
        $this->assertSame('tel:500100200', $chrome->branch->phoneHref);
        $this->assertSame('500 100 200 / 600 100 200', $chrome->phone);
        $this->assertSame('Otwarte do 17:00', $chrome->branch->hours->state);
    }

    public function test_every_branch_gets_its_own_number_else_the_next_one_down(): void
    {
        $this->branch(['phone' => '600 100 200']);
        $second = $this->branch(['name' => 'Port', 'sort_order' => 2, 'phone' => null, 'email' => 'port@example.com']);
        $this->branch(['name' => 'Las', 'sort_order' => 3, 'phone' => '700 100 200']);
        session(['selected_location_id' => $second->id]);

        $chrome = $this->chrome();

        $this->assertSame(['Centrum', 'Port', 'Las'], array_column($chrome->branches, 'name'));
        $this->assertSame(['tel:600100200', 'tel:600100200', 'tel:700100200'], array_column($chrome->branches, 'phoneHref'));
        $this->assertSame([false, true, false], array_column($chrome->branches, 'selected'));
        $this->assertTrue($chrome->switcher);
        $this->assertSame('Port', $chrome->branch->name);
        $this->assertSame('tel:600100200', $chrome->phoneHref);
        $this->assertTrue($chrome->canCall);
    }

    public function test_the_button_shows_the_primary_branch_until_one_is_chosen(): void
    {
        $this->branch();
        $second = $this->branch(['name' => 'Port', 'sort_order' => 2, 'opening_hours' => null]);

        $this->assertSame('Centrum', $this->chrome()->branch->name);

        session(['selected_location_id' => $second->id]);
        $chosen = $this->chrome()->branch;

        // Never another branch's hours once one is chosen.
        $this->assertSame('Port', $chosen->name);
        $this->assertNull($chosen->hours->state);
        $this->assertSame([], $chosen->hours->week);
        $this->assertTrue($chosen->hasPanel);
    }

    public function test_without_branches_the_bar_has_the_companys_address_and_no_button(): void
    {
        $this->setting($this->org, 'contact.address_line', 'ul. Polna 1');
        $this->setting($this->org, 'contact.city', 'Warszawa');

        $chrome = $this->chrome();

        $this->assertNull($chrome->branch);
        $this->assertSame('ul. Polna 1, Warszawa', $chrome->companyAddress);
        $this->assertSame($this->expected(true, false, false, false, true, true), $this->flags($chrome));
    }

    public function test_a_branch_with_nothing_to_tell_gets_no_button(): void
    {
        $this->branch(['opening_hours' => null, 'street' => null, 'building' => null, 'postal_code' => null, 'city' => null]);

        $chrome = $this->chrome();

        $this->assertFalse($chrome->branch->hasPanel);
        $this->assertNull($chrome->branch->address);
        $this->assertNull($chrome->branch->routeUrl);
        $this->assertSame($this->expected(true, false, false, true, true, true), $this->flags($chrome));

        Location::withoutGlobalScope('organization')->update(['opening_note' => 'Po telefonie.']);
        $chrome = $this->chrome();

        $this->assertTrue($chrome->branch->hasPanel);
        $this->assertTrue($chrome->showBarOnPhone);
    }

    public function test_an_exception_reaches_the_bar(): void
    {
        $this->branch(['opening_exceptions' => [['date' => '2026-12-29', 'hours' => null]]]);

        $hours = $this->chrome()->branch->hours;

        $this->assertSame('Zamknięte, otwieramy jutro o 7:00', $hours->state);
        $this->assertFalse($hours->open);
    }

    public function test_the_switcher_alone_is_enough_for_the_bar(): void
    {
        $empty = ['phone' => null, 'opening_hours' => null];
        $this->branch($empty);
        $this->branch($empty + ['name' => 'Port']);

        $this->assertSame($this->expected(true, true, false, false, true, true), $this->flags($this->chrome()));
    }

    public function test_a_disabled_bar_sends_the_switcher_back_to_the_header(): void
    {
        $this->branch();
        $this->branch(['name' => 'Port']);
        $this->setting($this->org, 'contact_bar.enabled', false);

        $this->assertSame($this->expected(false, false, true, true, true, true), $this->flags($this->chrome()));
    }

    public function test_a_disabled_bar_with_one_branch_prints_no_switcher(): void
    {
        $this->branch();
        $this->setting($this->org, 'contact_bar.enabled', false);

        $this->assertSame($this->expected(false, false, false, true, true, true), $this->flags($this->chrome()));
    }

    public function test_an_email_alone_is_not_enough_for_the_bar(): void
    {
        $this->branch([
            'phone' => null,
            'email' => 'biuro@example.com',
            'opening_hours' => null,
            'street' => null,
            'building' => null,
            'postal_code' => null,
            'city' => null,
        ]);

        $this->assertFalse($this->chrome()->showBar);
    }

    public function test_the_phone_buttons_setting_only_hides_the_buttons(): void
    {
        $this->branch();
        $this->setting($this->org, 'contact_bar.phone_buttons_enabled', false);

        $this->assertSame($this->expected(true, true, false, true, true, false), $this->flags($this->chrome()));
    }

    public function test_no_phone_and_no_inquiries_means_no_buttons(): void
    {
        $this->org->update(['settings' => ['modules' => ['rentals' => false, 'services' => false]]]);

        $chrome = $this->chrome();

        $this->assertFalse($chrome->canAsk);
        $this->assertFalse($chrome->showDock);

        $this->branch();

        $chrome = $this->chrome();

        $this->assertTrue($chrome->canCall);
        $this->assertTrue($chrome->showDock);
    }

    public function test_the_buttons_show_on_the_content_and_offer_routes_only(): void
    {
        $this->branch();

        $names = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->getName())->filter()->unique();

        $shown = $names->filter(fn (string $name): bool => $this->chrome($name)->showDock)->sort()->values()->all();

        $this->assertSame(self::DOCK_ROUTES, $shown);

        foreach (['cart.show', 'checkout.show', 'orders.index', 'profile.index', 'booking.create', 'login', 'page.legacy'] as $denied) {
            $this->assertNotNull(Route::getRoutes()->getByName($denied), $denied);
            $this->assertNotContains($denied, $shown);
        }
    }

    public function test_a_request_without_a_route_has_no_buttons(): void
    {
        $this->branch();
        request()->setRouteResolver(fn () => null);

        $this->assertFalse(ContactChrome::current()->showDock);
    }

    public function test_one_company_never_sees_anothers_contact_or_settings(): void
    {
        $this->branch();
        $other = Organization::factory()->equipmentRental()->create(['slug' => 'obca', 'owner_id' => User::factory()]);
        $this->branch(['phone' => '900 900 900'], $other);
        $this->setting($other, 'contact_bar.enabled', false);

        $own = $this->chrome();

        // Same request and the same LocationContext on purpose: both keep their answers per company.
        request()->attributes->set('tenant', $other);
        $foreign = ContactChrome::current();

        $this->assertSame('tel:600100200', $own->phoneHref);
        $this->assertCount(1, $own->branches);
        $this->assertSame(['tel:900900900'], array_column($foreign->branches, 'phoneHref'));
        $this->assertTrue($own->showBar);
        $this->assertSame('tel:900900900', $foreign->phoneHref);
        $this->assertFalse($foreign->showBar);

        request()->attributes->set('tenant', $this->org);
        $this->assertSame($own, ContactChrome::current());
    }

    public function test_a_second_call_in_the_same_request_asks_the_database_nothing(): void
    {
        $this->branch();
        $second = $this->branch(['name' => 'Port']);
        session(['selected_location_id' => $second->id]);
        $this->onRoute('home');

        $first = ContactChrome::current();

        DB::enableQueryLog();

        $this->assertSame($first, ContactChrome::current());
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_page_with_a_selected_branch_reads_the_branches_once(): void
    {
        config(['app.domain' => 'registro.local']);
        $this->branch();
        $second = $this->branch(['name' => 'Port', 'sort_order' => 2, 'phone' => '700 100 200']);
        Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Kontakt',
            'slug' => 'napisz',
            'published_at' => now()->subDay(),
        ]);
        request()->attributes->remove('tenant');
        app()->forgetScopedInstances();

        DB::enableQueryLog();

        $this->withSession(['selected_location_id' => $second->id])
            ->get('http://pasek.registro.local/napisz')
            ->assertOk()
            ->assertSee('tel:700100200', false);

        $queries = array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $query): bool => preg_match('/from ["`]locations["`]/', $query) === 1,
        ));

        $this->assertCount(1, $queries, implode("\n", $queries));
    }
}
