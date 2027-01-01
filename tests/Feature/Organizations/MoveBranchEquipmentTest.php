<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Actions\Inventory\BranchEquipment;
use App\Actions\Inventory\MoveBranchEquipment;
use App\Enums\ServiceUnitStatus;
use App\Exceptions\BranchClosingException;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\ServiceUnit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Organizations\Concerns\BuildsBranches;
use Tests\TestCase;

class MoveBranchEquipmentTest extends TestCase
{
    use BuildsBranches;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCompany();
    }

    private function mover(): MoveBranchEquipment
    {
        return app(MoveBranchEquipment::class);
    }

    public static function layouts(): array
    {
        return [
            'units into units' => [true, true],
            'units into a typed number' => [true, false],
            'a typed number into units' => [false, true],
            'a typed number into a typed number' => [false, false],
        ];
    }

    #[DataProvider('layouts')]
    public function test_the_numbers_agree_after_a_move(bool $sourceHasUnits, bool $targetHasUnits): void
    {
        $product = $this->product('Zagęszczarka');

        if ($sourceHasUnits) {
            $this->unit($product, $this->south, 'A1');
            $this->unit($product, $this->south, 'A2');
        } else {
            $this->typed($product, $this->south, 2);
        }

        if ($targetHasUnits) {
            $this->unit($product, $this->north, 'B1');
            $this->unit($product, $this->north, 'B2');
            $this->unit($product, $this->north, 'B3');
        } else {
            $this->typed($product, $this->north, 3);
        }

        $this->assertSame(5, $this->total($product));

        $this->assertTrue($this->mover()->move($this->admin, $this->south, $product->id, $this->north->id));

        $this->assertSame(5, $this->stockAt($product, $this->north));
        $this->assertSame(0, $this->stockAt($product, $this->south));
        $this->assertSame(0, $this->unitsAt($product, $this->south));
        $this->assertSame(5, $this->total($product));
        $this->assertSame(
            ($sourceHasUnits || $targetHasUnits) ? 5 : 0,
            $this->unitsAt($product, $this->north, ServiceUnitStatus::Available),
        );

        $numbers = ServiceUnit::query()
            ->where('service_id', $product->id)
            ->whereNotNull('identifier')
            ->pluck('identifier')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            [...($sourceHasUnits ? ['A1', 'A2'] : []), ...($targetHasUnits ? ['B1', 'B2', 'B3'] : [])],
            $numbers,
        );
    }

    #[DataProvider('layouts')]
    public function test_a_second_move_of_the_same_product_does_nothing(bool $sourceHasUnits, bool $targetHasUnits): void
    {
        $product = $this->product('Agregat');
        $sourceHasUnits ? $this->unit($product, $this->south, 'A1') : $this->typed($product, $this->south, 1);
        $targetHasUnits ? $this->unit($product, $this->north, 'B1') : $this->typed($product, $this->north, 1);

        $this->assertTrue($this->mover()->move($this->admin, $this->south, $product->id, $this->north->id));
        $this->assertFalse($this->mover()->move($this->admin, $this->south, $product->id, $this->north->id));
        $this->assertFalse($this->mover()->move($this->admin, $this->south, $product->id, $this->main->id));
        $this->assertFalse($this->mover()->withdraw($this->admin, $this->south, $product->id));

        $this->assertSame(2, $this->total($product));
        $this->assertSame(2, $this->stockAt($product, $this->north));
        $this->assertSame(0, $this->stockAt($product, $this->main));
    }

    public function test_units_travel_with_their_status_and_retired_ones_stay(): void
    {
        $product = $this->product('Niwelator');
        $this->unit($product, $this->south, 'W1');
        $this->unit($product, $this->south, 'W2', ServiceUnitStatus::Maintenance);
        $this->unit($product, $this->south, 'W3', ServiceUnitStatus::InTransit);
        $old = $this->unit($product, $this->south, 'W4', ServiceUnitStatus::Retired);

        $this->mover()->move($this->admin, $this->south, $product->id, $this->north->id);

        $this->assertSame(1, $this->unitsAt($product, $this->north, ServiceUnitStatus::Available));
        $this->assertSame(1, $this->unitsAt($product, $this->north, ServiceUnitStatus::Maintenance));
        $this->assertSame(1, $this->unitsAt($product, $this->north, ServiceUnitStatus::InTransit));
        $this->assertSame($this->south->id, $old->refresh()->location_id);
        $this->assertSame('W4', $old->identifier);
        $this->assertSame(1, $this->total($product));
        $this->assertSame(1, $this->stockAt($product, $this->north));
    }

    public function test_a_moved_unit_leaves_a_change_history(): void
    {
        $product = $this->product('Piła');
        $unit = $this->unit($product, $this->south, 'P1');

        $this->mover()->move($this->admin, $this->south, $product->id, $this->north->id);

        $entry = AuditLog::query()
            ->where('auditable_type', ServiceUnit::class)
            ->where('auditable_id', $unit->id)
            ->where('event', 'updated')
            ->sole();

        $this->assertEquals($this->north->id, $entry->new_values['location_id']);
        $this->assertEquals($this->admin->id, $entry->user_id);
    }

    public function test_withdrawing_units_retires_them_and_deletes_nothing(): void
    {
        $product = $this->product('Wiertnica');
        $this->unit($product, $this->south, 'X1');
        $this->unit($product, $this->south, 'X2');
        $this->unit($product, $this->south, 'X3', ServiceUnitStatus::Maintenance);
        $this->unit($product, $this->north, 'Y1');

        $this->assertTrue($this->mover()->withdraw($this->admin, $this->south, $product->id));

        $this->assertSame(3, $this->unitsAt($product, $this->south, ServiceUnitStatus::Retired));
        $this->assertSame(0, $this->stockAt($product, $this->south));
        $this->assertSame(1, $this->total($product));
        $this->assertFalse($this->mover()->withdraw($this->admin, $this->south, $product->id));
    }

    public function test_withdrawing_a_typed_number_empties_the_branch(): void
    {
        $product = $this->product('Rusztowanie');
        $this->typed($product, $this->south, 4);
        $this->typed($product, $this->north, 6);

        $this->assertTrue($this->mover()->withdraw($this->admin, $this->south, $product->id));

        $this->assertSame(0, $this->stockAt($product, $this->south));
        $this->assertSame(6, $this->stockAt($product, $this->north));
        $this->assertSame(6, $this->total($product));
    }

    public function test_equipment_to_decide_counts_pieces_and_skips_retired_units(): void
    {
        $withUnits = $this->product('A z egzemplarzami');
        $this->unit($withUnits, $this->south, 'A1');
        $this->unit($withUnits, $this->south, 'A2', ServiceUnitStatus::Maintenance);
        $this->unit($withUnits, $this->south, 'A3', ServiceUnitStatus::Retired);

        $typed = $this->product('B z liczbą');
        $this->typed($typed, $this->south, 7);

        $onlyRetired = $this->product('C wycofany');
        $this->unit($onlyRetired, $this->south, 'C1', ServiceUnitStatus::Retired);

        $elsewhere = $this->product('D gdzie indziej');
        $this->typed($elsewhere, $this->north, 2);
        $this->typed($elsewhere, $this->south, 0);

        $this->assertSame(
            [
                ['id' => $withUnits->id, 'name' => 'A z egzemplarzami', 'pieces' => 2, 'units' => 2, 'maintenance' => 1, 'in_transit' => 0],
                ['id' => $typed->id, 'name' => 'B z liczbą', 'pieces' => 7, 'units' => 0, 'maintenance' => 0, 'in_transit' => 0],
            ],
            BranchEquipment::of($this->south)->all(),
        );
    }

    /** @return array<string, array{string}> */
    public static function runningThings(): array
    {
        return [
            'an order picked up there' => ['order-pickup'],
            'an order with an item from there' => ['order-item'],
            'a rental' => ['rental'],
        ];
    }

    #[DataProvider('runningThings')]
    public function test_nothing_moves_while_something_is_unfinished(string $what): void
    {
        $product = $this->product('Młot');
        $this->typed($product, $this->south, 2);

        match ($what) {
            'order-pickup' => $this->order('confirmed', $this->south),
            'order-item' => $this->order('confirmed', $this->north, $this->south),
            'rental' => $this->rental('confirmed', $this->south),
        };

        $this->assertRefused(fn () => $this->mover()->move($this->admin, $this->south, $product->id, $this->north->id));
        $this->assertRefused(fn () => $this->mover()->withdraw($this->admin, $this->south, $product->id));

        $this->assertSame(2, $this->stockAt($product, $this->south));
        $this->assertSame(2, $this->total($product));
    }

    public function test_the_target_must_be_another_open_active_branch_of_the_company(): void
    {
        $product = $this->product('Myjka');
        $this->unit($product, $this->south, 'M1');

        $off = $this->branch('Wyłączony', ['is_active' => false]);
        $closed = $this->markClosed($this->branch('Zamknięty'));
        $foreignOrg = Organization::factory()->equipmentRental()->create();
        $foreign = $this->branch('Cudzy', [], $foreignOrg);

        foreach ([$this->south->id, $off->id, $closed->id, $foreign->id, 999999] as $targetId) {
            $this->assertRefused(fn () => $this->mover()->move($this->admin, $this->south, $product->id, $targetId));
        }

        $this->assertSame(1, $this->unitsAt($product, $this->south));
    }

    public function test_the_source_must_be_switched_off_not_primary_and_not_closed(): void
    {
        $product = $this->product('Dmuchawa');
        $this->typed($product, $this->north, 1);
        $this->typed($product, $this->main, 1);

        $this->assertRefused(fn () => $this->mover()->move($this->admin, $this->north, $product->id, $this->main->id));
        $this->assertRefused(fn () => $this->mover()->move($this->admin, $this->main, $product->id, $this->north->id));

        $this->markClosed($this->south);
        $this->assertRefused(fn () => $this->mover()->withdraw($this->admin, $this->south, $product->id));

        $this->assertSame(2, $this->total($product));
    }

    public function test_another_companys_product_cannot_be_moved(): void
    {
        $foreignOrg = Organization::factory()->equipmentRental()->create();
        $foreignBranch = $this->branch('Cudzy', [], $foreignOrg);
        $foreignProduct = $this->product('Cudzy sprzęt', $foreignOrg);
        $this->typed($foreignProduct, $foreignBranch, 3);

        $this->assertRefused(fn () => $this->mover()->move($this->admin, $this->south, $foreignProduct->id, $this->north->id));
        $this->assertRefused(fn () => $this->mover()->withdraw($this->admin, $this->south, $foreignProduct->id));

        $this->assertSame(3, $this->total($foreignProduct));
    }

    public function test_another_companys_branch_cannot_be_the_source(): void
    {
        $foreignOrg = Organization::factory()->equipmentRental()->create();
        $this->branch('Cudzy główny', [], $foreignOrg);
        $foreignBranch = $this->branch('Cudzy', ['is_active' => false], $foreignOrg);
        $foreignProduct = $this->product('Cudzy sprzęt', $foreignOrg);
        $this->typed($foreignProduct, $foreignBranch, 3);

        $this->expectException(AuthorizationException::class);

        $this->mover()->withdraw($this->admin, $foreignBranch, $foreignProduct->id);
    }

    public function test_an_employee_without_the_role_cannot_move(): void
    {
        $product = $this->product('Nagrzewnica');
        $this->typed($product, $this->south, 1);

        $this->expectException(AuthorizationException::class);

        $this->mover()->move($this->member('staff'), $this->south, $product->id, $this->north->id);
    }

    private function assertRefused(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('The move was not refused.');
        } catch (BranchClosingException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }
}
