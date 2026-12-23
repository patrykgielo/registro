<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * A product tile shows no number nobody measured ("Zarezerwowano N razy", star ratings), and the
 * seller's own pick is labelled for what it is: "Polecane", not "Najpopularniejsze".
 */
class ProductCardHonestyTest extends TestCase
{
    use RefreshDatabase;

    private function render(Service $service): string
    {
        return Blade::render('<x-product-card :service="$service" />', ['service' => $service]);
    }

    public function test_a_hand_typed_booking_counter_is_not_rendered(): void
    {
        $service = Service::factory()->create(['booking_count_week' => 24, 'total_reviews' => 156, 'average_rating' => 4.9, 'price' => 200, 'description' => null]);

        $html = $this->render($service);

        $this->assertStringNotContainsString('Zarezerwowano', $html);
        $this->assertStringNotContainsString('156', $html);
        $this->assertStringNotContainsString('4.9', $html);
    }

    public function test_the_sellers_pick_is_labelled_featured(): void
    {
        $html = $this->render(Service::factory()->create(['is_popular' => true]));

        $this->assertStringContainsString('Polecane', $html);
        $this->assertStringNotContainsString('Najpopularniejsze', $html);
    }

    public function test_the_featured_badge_follows_the_locale(): void
    {
        app()->setLocale('en');

        $html = $this->render(Service::factory()->create(['is_popular' => true]));

        $this->assertStringContainsString('Featured', $html);
        $this->assertStringNotContainsString('Most popular', $html);
    }

    public function test_a_service_that_is_not_picked_has_no_badge(): void
    {
        $html = $this->render(Service::factory()->create(['is_popular' => false]));

        $this->assertStringNotContainsString('Polecane', $html);
        $this->assertStringNotContainsString('product-card__badge', $html);
    }
}
