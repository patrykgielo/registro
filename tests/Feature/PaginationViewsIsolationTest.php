<?php

namespace Tests\Feature;

use Illuminate\Pagination\Paginator;
use PHPUnit\Framework\Attributes\Depends;
use Tests\TestCase;

/**
 * Guards the pagination view reset in Tests\TestCase::setUp(). The second test depends
 * on the first, so it meets a dirty static whatever order the test files run in.
 */
class PaginationViewsIsolationTest extends TestCase
{
    public function test_a_test_leaves_livewires_pagination_views_behind(): void
    {
        // What an aborted Livewire request with a paginated component leaves behind.
        Paginator::defaultView('livewire::tailwind');
        Paginator::defaultSimpleView('livewire::simple-tailwind');

        $this->assertSame('livewire::tailwind', Paginator::$defaultView);
    }

    #[Depends('test_a_test_leaves_livewires_pagination_views_behind')]
    public function test_the_next_test_starts_with_the_frameworks_pagination_views(): void
    {
        $this->assertSame('pagination::tailwind', Paginator::$defaultView);
        $this->assertSame('pagination::simple-tailwind', Paginator::$defaultSimpleView);
    }
}
