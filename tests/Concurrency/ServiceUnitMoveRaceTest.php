<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\ServiceUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

/**
 * ClickUp 123k99d4uyw: a unit moved while another one is being moved or
 * deleted. A typed quantity is turned into unnumbered units exactly once, and
 * a branch that is just losing its last unit is not taken for one with a typed
 * quantity.
 *
 * The last three tests put a customer's order next to the write (ClickUp
 * 123k99cvd1h). Both sides must lock the product first and the stock row
 * second; in opposite orders the database cancels one of them, usually the
 * order.
 *
 * Same harness as ServiceUnitFirstUnitRaceTest: real MySQL, one OS process per
 * connection, coordinated by file signals (Support/probe.php).
 */
final class ServiceUnitMoveRaceTest extends TestCase
{
    use DatabaseTruncation;

    /** @var array<int, string> */
    protected array $connectionsToTruncate = ['mysql'];

    private Service $service;

    private Location $source;

    private Location $target;

    private Location $third;

    private ServiceUnit $unitA;

    private ServiceUnit $unitB;

    protected function setUp(): void
    {
        // Before parent::setUp(), for the reason given in CartCheckoutRaceTest::setUp().
        if ((string) getenv('DB_CONNECTION') !== 'mysql') {
            $this->markTestSkipped('tests/Concurrency requires a real MySQL connection. Run scripts/test-concurrency.sh.');
        }

        $host = (string) getenv('DB_HOST');
        $database = (string) getenv('DB_DATABASE');

        if (in_array($host, ['mysql', 'registro-mysql', '127.0.0.1', 'localhost', ''], true)
            || in_array($database, ['registro', ''], true)) {
            throw new RuntimeException("Refusing to run against what looks like the dev database: host={$host} database={$database}.");
        }

        parent::setUp();

        $org = Organization::factory()->itemRental()->create();
        $this->service = Service::factory()->itemRental()->create(['organization_id' => $org->id, 'quantity_total' => 0]);
        $this->source = Location::factory()->for($org, 'organization')->create();
        $this->target = Location::factory()->for($org, 'organization')->create();
        $this->third = Location::factory()->for($org, 'organization')->create();

        [$this->unitA, $this->unitB] = array_map(
            fn (string $identifier): ServiceUnit => ServiceUnit::withoutGlobalScope('organization')->create([
                'organization_id' => $org->id,
                'service_id' => $this->service->id,
                'location_id' => $this->source->id,
                'identifier' => $identifier,
            ]),
            ['UNIT-A', 'UNIT-B'],
        );

        ServiceLocationStock::withoutGlobalScope('organization')->updateOrCreate(
            ['service_id' => $this->service->id, 'location_id' => $this->target->id],
            ['organization_id' => $org->id, 'quantity' => 5],
        );
        $this->service->recalculateQuantityTotal();
        $this->assertSame(7, $this->service->fresh()->quantity_total, 'sanity: 2 units and 5 typed');
    }

    /**
     * A has found the branch without units and holds its stock row; B must
     * wait, then count A's placeholders and not add its own.
     */
    public function test_two_moves_inside_a_callers_transaction_backfill_once(): void
    {
        $a = $this->spawn($this->unitA, $this->target, 'service_units', 2500, ambient: true);
        $this->waitForFile($a['ready']);
        $b = $this->spawn($this->unitB, $this->target, 'service_units', 0, ambient: true);

        $this->assertSecondWaitedForFirst($a, $b);
        $this->assertBranch($this->source, quantity: 0, numbered: 0, unnumbered: 0);
        $this->assertBranch($this->target, quantity: 7, numbered: 2, unnumbered: 5);
        $this->assertSame(7, $this->service->fresh()->quantity_total);
    }

    /**
     * The panel's case, without a surrounding transaction: A's unit is written
     * and its recalculation has not run yet when B starts.
     */
    public function test_two_moves_from_the_panel_backfill_once(): void
    {
        $a = $this->spawn($this->unitA, $this->target, 'unit_write', 2500);
        $this->waitForFile($a['ready']);
        $b = $this->spawn($this->unitB, $this->target, 'unit_write', 0);

        $this->assertSecondWaitedForFirst($a, $b);
        $this->assertBranch($this->source, quantity: 0, numbered: 0, unnumbered: 0);
        $this->assertBranch($this->target, quantity: 7, numbered: 2, unnumbered: 5);
        $this->assertSame(7, $this->service->fresh()->quantity_total);
    }

    /**
     * A takes the only unit out of a branch. Until the stock there is
     * recalculated it shows 1 with no units behind it; B, moving a unit in,
     * must not turn that 1 into a unit that does not exist.
     */
    public function test_a_branch_losing_its_last_unit_to_a_move_gains_no_extra_unit(): void
    {
        $this->unitB->update(['location_id' => $this->third->id]);
        $this->assertBranch($this->source, quantity: 1, numbered: 1, unnumbered: 0);

        $a = $this->spawn($this->unitA, $this->target, 'unit_write', 2500);
        $this->waitForFile($a['ready']);
        $b = $this->spawn($this->unitB, $this->source, 'unit_write', 0);

        $this->assertSecondWaitedForFirst($a, $b);
        $this->assertBranch($this->source, quantity: 1, numbered: 1, unnumbered: 0);
        $this->assertBranch($this->third, quantity: 0, numbered: 0, unnumbered: 0);
        $this->assertBranch($this->target, quantity: 6, numbered: 1, unnumbered: 5);
        $this->assertSame(7, $this->service->fresh()->quantity_total);
    }

    public function test_a_branch_losing_its_last_unit_to_a_deletion_gains_no_extra_unit(): void
    {
        $this->unitB->update(['location_id' => $this->third->id]);

        $a = $this->spawn($this->unitA, null, 'unit_write', 2500);
        $this->waitForFile($a['ready']);
        $b = $this->spawn($this->unitB, $this->source, 'unit_write', 0);

        $this->assertSecondWaitedForFirst($a, $b);
        $this->assertBranch($this->source, quantity: 1, numbered: 1, unnumbered: 0);
        $this->assertBranch($this->third, quantity: 0, numbered: 0, unnumbered: 0);
        $this->assertSame(6, $this->service->fresh()->quantity_total, '1 moved and 5 typed');
    }

    /**
     * ClickUp 123k99d4wzj: B loads the unit while it still stands in the old branch, waits for the
     * move, and must then recalculate the branch the unit has just reached.
     */
    public function test_a_unit_deleted_while_it_is_being_moved_leaves_its_new_branch(): void
    {
        $a = $this->spawn($this->unitA, $this->target, 'unit_write', 2500);
        $this->waitForFile($a['ready']);
        $b = $this->spawn($this->unitA, null, 'unit_write', 0);

        $this->assertSecondWaitedForFirst($a, $b);
        $this->assertBranch($this->source, quantity: 1, numbered: 1, unnumbered: 0);
        $this->assertBranch($this->target, quantity: 5, numbered: 0, unnumbered: 5);
        $this->assertSame(6, $this->service->fresh()->quantity_total, '1 left behind and 5 typed');
    }

    /**
     * The move pauses before its unit is written: the write itself locks the
     * product through the foreign key and would hide a wrong order.
     */
    public function test_an_order_waits_for_a_unit_being_moved_out_of_its_branch(): void
    {
        $cart = $this->cartFor($this->source);
        $a = $this->spawn($this->unitA, $this->target, 'service_units', 2500);
        $this->waitForFile($a['ready']);
        $b = $this->spawnCheckout($cart);

        $this->assertSecondWaitedForFirst($a, $b);
        $this->assertBranch($this->source, quantity: 1, numbered: 1, unnumbered: 0);
        $this->assertBranch($this->target, quantity: 6, numbered: 1, unnumbered: 5);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_an_order_waits_for_a_unit_being_deleted_from_its_branch(): void
    {
        $cart = $this->cartFor($this->source);
        $a = $this->spawn($this->unitA, null, 'unit_write', 2500);
        $this->waitForFile($a['ready']);
        $b = $this->spawnCheckout($cart);

        $this->assertSecondWaitedForFirst($a, $b);
        $this->assertBranch($this->source, quantity: 1, numbered: 1, unnumbered: 0);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_an_order_waits_for_the_first_unit_being_added_to_its_branch(): void
    {
        $cart = $this->cartFor($this->target);
        $a = $this->spawnProbe([
            '--action=createUnit',
            '--bare',
            '--organization-id='.$this->service->organization_id,
            '--service-id='.$this->service->id,
            '--location-id='.$this->target->id,
            '--identifier=UNIT-C',
        ], 'service_units', 2500);
        $this->waitForFile($a['ready']);
        $b = $this->spawnCheckout($cart);

        $this->assertSecondWaitedForFirst($a, $b);
        $this->assertBranch($this->target, quantity: 5, numbered: 1, unnumbered: 4);
        $this->assertDatabaseCount('orders', 1);
    }

    /**
     * @param  array{ready: string, out: string, process: resource}  $a
     * @param  array{ready: string, out: string, process: resource}  $b
     */
    private function assertSecondWaitedForFirst(array $a, array $b): void
    {
        $results = [];

        foreach (['A' => $a, 'B' => $b] as $name => $probe) {
            $this->waitForFile($probe['out'], 10.0);
            proc_close($probe['process']);
            $this->assertNotSame('hook-did-not-fire', file_get_contents($probe['ready']), "{$name}: the probe never paused");
            $results[$name] = json_decode((string) file_get_contents($probe['out']), true);
            $this->assertSame('ok', $results[$name]['status'] ?? null, "{$name} failed: ".json_encode($results[$name]));
        }

        $this->assertLessThan(
            $results['A']['finished_at'],
            $results['B']['started_at'],
            'sanity: B must have started while A was still running, or nothing was raced',
        );
        $this->assertGreaterThan($results['A']['finished_at'], $results['B']['finished_at'], 'B must wait for A');
    }

    private function assertBranch(Location $location, int $quantity, int $numbered, int $unnumbered): void
    {
        $units = ServiceUnit::withoutGlobalScope('organization')
            ->where('service_id', $this->service->id)
            ->where('location_id', $location->id)
            ->get();

        $this->assertCount($unnumbered, $units->whereNull('identifier'), 'unnumbered units');
        $this->assertCount($numbered, $units->whereNotNull('identifier'), 'numbered units');
        $this->assertSame($quantity, (int) ServiceLocationStock::withoutGlobalScope('organization')
            ->where('service_id', $this->service->id)
            ->where('location_id', $location->id)
            ->value('quantity'), 'quantity');
    }

    /**
     * Moves the unit to $to, or deletes it when $to is null.
     *
     * @return array{ready: string, out: string, process: resource}
     */
    private function spawn(ServiceUnit $unit, ?Location $to, string $lockWatch, int $delayMs, bool $ambient = false): array
    {
        return $this->spawnProbe([
            '--action='.($to === null ? 'deleteUnit' : 'moveUnit'),
            '--unit-id='.$unit->id,
            ...($to === null ? [] : ['--location-id='.$to->id]),
            ...($ambient ? ['--ambient-transaction'] : []),
        ], $lockWatch, $delayMs);
    }

    /**
     * A cart with one piece of the service at the given branch. Created before
     * the first probe starts: inserting its item waits for a locked product.
     */
    private function cartFor(Location $location): Cart
    {
        $cart = Cart::factory()->active()->create([
            'organization_id' => $this->service->organization_id,
            'user_id' => User::factory()->create()->id,
        ]);

        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'service_id' => $this->service->id,
            'location_id' => $location->id,
            'quantity' => 1,
            'start_date' => Carbon::today()->addDays(10)->toDateString(),
            'end_date' => Carbon::today()->addDays(12)->toDateString(),
            'rental_days' => 3,
            'unit_price' => 100.00,
            'total_price' => 300.00,
        ]);

        return $cart;
    }

    /**
     * @return array{ready: string, out: string, process: resource}
     */
    private function spawnCheckout(Cart $cart): array
    {
        return $this->spawnProbe(['--cart-id='.$cart->id, '--customer-email=klient@example.com'], 'services', 0);
    }

    /**
     * @param  array<int, string>  $arguments
     * @return array{ready: string, out: string, process: resource}
     */
    private function spawnProbe(array $arguments, string $lockWatch, int $delayMs): array
    {
        $base = sys_get_temp_dir().'/'.uniqid('concurrency_move_', true);
        $ready = $base.'.ready';
        $out = $base.'.out';

        $process = proc_open(
            [
                PHP_BINARY,
                __DIR__.'/Support/probe.php',
                ...$arguments,
                '--lock-watch='.$lockWatch,
                '--delay-ms='.$delayMs,
                '--ready-file='.$ready,
                '--out-file='.$out,
            ],
            [1 => ['file', $out.'.stdout.log', 'w'], 2 => ['file', $out.'.stderr.log', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            null,
        );

        if (! is_resource($process)) {
            $this->fail('Failed to spawn concurrency probe process.');
        }

        return ['ready' => $ready, 'out' => $out, 'process' => $process];
    }

    private function waitForFile(string $path, float $timeoutSeconds = 5.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (! file_exists($path)) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out after {$timeoutSeconds}s waiting for {$path}.");
            }

            usleep(10_000);
        }
    }
}
