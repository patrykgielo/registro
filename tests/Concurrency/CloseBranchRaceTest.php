<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Enums\RentalStatus;
use App\Enums\ServiceUnitStatus;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Location;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Rental;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\ServiceUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Closing a branch against everything that can write into it at the same time.
 * Two real processes on MySQL; each test shows that the second one started
 * before the first one finished.
 */
final class CloseBranchRaceTest extends TestCase
{
    use DatabaseTruncation;

    /** @var array<int, string> */
    protected array $connectionsToTruncate = ['mysql'];

    private Organization $org;

    private User $admin;

    private Location $main;

    private Location $north;

    private Location $south;

    protected function setUp(): void
    {
        if ((string) getenv('DB_CONNECTION') !== 'mysql') {
            $this->markTestSkipped('tests/Concurrency needs MySQL; run scripts/test-concurrency.sh.');
        }

        $host = (string) getenv('DB_HOST');
        $database = (string) getenv('DB_DATABASE');

        if (in_array($host, ['mysql', 'registro-mysql', '127.0.0.1', 'localhost', ''], true)
            || in_array($database, ['registro', ''], true)) {
            throw new RuntimeException("Refusing to run against DB_HOST={$host} DB_DATABASE={$database}.");
        }

        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->main = $this->branch('Główna', true);
        $this->north = $this->branch('Północ', true);
        $this->south = $this->branch('Południe', false);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->organizations()->attach($this->org->id, ['role' => 'admin']);
    }

    public function test_an_order_being_placed_is_seen_by_the_closing(): void
    {
        $this->south->update(['is_active' => true]);
        $product = $this->product();
        $this->unit($product, $this->south);

        $customer = User::factory()->create(['email' => 'order-'.uniqid().'@example.test']);
        $cart = Cart::create([
            'organization_id' => $this->org->id,
            'user_id' => $customer->id,
            'location_id' => $this->south->id,
            'status' => 'active',
            'expires_at' => now()->addMinutes(30),
        ]);
        CartItem::create([
            'cart_id' => $cart->id,
            'service_id' => $product->id,
            'location_id' => $this->south->id,
            'quantity' => 1,
            'start_date' => now()->addDays(3)->toDateString(),
            'end_date' => now()->addDays(4)->toDateString(),
            'rental_days' => 2,
            'unit_price' => 100,
            'total_price' => 200,
        ]);

        [$order, $closing] = $this->race(
            ['--action=convertToOrder', '--lock-watch=pickup_read', '--cart-id='.$cart->id, '--customer-email='.$customer->email],
            ['--action=closeBranch', '--pause-first', '--user-id='.$this->admin->id, '--location-id='.$this->south->id],
        );

        $this->assertSame('ok', $order['status'], json_encode($order));
        $this->assertSame('refused', $closing['status'], json_encode($closing));
        $this->assertStringContainsString('zamówienia: 1', $closing['message']);
        $this->assertNull($this->south->fresh()->closed_at);
        $this->assertSame(1, Order::withoutGlobalScope('organization')->where('pickup_location_id', $this->south->id)->count());
    }

    public function test_a_unit_being_moved_in_is_seen_by_the_closing(): void
    {
        $unit = $this->unit($this->product(), $this->north);

        [$move, $closing] = $this->race(
            ['--action=moveUnit', '--lock-watch=location_read', '--unit-id='.$unit->id, '--location-id='.$this->south->id],
            ['--action=closeBranch', '--user-id='.$this->admin->id, '--location-id='.$this->south->id],
        );

        $this->assertSame('ok', $move['status'], json_encode($move));
        $this->assertSame('refused', $closing['status'], json_encode($closing));
        $this->assertNull($this->south->fresh()->closed_at);
        $this->assertSame($this->south->id, $unit->fresh()->location_id);
    }

    public function test_a_unit_moved_in_during_the_closing_is_turned_away(): void
    {
        $unit = $this->unit($this->product(), $this->north);

        [$closing, $move] = $this->race(
            ['--action=closeBranch', '--lock-watch=branch_lock', '--user-id='.$this->admin->id, '--location-id='.$this->south->id],
            ['--action=moveUnit', '--unit-id='.$unit->id, '--location-id='.$this->south->id],
        );

        $this->assertSame('ok', $closing['status'], json_encode($closing));
        $this->assertSame('closed', $move['status'], json_encode($move));
        $this->assertNotNull($this->south->fresh()->closed_at);
        $this->assertSame($this->north->id, $unit->fresh()->location_id);
    }

    public function test_a_quantity_being_typed_is_seen_by_the_closing(): void
    {
        $product = $this->product();
        $this->typed($product, $this->south, 0);

        [$typing, $closing] = $this->race(
            [...$this->typeQuantity($product), '--lock-watch=location_read'],
            ['--action=closeBranch', '--user-id='.$this->admin->id, '--location-id='.$this->south->id],
        );

        $this->assertSame('ok', $typing['status'], json_encode($typing));
        $this->assertSame('refused', $closing['status'], json_encode($closing));
        $this->assertNull($this->south->fresh()->closed_at);
        $this->assertSame(5, $this->stockAt($product, $this->south));
    }

    public function test_a_quantity_typed_during_the_closing_is_turned_away(): void
    {
        $product = $this->product();
        $this->typed($product, $this->south, 0);

        [$closing, $typing] = $this->race(
            ['--action=closeBranch', '--lock-watch=branch_lock', '--user-id='.$this->admin->id, '--location-id='.$this->south->id],
            $this->typeQuantity($product),
        );

        $this->assertSame('ok', $closing['status'], json_encode($closing));
        $this->assertSame('closed', $typing['status'], json_encode($typing));
        $this->assertNotNull($this->south->fresh()->closed_at);
        $this->assertSame(0, $this->stockAt($product, $this->south));
        $this->assertSame(0, (int) $product->fresh()->quantity_total);
    }

    public function test_a_staff_rental_being_saved_is_seen_by_the_closing(): void
    {
        $product = $this->product();
        $this->unit($product, $this->south);

        [$rental, $closing] = $this->race(
            [...$this->staffRental($product), '--lock-watch=location_read'],
            ['--action=closeBranch', '--user-id='.$this->admin->id, '--location-id='.$this->south->id],
        );

        $this->assertSame('ok', $rental['status'], json_encode($rental));
        $this->assertSame('refused', $closing['status'], json_encode($closing));
        $this->assertStringContainsString('wypożyczenia: 1', $closing['message']);
        $this->assertNull($this->south->fresh()->closed_at);
    }

    /**
     * Returned takes no stock, so the form's availability check lets it through and only the closed
     * branch can stop it. With a confirmed one the empty branch would refuse first.
     */
    public function test_a_staff_rental_saved_during_the_closing_is_turned_away(): void
    {
        $product = $this->product();

        [$closing, $rental] = $this->race(
            ['--action=closeBranch', '--lock-watch=branch_lock', '--user-id='.$this->admin->id, '--location-id='.$this->south->id],
            [...$this->staffRental($product), '--rental-status='.RentalStatus::Returned->value],
        );

        $this->assertSame('ok', $closing['status'], json_encode($closing));
        $this->assertSame('closed', $rental['status'], json_encode($rental));
        $this->assertSame(0, Rental::withoutGlobalScope('organization')->count());
    }

    public function test_a_move_waits_for_a_staff_rental_and_then_refuses(): void
    {
        $product = $this->product();
        $this->unit($product, $this->south);
        $this->unit($product, $this->south);

        [$rental, $move] = $this->race(
            $this->staffRental($product),
            $this->moveEquipment($product, $this->north),
        );

        $this->assertSame('ok', $rental['status'], json_encode($rental));
        $this->assertSame('refused', $move['status'], json_encode($move));
        $this->assertSame(2, $this->unitsAt($product, $this->south));
        $this->assertSame(0, $this->unitsAt($product, $this->north));
    }

    public function test_a_staff_rental_waits_for_a_move_and_finds_nothing(): void
    {
        $product = $this->product();
        $this->unit($product, $this->south);

        [$move, $rental] = $this->race(
            $this->moveEquipment($product, $this->north),
            $this->staffRental($product),
        );

        $this->assertSame('ok', $move['status'], json_encode($move));
        $this->assertSame('halted', $rental['status'], json_encode($rental));
        $this->assertSame(0, Rental::withoutGlobalScope('organization')->where('status', RentalStatus::Confirmed->value)->count());
        $this->assertSame(1, $this->unitsAt($product, $this->north));
    }

    /**
     * The unit's form loads it before it waits, so it still holds the old branch when it writes.
     */
    public function test_retiring_a_unit_beside_a_move_of_its_product_does_not_deadlock(): void
    {
        $product = $this->product();
        $retired = $this->unit($product, $this->south);
        $this->unit($product, $this->south);

        [$move, $retire] = $this->race(
            $this->moveEquipment($product, $this->north),
            ['--action=retireUnit', '--unit-id='.$retired->id],
        );

        $this->assertSame('ok', $move['status'], json_encode($move));
        $this->assertSame('ok', $retire['status'], json_encode($retire));
        $this->assertSame(ServiceUnitStatus::Retired, $retired->refresh()->status);
        $this->assertSame($this->north->id, $retired->location_id);
        $this->assertSame(1, $this->stockAt($product, $this->north));
        $this->assertSame(0, $this->stockAt($product, $this->south));
        $this->assertSame(1, (int) $product->refresh()->quantity_total);
    }

    public function test_the_same_product_moved_twice_at_once_is_not_duplicated(): void
    {
        $product = $this->product();
        $this->typed($product, $this->south, 5);
        $this->typed($product, $this->north, 2);
        $this->typed($product, $this->main, 1);

        [$first, $second] = $this->race(
            $this->moveEquipment($product, $this->north),
            $this->moveEquipment($product, $this->main),
        );

        $this->assertSame(['ok', true], [$first['status'], $first['moved'] ?? null], json_encode($first));
        $this->assertSame(['ok', false], [$second['status'], $second['moved'] ?? null], json_encode($second));
        $this->assertSame(
            [7, 1, 0],
            [$this->stockAt($product, $this->north), $this->stockAt($product, $this->main), $this->stockAt($product, $this->south)],
        );
        $this->assertSame(8, (int) $product->fresh()->quantity_total);
    }

    /** @return array<int, string> */
    private function typeQuantity(Service $product): array
    {
        return ['--action=editStock', '--service-id='.$product->id, '--location-id='.$this->south->id, '--quantity=5'];
    }

    /** @return array<int, string> */
    private function staffRental(Service $product): array
    {
        return [
            '--action=staffRental',
            '--user-id='.User::factory()->create()->id,
            '--organization-id='.$this->org->id,
            '--service-id='.$product->id,
            '--location-id='.$this->south->id,
            '--start-date='.now()->addDays(3)->toDateString(),
            '--end-date='.now()->addDays(4)->toDateString(),
        ];
    }

    /** @return array<int, string> */
    private function moveEquipment(Service $product, Location $target): array
    {
        return [
            '--action=moveEquipment',
            '--user-id='.$this->admin->id,
            '--location-id='.$this->south->id,
            '--service-id='.$product->id,
            '--new-location-id='.$target->id,
        ];
    }

    private function branch(string $name, bool $active): Location
    {
        return Location::factory()->for($this->org, 'organization')->create(['name' => $name, 'is_active' => $active]);
    }

    private function product(): Service
    {
        return Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'quantity_total' => 0]);
    }

    private function unit(Service $product, Location $branch): ServiceUnit
    {
        return ServiceUnit::create([
            'organization_id' => $this->org->id,
            'service_id' => $product->id,
            'location_id' => $branch->id,
            'status' => 'available',
        ]);
    }

    private function typed(Service $product, Location $branch, int $quantity): void
    {
        ServiceLocationStock::withoutGlobalScope('organization')->updateOrCreate(
            ['service_id' => $product->id, 'location_id' => $branch->id],
            ['organization_id' => $this->org->id, 'quantity' => $quantity, 'is_active' => true],
        );

        $product->recalculateQuantityTotal();
    }

    private function stockAt(Service $product, Location $branch): int
    {
        return (int) ServiceLocationStock::withoutGlobalScope('organization')
            ->where('service_id', $product->id)
            ->where('location_id', $branch->id)
            ->value('quantity');
    }

    private function unitsAt(Service $product, Location $branch): int
    {
        return ServiceUnit::withoutGlobalScope('organization')
            ->where('service_id', $product->id)
            ->where('location_id', $branch->id)
            ->count();
    }

    /**
     * Starts the first probe, which holds its lock for a while, and the second
     * one only once the first has reached that point.
     *
     * @param  array<int, string>  $first
     * @param  array<int, string>  $second
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function race(array $first, array $second): array
    {
        [$processA, $readyA, $outA] = $this->spawnProbe([...$first, '--delay-ms=1500']);
        $this->waitForFile($readyA);
        $this->assertNotSame('hook-did-not-fire', file_get_contents($readyA), 'The first probe never reached its lock.');

        [$processB, , $outB] = $this->spawnProbe($second);

        $this->waitForFile($outA, 30.0);
        $this->waitForFile($outB, 30.0);
        proc_close($processA);
        proc_close($processB);

        $resultA = $this->readResult($outA);
        $resultB = $this->readResult($outB);

        $this->assertLessThan($resultA['finished_at'], $resultB['started_at'], 'The processes did not overlap.');

        return [$resultA, $resultB];
    }

    /**
     * @param  array<int, string>  $options
     * @return array{0: resource, 1: string, 2: string}
     */
    private function spawnProbe(array $options): array
    {
        $base = sys_get_temp_dir().'/'.uniqid('close_branch_', true);
        $ready = $base.'.ready';
        $out = $base.'.out';

        $process = proc_open(
            [PHP_BINARY, __DIR__.'/Support/probe.php', ...$options, '--ready-file='.$ready, '--out-file='.$out],
            [1 => ['file', $out.'.stdout.log', 'w'], 2 => ['file', $out.'.stderr.log', 'w']],
            $pipes,
            dirname(__DIR__, 2),
        );

        if (! is_resource($process)) {
            $this->fail('Failed to spawn a probe.');
        }

        return [$process, $ready, $out];
    }

    private function waitForFile(string $path, float $timeoutSeconds = 15.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (! file_exists($path) || filesize($path) === 0) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out waiting for {$path}.");
            }

            usleep(10_000);
            clearstatcache(true, $path);
        }
    }

    /** @return array<string, mixed> */
    private function readResult(string $path): array
    {
        $result = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($result, "No result in {$path}.");

        return $result;
    }
}
