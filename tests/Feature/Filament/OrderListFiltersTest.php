<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Support\PanelBranches;
use App\Models\Location;
use App\Models\Order;
use App\Models\Organization;
use App\Models\User;
use App\Services\TenantObligationService;
use App\StateMachines\OrderStatusStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The panel's order list: choosing several statuses at once, narrowing to a branch, and the ready
 * link that sets both; and the branch named on the order's own pages.
 */
class OrderListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private const FINISHED = ['completed', 'cancelled', 'refunded'];

    private Organization $org;

    private Location $krakow;

    private Location $gdansk;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super-admin', 'admin', 'staff'] as $name) {
            Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->org = Organization::factory()->equipmentRental()->create();
        session(['tenant_id' => $this->org->id]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);
        $this->actingAs($admin);

        $this->krakow = $this->branch('Oddział Kraków');
        $this->gdansk = $this->branch('Oddział Gdańsk');
    }

    private function branch(string $name, ?Organization $org = null): Location
    {
        return Location::factory()->for($org ?? $this->org, 'organization')->create(['name' => $name]);
    }

    private function order(?Location $branch, string $status = 'paid', ?Organization $org = null): Order
    {
        return Order::factory()->create([
            'organization_id' => ($org ?? $this->org)->id,
            'status' => $status,
            'pickup_location_id' => $branch?->id,
            'pickup_location_name' => $branch?->name,
        ]);
    }

    /** @param array<string, mixed> $filters */
    private function listWith(array $filters): Testable
    {
        return Livewire::withQueryParams(['filters' => $filters])->test(ListOrders::class);
    }

    public function test_several_statuses_can_be_chosen_at_once(): void
    {
        $paid = $this->order($this->krakow, 'paid');
        $handedOver = $this->order($this->krakow, 'in_progress');
        $completed = $this->order($this->krakow, 'completed');

        Livewire::test(ListOrders::class)
            ->filterTable('status', ['paid', 'in_progress'])
            ->assertCanSeeTableRecords([$paid, $handedOver])
            ->assertCanNotSeeTableRecords([$completed]);
    }

    public function test_branch_filter_shows_only_that_branch(): void
    {
        $here = $this->order($this->krakow);
        $elsewhere = $this->order($this->gdansk);
        $nowhere = $this->order(null);

        Livewire::test(ListOrders::class)
            ->filterTable('pickup_location_id', $this->krakow->id)
            ->assertCanSeeTableRecords([$here])
            ->assertCanNotSeeTableRecords([$elsewhere, $nowhere]);
    }

    public function test_ready_link_opens_the_branch_with_every_unfinished_status_and_nothing_else(): void
    {
        $unfinished = $finished = [];
        foreach (TenantObligationService::IN_FLIGHT_ORDER_STATUSES as $status) {
            $unfinished[] = $this->order($this->krakow, $status);
        }
        foreach (self::FINISHED as $status) {
            $finished[] = $this->order($this->krakow, $status);
        }
        $elsewhere = $this->order($this->gdansk);

        $url = OrderResource::unfinishedOrdersUrl($this->krakow);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->listWith($query['filters'])
            ->assertCountTableRecords(4)
            ->assertCanSeeTableRecords($unfinished)
            ->assertCanNotSeeTableRecords([...$finished, $elsewhere])
            ->assertSee('Oddział: Oddział Kraków')
            ->assertSee('Status: Oczekuje na płatność, Opłacone, Potwierdzone & Sprzęt u klienta');
    }

    public function test_ready_link_works_for_a_switched_off_branch(): void
    {
        $order = $this->order($this->krakow);
        $elsewhere = $this->order($this->gdansk);
        $this->krakow->update(['is_active' => false]);

        parse_str((string) parse_url(OrderResource::unfinishedOrdersUrl($this->krakow), PHP_URL_QUERY), $query);

        $this->listWith($query['filters'])
            ->assertCanSeeTableRecords([$order])
            ->assertCanNotSeeTableRecords([$elsewhere])
            ->assertSee('Oddział: Oddział Kraków (wyłączony)');
    }

    public function test_saved_link_to_a_deleted_branch_says_so_even_when_one_branch_is_left(): void
    {
        $url = OrderResource::unfinishedOrdersUrl($this->gdansk);
        $order = $this->order($this->krakow);
        $this->gdansk->delete();

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->listWith($query['filters'])
            ->assertCanNotSeeTableRecords([$order])
            ->assertSee('Oddział: nieznany lub usunięty')
            ->call('removeTableFilter', 'pickup_location_id')
            ->assertCanSeeTableRecords([$order])
            ->assertTableFilterHidden('pickup_location_id');
    }

    public function test_branch_filter_offers_every_branch_of_this_company_only(): void
    {
        $this->branch('Oddział Obcy', Organization::factory()->equipmentRental()->create());
        $this->gdansk->update(['is_active' => false]);

        $offered = Livewire::test(ListOrders::class)->instance()->getTable()->getFilter('pickup_location_id')->getOptions();

        $this->assertEqualsCanonicalizing(['Oddział Kraków', 'Oddział Gdańsk (wyłączony)'], array_values($offered));
    }

    /**
     * An empty list without a label would read as "this branch has no unfinished orders".
     */
    public function test_unknown_branch_in_the_address_gives_an_empty_list_that_says_why(): void
    {
        $order = $this->order($this->krakow);

        foreach (['999999', $this->krakow->id.'abc', '-1', 'x'] as $value) {
            $this->listWith(['pickup_location_id' => ['value' => $value]])
                ->assertCanNotSeeTableRecords([$order])
                ->assertSee('Oddział: nieznany lub usunięty');
        }
    }

    public function test_branch_of_another_company_reveals_neither_orders_nor_its_name(): void
    {
        $other = Organization::factory()->equipmentRental()->create();
        $foreignBranch = $this->branch('Oddział Obcy', $other);
        $foreignOrder = $this->order($foreignBranch, 'paid', $other);

        $this->listWith(['pickup_location_id' => ['value' => (string) $foreignBranch->id]])
            ->assertCanNotSeeTableRecords([$foreignOrder])
            ->assertSee('Oddział: nieznany lub usunięty')
            ->assertDontSee('Oddział Obcy');
    }

    public function test_column_names_the_branch_and_says_when_it_is_off_or_deleted(): void
    {
        $extra = $this->branch('Oddział Łódź');
        $on = $this->order($this->krakow);
        $off = $this->order($this->gdansk);
        $deleted = $this->order($extra);
        $none = $this->order(null);

        $this->gdansk->update(['is_active' => false]);
        $extra->delete();

        Livewire::test(ListOrders::class)
            ->assertTableColumnStateSet('pickup_location_name', 'Oddział Kraków', $on)
            ->assertTableColumnStateSet('pickup_location_name', 'Oddział Gdańsk (wyłączony)', $off)
            ->assertTableColumnStateSet('pickup_location_name', 'Oddział Łódź (usunięty)', $deleted->refresh())
            ->assertTableColumnStateSet('pickup_location_name', null, $none);
    }

    public function test_order_pages_name_the_branch_and_say_when_it_is_off_or_deleted(): void
    {
        $extra = $this->branch('Oddział Łódź');
        $off = $this->order($this->gdansk);
        $deleted = $this->order($extra);
        $this->gdansk->update(['is_active' => false]);
        $extra->delete();

        foreach ([ViewOrder::class, EditOrder::class] as $page) {
            Livewire::test($page, ['record' => $off->id])
                ->assertSee('Oddział odbioru')
                ->assertSee('Oddział Gdańsk (wyłączony)');
            Livewire::test($page, ['record' => $deleted->id])
                ->assertSee('Oddział Łódź (usunięty)');
        }
    }

    public function test_order_pages_name_a_deleted_branch_even_when_one_branch_is_left(): void
    {
        $order = $this->order($this->gdansk);
        $this->gdansk->delete();

        foreach ([ViewOrder::class, EditOrder::class] as $page) {
            Livewire::test($page, ['record' => $order->id])->assertSee('Oddział Gdańsk (usunięty)');
        }
    }

    public function test_branch_on_the_order_page_takes_the_whole_row(): void
    {
        $this->assertSame('full', PanelBranches::orderEntry()->getColumnSpan('default'));
    }

    public function test_order_pages_of_a_company_with_one_branch_do_not_mention_it(): void
    {
        $orders = [$this->order($this->krakow), $this->order(null)];
        $this->gdansk->delete();

        foreach ([ViewOrder::class, EditOrder::class] as $page) {
            foreach ($orders as $order) {
                Livewire::test($page, ['record' => $order->id])->assertOk()->assertDontSee('Oddział odbioru');
            }
        }
    }

    public function test_saving_an_order_leaves_its_branch_alone(): void
    {
        $order = $this->order($this->krakow);

        Livewire::test(EditOrder::class, ['record' => $order->id])
            ->fillForm(['notes' => 'Klient zadzwoni'])
            ->call('save')
            ->assertHasNoFormErrors();

        $order->refresh();
        $this->assertSame('Klient zadzwoni', $order->notes);
        $this->assertSame($this->krakow->id, $order->pickup_location_id);
        $this->assertSame('Oddział Kraków', $order->pickup_location_name);
    }

    public function test_branch_name_is_escaped_on_the_list_and_on_the_order(): void
    {
        $order = $this->order($this->branch('<b id="zz">X</b>'));

        $this->listWith(['pickup_location_id' => ['value' => (string) $order->pickup_location_id]])
            ->assertCanSeeTableRecords([$order])
            ->assertDontSeeHtml('<b id="zz">');
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertDontSeeHtml('<b id="zz">');
    }

    public function test_company_with_one_branch_sees_no_branch_column_or_filter(): void
    {
        $this->gdansk->delete();

        Livewire::test(ListOrders::class)
            ->assertTableColumnHidden('pickup_location_name')
            ->assertTableFilterHidden('pickup_location_id');
    }

    /**
     * A new status must be put on one side: otherwise the link silently leaves its orders out.
     */
    public function test_every_status_is_in_the_filter_and_is_either_unfinished_or_finished(): void
    {
        $transitions = (new \ReflectionClass(OrderStatusStateMachine::class))->newInstanceWithoutConstructor()->transitions();
        $known = array_values(array_unique([...array_keys($transitions), ...array_merge(...array_values($transitions))]));
        $sorted = [...TenantObligationService::IN_FLIGHT_ORDER_STATUSES, ...self::FINISHED];
        $offered = array_keys(Livewire::test(ListOrders::class)->instance()->getTable()->getFilter('status')->getOptions());

        $this->assertEqualsCanonicalizing($known, $sorted);
        $this->assertEqualsCanonicalizing($known, $offered);
    }
}
