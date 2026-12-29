<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Storefront;

use App\Models\Location;
use App\Support\Storefront\BranchRoute;
use Tests\TestCase;

class BranchRouteTest extends TestCase
{
    private function branch(array $attributes): Location
    {
        return (new Location)->forceFill($attributes + [
            'street' => 'Leśna', 'building' => '7', 'postal_code' => '30-001', 'city' => 'Kraków',
        ]);
    }

    public function test_coordinates_win_over_the_address_and_lose_their_trailing_zeros(): void
    {
        $this->assertSame(
            'https://www.google.com/maps/dir/?api=1&destination=52.2297%2C21',
            BranchRoute::url($this->branch(['latitude' => '52.22970000', 'longitude' => '21.00000000'])),
        );
        $this->assertSame(
            'https://www.google.com/maps/dir/?api=1&destination=0%2C-70.5',
            BranchRoute::url($this->branch(['latitude' => 0, 'longitude' => -70.5])),
        );
    }

    public function test_one_coordinate_is_not_a_position(): void
    {
        $this->assertSame(
            'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode('Leśna 7, 30-001 Kraków'),
            BranchRoute::url($this->branch(['latitude' => '52.22970000', 'longitude' => null])),
        );
    }

    public function test_without_coordinates_and_address_there_is_no_link(): void
    {
        $this->assertNull(BranchRoute::url($this->branch(['street' => null, 'building' => null, 'postal_code' => null, 'city' => null])));
    }
}
