<?php

declare(strict_types=1);

namespace Tests\Feature\Contact;

use App\Models\Location;
use App\Support\Storefront\ContactChrome;
use App\Support\Storefront\ContactDetails;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Inquiries\CreatesInquiryTenants;
use Tests\TestCase;

/** Package 6D: the branch data the cards and the contact chrome share. */
class BranchCardDataTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.tenant_slug' => null]);
        app()->setLocale('pl');
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'Europe/Warsaw'));
    }

    private function actingFor(string $slug): \App\Models\Organization
    {
        $organization = $this->organization($slug);
        request()->attributes->set('tenant', $organization);
        app()->forgetScopedInstances();

        return $organization;
    }

    public function test_the_contact_of_a_branch_carries_its_upcoming_exceptions(): void
    {
        $organization = $this->actingFor('oddzialy');
        Location::factory()->create([
            'organization_id' => $organization->id, 'phone' => '600 100 200',
            'opening_exceptions' => [['date' => '2027-01-01', 'hours' => null, 'reason' => 'Nowy Rok']],
        ]);

        $this->assertSame(
            [['date' => 'pt. 1 stycznia', 'reason' => 'Nowy Rok', 'hours' => 'Zamknięte', 'closed' => true]],
            ContactDetails::current()?->upcoming,
        );
    }

    public function test_company_data_has_no_upcoming_exceptions(): void
    {
        $organization = $this->actingFor('firma');
        $this->setting($organization, 'contact.phone', '500 100 200');

        $this->assertSame([], ContactDetails::current()?->upcoming);
    }

    public function test_the_bar_routes_to_the_coordinates_of_a_branch(): void
    {
        $organization = $this->actingFor('trasa');
        Location::factory()->create([
            'organization_id' => $organization->id, 'street' => null, 'building' => null, 'postal_code' => null, 'city' => null,
            'latitude' => 52.2297, 'longitude' => 21.0122,
        ]);

        $branch = ContactChrome::current()->branches[0];

        $this->assertSame('https://www.google.com/maps/dir/?api=1&destination=52.2297%2C21.0122', $branch->routeUrl);
        $this->assertTrue($branch->hasPanel);
    }
}
