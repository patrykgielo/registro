<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Organization;
use App\Models\Promotion;
use App\Models\Service;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * promotion_service: which products a promotion covers (offer phase 1, step 1.1).
 */
class PromotionServiceRelationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        session(['tenant_id' => $this->org->id]);
    }

    private function product(?Organization $org = null): Service
    {
        return Service::factory()->itemRental()->create([
            'organization_id' => ($org ?? $this->org)->id,
            'rental_category_id' => null,
        ]);
    }

    private function promotion(?Organization $org = null): Promotion
    {
        return Promotion::factory()->create(['organization_id' => ($org ?? $this->org)->id]);
    }

    public function test_the_relation_works_in_both_directions(): void
    {
        $service = $this->product();
        $promotion = $this->promotion();
        $promotion->services()->attach($service->id);

        $this->assertSame([$service->id], $promotion->services()->pluck('services.id')->all());
        $this->assertSame([$promotion->id], $service->promotions()->pluck('promotions.id')->all());
    }

    public function test_deleting_a_service_removes_its_pivot_rows_but_not_the_promotion(): void
    {
        $service = $this->product();
        $other = $this->product();
        $promotion = $this->promotion();
        $promotion->services()->attach([$service->id, $other->id]);

        $service->delete();

        $this->assertDatabaseHas('promotions', ['id' => $promotion->id]);
        $this->assertDatabaseMissing('promotion_service', ['service_id' => $service->id]);
        $this->assertDatabaseHas('promotion_service', ['promotion_id' => $promotion->id, 'service_id' => $other->id]);
    }

    public function test_deleting_a_promotion_removes_its_pivot_rows_but_not_the_products(): void
    {
        $service = $this->product();
        $promotion = $this->promotion();
        $promotion->services()->attach($service->id);

        $promotion->delete();

        $this->assertDatabaseHas('services', ['id' => $service->id]);
        $this->assertDatabaseCount('promotion_service', 0);
    }

    public function test_a_product_cannot_be_attached_twice_to_the_same_promotion(): void
    {
        $service = $this->product();
        $promotion = $this->promotion();
        $promotion->services()->attach($service->id);

        $this->expectException(QueryException::class);

        $promotion->services()->attach($service->id);
    }

    public function test_the_relation_does_not_return_another_tenants_product_linked_with_raw_sql(): void
    {
        $mine = $this->product();
        $foreignOrg = Organization::factory()->create();
        $foreign = $this->product($foreignOrg);
        $promotion = $this->promotion();

        // Bypasses every guard on purpose: the data layer must not hand a foreign product back.
        DB::table('promotion_service')->insert([
            ['promotion_id' => $promotion->id, 'service_id' => $mine->id],
            ['promotion_id' => $promotion->id, 'service_id' => $foreign->id],
        ]);

        $this->assertSame([$mine->id], $promotion->services()->pluck('services.id')->all());
    }

    public function test_factory_states_describe_the_promotion_window(): void
    {
        $this->assertTrue($this->promotion()->isActiveAndValid(), 'the default is switched on, no limits');

        $active = Promotion::factory()->active()->create(['organization_id' => $this->org->id]);
        $this->assertTrue($active->isActiveAndValid());

        $inactive = Promotion::factory()->inactive()->create(['organization_id' => $this->org->id]);
        $this->assertFalse($inactive->active);
        $this->assertFalse($inactive->isActiveAndValid());

        $expired = Promotion::factory()->expired()->create(['organization_id' => $this->org->id]);
        $this->assertTrue($expired->active);
        $this->assertTrue($expired->valid_until->isPast());
        $this->assertFalse($expired->isActiveAndValid());

        $upcoming = Promotion::factory()->upcoming()->create(['organization_id' => $this->org->id]);
        $this->assertTrue($upcoming->active);
        $this->assertTrue($upcoming->valid_from->isFuture());
        $this->assertFalse($upcoming->isActiveAndValid());
    }

    public function test_factory_for_services_attaches_the_products(): void
    {
        $a = $this->product();
        $b = $this->product();

        $promotion = Promotion::factory()
            ->forServices($a, $b)
            ->create(['organization_id' => $this->org->id]);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $promotion->services()->pluck('services.id')->all());
    }
}
