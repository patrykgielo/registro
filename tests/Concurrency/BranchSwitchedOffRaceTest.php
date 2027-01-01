<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Exceptions\PickupLocationRequiredException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Location;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

/**
 * ClickUp 123k99d4wqp: the company switches a branch off at the moment a customer orders there. Whichever comes first
 * is finished before the other goes on, so no order is placed in a branch that is already switched off.
 *
 * Same harness as ServiceUnitMoveRaceTest: real MySQL, one OS process per connection, coordinated by file signals
 * (Support/probe.php).
 */
final class BranchSwitchedOffRaceTest extends TestCase
{
    use DatabaseTruncation;

    /** @var array<int, string> */
    protected array $connectionsToTruncate = ['mysql'];

    private Location $branch;

    private Service $service;

    private Cart $cart;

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
        $this->service = Service::factory()->itemRental()->create(['organization_id' => $org->id, 'price_per_day' => 100]);
        $this->branch = Location::factory()->for($org, 'organization')->create(['is_active' => true]);
        // The last active branch cannot be switched off.
        Location::factory()->for($org, 'organization')->create(['is_active' => true]);

        ServiceLocationStock::withoutGlobalScope('organization')->updateOrCreate(
            ['service_id' => $this->service->id, 'location_id' => $this->branch->id],
            ['organization_id' => $org->id, 'quantity' => 5],
        );

        $this->cart = $this->emptyCart();
        $start = Carbon::today()->addDays(10);
        CartItem::factory()->create([
            'cart_id' => $this->cart->id,
            'service_id' => $this->service->id,
            'location_id' => $this->branch->id,
            'quantity' => 1,
            'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addDays(2)->toDateString(),
            'rental_days' => 3,
            'unit_price' => 100.00,
            'total_price' => 300.00,
        ]);
    }

    public function test_an_order_waits_for_the_switch_off_and_is_refused(): void
    {
        $switchOff = $this->spawn('switchOffBranch', 'location_write', 2000);
        $this->waitForFile($switchOff['ready']);
        $checkout = $this->spawn('convertToOrder', 'services', 0);

        $first = $this->readResult($switchOff);
        $second = $this->readResult($checkout);

        $this->assertOverlapped($first, $second);
        $this->assertSame('ok', $first['status'], json_encode($first));
        $this->assertSame(PickupLocationRequiredException::class, $second['class'] ?? null, json_encode($second));
        $this->assertSame(0, Order::withoutGlobalScope('organization')->count());
        $this->assertSame('active', $this->cart->fresh()->status);
    }

    public function test_the_switch_off_waits_for_an_order_already_being_placed(): void
    {
        $checkout = $this->spawn('convertToOrder', 'location_read', 2000);
        $this->waitForFile($checkout['ready']);
        $switchOff = $this->spawn('switchOffBranch', 'location_write', 0);

        $first = $this->readResult($checkout);
        $second = $this->readResult($switchOff);

        $this->assertOverlapped($first, $second);
        $this->assertSame('ok', $first['status'], json_encode($first));
        $this->assertSame('ok', $second['status'], json_encode($second));
        $this->assertGreaterThan(0.5, $second['finished_at'] - $second['started_at'], 'The branch was switched off in the middle of an order.');
        $this->assertSame($this->branch->id, Order::withoutGlobalScope('organization')->sole()->pickup_location_id);
        $this->assertFalse($this->branch->fresh()->is_active);
    }

    /**
     * Three at once: a customer adds the product (holds it, then needs the branch for the foreign key), another one
     * orders it, and the company saves the branch. Were the order to take the branch BEFORE the product, each would
     * wait for the next one and the database would cancel one of them.
     */
    public function test_an_order_an_added_product_and_a_switch_off_do_not_block_each_other(): void
    {
        $other = $this->emptyCart();
        $adding = $this->spawn('addItem', 'services', 4000, $other);
        $this->waitForFile($adding['ready']);
        $checkout = $this->spawn('convertToOrder', 'services', 0);
        usleep(1_500_000); // The order now waits for the product; nothing it does can be watched from here.
        $switchOff = $this->spawn('switchOffBranch', 'location_write', 0);

        $results = ['adding' => $this->readResult($adding), 'order' => $this->readResult($checkout), 'switch-off' => $this->readResult($switchOff)];

        $this->assertOverlapped($results['adding'], $results['order']);
        $this->assertOverlapped($results['adding'], $results['switch-off']);
        $this->assertSame('ok', $results['adding']['status'], json_encode($results));
        $this->assertSame('ok', $results['switch-off']['status'], json_encode($results));
        $this->assertSame(PickupLocationRequiredException::class, $results['order']['class'] ?? null, json_encode($results));
    }

    private function emptyCart(): Cart
    {
        return Cart::factory()->active()->create([
            'organization_id' => $this->branch->organization_id,
            'user_id' => User::factory()->create()->id,
            'location_id' => $this->branch->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     */
    private function assertOverlapped(array $first, array $second): void
    {
        $this->assertLessThan($first['finished_at'], $second['started_at'], 'The two processes never overlapped, so this run proves nothing.');
    }

    /** @return array{process: resource, ready: string, out: string} */
    private function spawn(string $action, string $lockWatch, int $delayMs, ?Cart $cart = null): array
    {
        $base = sys_get_temp_dir().'/'.uniqid('concurrency_branch_', true);
        $process = proc_open([
            PHP_BINARY, __DIR__.'/Support/probe.php',
            '--action='.$action,
            '--cart-id='.($cart ?? $this->cart)->id,
            '--service-id='.$this->service->id,
            '--start-date='.Carbon::today()->addDays(10)->toDateString(),
            '--end-date='.Carbon::today()->addDays(12)->toDateString(),
            '--customer-email=probe@example.com',
            '--location-id='.$this->branch->id,
            '--lock-watch='.$lockWatch,
            '--delay-ms='.$delayMs,
            '--ready-file='.$base.'.ready',
            '--out-file='.$base.'.out',
        ], [1 => ['file', $base.'.stdout.log', 'w'], 2 => ['file', $base.'.stderr.log', 'w']], $pipes, dirname(__DIR__, 2), null);

        if (! is_resource($process)) {
            $this->fail('Failed to spawn concurrency probe process.');
        }

        return ['process' => $process, 'ready' => $base.'.ready', 'out' => $base.'.out'];
    }

    /**
     * @param  array{process: resource, ready: string, out: string}  $probe
     * @return array<string, mixed>
     */
    private function readResult(array $probe): array
    {
        $this->waitForFile($probe['out'], 15.0);
        proc_close($probe['process']);

        return json_decode((string) file_get_contents($probe['out']), true, flags: JSON_THROW_ON_ERROR);
    }

    private function waitForFile(string $path, float $timeoutSeconds = 10.0): void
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
