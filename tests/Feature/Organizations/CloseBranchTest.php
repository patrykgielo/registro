<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Actions\Inventory\BranchOpenMatters;
use App\Actions\Inventory\CloseBranch;
use App\Actions\Inventory\MoveBranchEquipment;
use App\Enums\RentalStatus;
use App\Enums\ServiceUnitStatus;
use App\Exceptions\BranchClosedException;
use App\Exceptions\BranchClosingException;
use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Filament\Resources\ServiceResource\RelationManagers\LocationStocksRelationManager;
use App\Filament\Support\PanelBranches;
use App\Models\Location;
use App\Models\Rental;
use App\Models\ServiceLocationStock;
use App\Support\ContentGridResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Organizations\Concerns\BuildsBranches;
use Tests\TestCase;

class CloseBranchTest extends TestCase
{
    use BuildsBranches;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCompany();
    }

    private function closer(): CloseBranch
    {
        return app(CloseBranch::class);
    }

    public function test_an_empty_switched_off_branch_closes(): void
    {
        $this->assertTrue($this->closer()->close($this->admin, $this->south));

        $this->assertNotNull($this->south->refresh()->closed_at);
        $this->assertFalse($this->south->is_active);
    }

    public function test_closing_twice_keeps_the_first_date(): void
    {
        $this->closer()->close($this->admin, $this->south);
        $first = $this->south->refresh()->closed_at;

        $this->travel(1)->days();

        $this->assertFalse($this->closer()->close($this->admin, $this->south));
        $this->assertTrue($first->equalTo($this->south->refresh()->closed_at));
    }

    public function test_finished_business_does_not_block(): void
    {
        $this->order('completed', $this->south, $this->south);
        $this->order('cancelled', $this->south);
        $this->rental('returned', $this->south);
        $this->rental('cancelled', $this->south);

        $product = $this->product('Stary');
        $this->unit($product, $this->south, 'S1', ServiceUnitStatus::Retired);

        $this->assertTrue($this->closer()->close($this->admin, $this->south));
        $this->assertSame(1, $this->unitsAt($product, $this->south));
    }

    public function test_open_matters_are_counted_per_branch(): void
    {
        $this->order('pendingPayment', $this->south, $this->south);
        $this->order('paid', $this->south);
        $this->order('confirmed', $this->north, $this->south);
        $this->order('inProgress', $this->north);
        $this->order('confirmed', null);
        $this->order('completed', null);
        $this->rental('active', $this->south);
        $this->rental('confirmed', $this->north);

        $matters = BranchOpenMatters::of($this->south);

        $this->assertSame([3, 1, 1], [$matters->orders, $matters->rentals, $matters->ordersWithoutBranch]);
    }

    public function test_orders_without_a_branch_do_not_block(): void
    {
        $this->order('confirmed', null);

        $this->assertTrue($this->closer()->close($this->admin, $this->south));
    }

    public function test_the_refusal_says_what_is_in_the_way(): void
    {
        $this->order('confirmed', $this->south);
        $this->rental('confirmed', $this->south);

        $this->assertRefused('zamówienia: 1, wypożyczenia: 1', $this->south);

        $this->assertNull($this->south->refresh()->closed_at);
    }

    public function test_equipment_to_decide_blocks(): void
    {
        $typed = $this->product('Liczba');
        $this->typed($typed, $this->south, 1);
        $serviced = $this->product('Serwis');
        $this->unit($serviced, $this->south, 'S1', ServiceUnitStatus::Maintenance);

        $this->assertRefused('Sprzęt do decyzji: 2', $this->south);
    }

    public function test_an_active_or_primary_branch_does_not_close(): void
    {
        $this->assertRefused('wstrzymaj', $this->north);
        $this->assertRefused('głównego', $this->main);

        $this->assertNull($this->north->refresh()->closed_at);
        $this->assertNull($this->main->refresh()->closed_at);
    }

    public function test_the_blocker_says_only_what_applies(): void
    {
        $primary = (string) CloseBranch::structuralBlocker($this->main);
        $this->assertStringContainsString('Oddziału głównego nie zamkniesz', $primary);
        $this->assertStringNotContainsString('aktywnego', $primary);

        $this->main->update(['is_active' => false]);
        $this->assertStringContainsString('Ostatniego aktywnego', (string) CloseBranch::structuralBlocker($this->north->refresh()));
        $this->assertNull(CloseBranch::structuralBlocker($this->south));

        $this->main->update(['is_active' => true]);
        $this->markClosed($this->north);
        $this->markClosed($this->south);
        $this->assertSame(
            'To jedyny oddział firmy, więc nie można go zamknąć.',
            CloseBranch::structuralBlocker($this->main->refresh()),
        );
    }

    public function test_pausing_switches_the_branch_off(): void
    {
        $this->closer()->pause($this->admin, $this->north);

        $this->assertFalse($this->north->refresh()->is_active);
    }

    public function test_only_the_companys_admin_may_close_pause_or_reopen(): void
    {
        $staff = $this->member('staff');

        foreach ([
            fn () => $this->closer()->close($staff, $this->south),
            fn () => $this->closer()->pause($staff, $this->north),
            fn () => $this->closer()->reopen($staff, $this->south),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('An employee without the role was let through.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertTrue($this->closer()->close($this->member('super-admin'), $this->south));
    }

    public function test_reopening_gives_a_switched_off_empty_branch(): void
    {
        $this->closer()->close($this->admin, $this->south);

        $this->assertTrue($this->closer()->reopen($this->admin, $this->south));

        $this->south->refresh();
        $this->assertNull($this->south->closed_at);
        $this->assertFalse($this->south->is_active);
        $this->assertFalse($this->closer()->reopen($this->admin, $this->south));
    }

    public function test_a_closed_branch_cannot_be_switched_on_or_made_primary(): void
    {
        $stale = Location::query()->findOrFail($this->south->id);
        $this->closer()->close($this->admin, $this->south);

        foreach ([
            fn () => $this->south->refresh()->update(['is_active' => true]),
            fn () => $stale->update(['is_active' => true]),
            fn () => Location::promoteToPrimary($this->south->refresh()),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A closed branch was switched on or promoted.');
            } catch (BranchClosedException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->south->refresh();
        $this->assertFalse($this->south->is_active);
        $this->assertFalse($this->south->isPrimary());
        $this->assertTrue($this->main->refresh()->isPrimary());
    }

    public function test_no_unit_enters_a_closed_branch(): void
    {
        $product = $this->product('Pompa');
        $retired = $this->unit($product, $this->south, 'R1', ServiceUnitStatus::Retired);
        $outside = $this->unit($product, $this->north, 'N1');
        $this->closer()->close($this->admin, $this->south);

        $this->assertBlocked(fn () => $this->unit($product, $this->south, 'NEW'));
        $this->assertBlocked(fn () => $this->unit($product, $this->south, 'NEW2', ServiceUnitStatus::Retired));
        $this->assertBlocked(fn () => $outside->refresh()->update(['location_id' => $this->south->id]));
        $this->assertBlocked(fn () => $retired->refresh()->update(['status' => ServiceUnitStatus::Available]));

        $this->assertSame(1, $this->unitsAt($product, $this->south));
        $this->assertSame(1, $this->total($product));

        // A retired unit keeps its history and can still be described.
        $retired->refresh()->update(['notes' => 'sprzedany']);
        $this->assertSame('sprzedany', $retired->refresh()->notes);
    }

    public function test_no_stock_enters_a_closed_branch(): void
    {
        $product = $this->product('Wózek');
        $this->typed($product, $this->south, 0);
        $this->closer()->close($this->admin, $this->south);

        $row = ServiceLocationStock::query()->where('service_id', $product->id)->where('location_id', $this->south->id)->sole();
        $this->assertBlocked(fn () => $row->update(['quantity' => 3]));

        $other = $this->product('Drugi wózek');
        $this->assertBlocked(fn () => $this->typed($other, $this->south, 1));

        $this->assertSame(0, $this->stockAt($product, $this->south));
        $this->assertSame(0, ServiceLocationStock::query()->where('service_id', $other->id)->where('quantity', '>', 0)->count());
    }

    public function test_no_rental_enters_a_closed_branch(): void
    {
        $finished = $this->rental('returned', $this->south);
        $cancelled = $this->rental('cancelled', $this->south);
        $elsewhere = $this->rental('confirmed', $this->north);
        $this->closer()->close($this->admin, $this->south);
        $before = Rental::query()->count();

        $this->assertBlocked(fn () => $this->rental('confirmed', $this->south));
        $this->assertBlocked(fn () => $this->rental('returned', $this->south));
        $this->assertBlocked(fn () => $elsewhere->refresh()->update(['location_id' => $this->south->id]));
        $this->assertBlocked(fn () => $cancelled->refresh()->update(['status' => RentalStatus::Confirmed]));

        $this->assertSame($before, Rental::query()->count());

        // An old rental of the branch can still be edited.
        $finished->refresh()->update(['notes' => 'dopisane']);
        $this->assertSame('dopisane', $finished->refresh()->notes);
    }

    public function test_a_closed_branch_is_named_as_closed_in_orders_and_rentals(): void
    {
        $this->markClosed($this->south);

        $names = (new PanelBranches)->names();

        $this->assertSame('Południe (zamknięty)', $names[$this->south->id]);
        $this->assertSame('Północ', $names[$this->north->id]);
    }

    public function test_a_closed_branch_is_not_on_the_website(): void
    {
        $this->closer()->close($this->admin, $this->south);

        $this->assertFalse(ContentGridResolver::isVisible('locations', $this->south->refresh()));
        $this->assertNotContains($this->south->id, Location::query()->active()->pluck('id')->all());
    }

    public function test_a_product_form_opened_before_the_closing_writes_nothing_back(): void
    {
        $this->north->update(['is_active' => false]);
        $product = $this->product('Taczka');
        $this->typed($product, $this->main, 6);
        $this->typed($product, $this->south, 4);

        $form = Livewire::test(EditService::class, ['record' => $product->getRouteKey()]);

        app(MoveBranchEquipment::class)->withdraw($this->admin, $this->south, $product->id);
        $this->closer()->close($this->admin, $this->south);

        $form->call('save')->assertHasNoFormErrors();

        $this->assertSame(6, $this->total($product));
        $this->assertSame(6, $this->stockAt($product, $this->main));
    }

    public function test_after_closing_the_quantity_is_still_changed_in_the_stock_tab(): void
    {
        $this->north->update(['is_active' => false]);
        $product = $this->product('Taczka');
        $this->typed($product, $this->main, 6);
        $this->typed($product, $this->south, 4);
        app(MoveBranchEquipment::class)->withdraw($this->admin, $this->south, $product->id);
        $this->closer()->close($this->admin, $this->south);

        $row = ServiceLocationStock::query()->where('service_id', $product->id)->where('location_id', $this->main->id)->sole();

        Livewire::test(LocationStocksRelationManager::class, ['ownerRecord' => $product->refresh(), 'pageClass' => EditService::class])
            ->call('updateTableColumnState', 'quantity', (string) $row->id, 8);

        $this->assertSame(8, $this->stockAt($product, $this->main));
        $this->assertSame(8, $this->total($product));
    }

    public function test_a_unit_of_a_closed_branch_can_be_retired_and_described_but_not_revived(): void
    {
        $product = $this->product('Agregat');
        $unit = $this->unit($product, $this->south, 'H1');
        $this->markClosed($this->south);

        $unit->refresh()->update(['status' => ServiceUnitStatus::Retired]);
        $unit->refresh()->update(['notes' => 'spisany']);

        $this->assertSame('spisany', $unit->refresh()->notes);
        $this->assertSame(ServiceUnitStatus::Retired, $unit->status);

        $this->expectException(BranchClosedException::class);
        $unit->update(['status' => ServiceUnitStatus::Available]);
    }

    private function assertRefused(string $needle, Location $branch): void
    {
        try {
            $this->closer()->close($this->admin, $branch);
            $this->fail('Closing was not refused.');
        } catch (BranchClosingException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    private function assertBlocked(callable $write): void
    {
        try {
            $write();
            $this->fail('Something entered a closed branch.');
        } catch (BranchClosedException) {
            $this->addToAssertionCount(1);
        }
    }
}
