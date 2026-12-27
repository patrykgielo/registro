<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\ServiceType;
use App\Filament\Resources\ServiceResource\Pages\CreateService;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ratings, review counts and "booked N times this week" are numbers nobody measures: the product form
 * must not invite the seller to type them, and saving a product must not touch what is already stored.
 * (The columns stay - removing them is a separate decision.)
 */
class ServiceFormNoManualSocialProofTest extends TestCase
{
    use RefreshDatabase, ServiceFormTestSupport;

    private const REMOVED = ['average_rating', 'total_reviews', 'booking_count_week'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpServiceFormTenant();
        $this->addLocation();
    }

    public function test_the_form_has_no_rating_or_booking_counter_field_but_keeps_the_featured_toggle(): void
    {
        $fields = $this->formFieldInventory()['all'];

        foreach (self::REMOVED as $field) {
            $this->assertNotContains($field, $fields, "`{$field}` must not be a form field");
        }

        $this->assertContains('is_popular', $fields);
    }

    public function test_saving_a_product_leaves_stored_counters_untouched(): void
    {
        $service = $this->rentalService(['booking_count_week' => 7, 'total_reviews' => 3, 'average_rating' => 4.2]);

        $this->saveUnchanged($service);

        $fresh = $this->reload($service);
        $this->assertSame(7, $fresh->booking_count_week);
        $this->assertSame(3, $fresh->total_reviews);
        $this->assertSame('4.2', $fresh->average_rating);
    }

    public function test_creating_a_product_stores_the_database_defaults(): void
    {
        Livewire::test(CreateService::class)
            ->fillForm([
                'service_type' => ServiceType::ItemRental->value,
                'name' => 'Bez ocen',
                'slug' => 'bez-ocen',
                'price_per_day' => 10,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $service = Service::withoutGlobalScopes()->where('slug', 'bez-ocen')->firstOrFail();

        $this->assertSame(0, $service->booking_count_week);
        $this->assertSame(0, $service->total_reviews);
        $this->assertSame('0.0', $service->average_rating);
    }
}
