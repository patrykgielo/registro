<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ServiceResource\Pages\ListServices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The product table's "Podgląd" action links through Service::publicUrl(), which reads the category
 * (offer phase 3). The table eager-loads it, so listing more products must not run more queries.
 * A ratio, not a number: 2 products against 8, each in a category of its own (the worst case for a lazy load).
 */
class ServiceResourceListQueryCountTest extends TestCase
{
    use RefreshDatabase, ServiceFormTestSupport;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpServiceFormTenant();
    }

    private function addProducts(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->n++;
            $this->rentalService([
                'slug' => "p{$this->n}", 'name' => "P{$this->n}", 'sort_order' => $this->n,
                'rental_category_id' => $this->category("Kategoria {$this->n}")->id,
            ]);
        }
    }

    private function queriesForTheList(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListServices::class)->assertSuccessful();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    public function test_the_product_table_does_not_query_a_category_per_row(): void
    {
        $this->addProducts(2);
        $this->queriesForTheList(); // warm-up: permissions, settings
        $few = $this->queriesForTheList();

        $this->addProducts(4); // the category factory has 8 unique names; the default one is the 7th

        $this->assertSame($few, $this->queriesForTheList());
    }
}
