<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

/**
 * Location::delete() against the two writers it can meet: an employee typing a quantity for another
 * branch of the same product, and a customer checking out a cart of the branch being deleted. Two real
 * MySQL sessions, coordinated by file signals (see Support/probe.php). Run: scripts/test-concurrency.sh.
 */
final class LocationDeletionRaceTest extends TestCase
{
    use DatabaseTruncation;

    /** @var array<int, string> */
    protected array $connectionsToTruncate = ['mysql'];

    private Organization $org;

    private Service $service;

    private Location $primary;

    private Location $branch;

    protected function setUp(): void
    {
        // Before parent::setUp(), same guard as CartCheckoutRaceTest: never boot against the dev database.
        if ((string) getenv('DB_CONNECTION') !== 'mysql') {
            $this->markTestSkipped('tests/Concurrency needs a real MySQL. Run scripts/test-concurrency.sh.');
        }

        $host = (string) getenv('DB_HOST');
        $database = (string) getenv('DB_DATABASE');

        if (in_array($host, ['mysql', 'registro-mysql', '127.0.0.1', 'localhost', ''], true)
            || in_array($database, ['registro', ''], true)) {
            throw new RuntimeException("Refusing to run against DB_HOST={$host} DB_DATABASE={$database}.");
        }

        parent::setUp();

        $this->org = Organization::factory()->itemRental()->create();
        $this->service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 0,
            'price_per_day' => 100,
        ]);
        // After the service, so the observer creates its stock rows.
        $this->primary = Location::factory()->for($this->org, 'organization')->create();
        $this->branch = Location::factory()->for($this->org, 'organization')->create();
        $this->setQuantity($this->primary, 1);
        $this->setQuantity($this->branch, 2);
        $this->service->recalculateQuantityTotal();
    }

    /**
     * Fails when Location::delete() locks only its own branch's stock rows: the edit then sums while the
     * branch is still visible to it, waits for the product row, and writes that old sum over the new one.
     *
     * Zero on purpose: a quantity above zero also waits for the product lock (ClosedBranchGuard), which
     * would hide the missing stock row lock.
     */
    public function test_a_quantity_typed_for_another_branch_during_the_deletion_does_not_bring_the_old_total_back(): void
    {
        $deletion = $this->spawn('deleteLocation', [
            'location-id' => $this->branch->id,
            'lock-watch' => 'service_location_stocks',
            'delay-ms' => 1500,
        ]);
        $this->waitForFile($deletion['ready']);

        $edit = $this->spawn('editStock', [
            'service-id' => $this->service->id,
            'location-id' => $this->primary->id,
            'quantity' => 0,
        ]);

        $this->assertSame('ok', $this->finish($deletion)['status']);
        $this->assertSame('ok', $this->finish($edit)['status']);

        $this->assertDatabaseMissing('locations', ['id' => $this->branch->id]);
        $this->assertSame(0, $this->service->fresh()->quantity_total);
    }

    /**
     * Fails with a MySQL deadlock when Location::delete() does not take the branch's carts first: the
     * checkout holds its cart and wants the product, the deletion holds the product and wants the cart.
     */
    public function test_a_checkout_already_under_way_finishes_and_the_deletion_waits_for_it(): void
    {
        $start = Carbon::today()->addDays(10);
        $cart = Cart::factory()->active()->create([
            'organization_id' => $this->org->id,
            'location_id' => $this->branch->id,
        ]);
        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'service_id' => $this->service->id,
            'location_id' => $this->branch->id,
            'quantity' => 1,
            'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addDays(2)->toDateString(),
            'rental_days' => 3,
            'unit_price' => 100.00,
            'total_price' => 300.00,
        ]);

        $checkout = $this->spawn('convertToOrder', [
            'cart-id' => $cart->id,
            'customer-email' => 'probe@example.com',
            'lock-watch' => 'carts',
            'delay-ms' => 1500,
        ]);
        $this->waitForFile($checkout['ready']);

        $deletion = $this->spawn('deleteLocation', ['location-id' => $this->branch->id]);

        $checkoutResult = $this->finish($checkout);
        $deletionResult = $this->finish($deletion);

        $this->assertSame('ok', $checkoutResult['status'], json_encode($checkoutResult));
        $this->assertSame('ok', $deletionResult['status'], json_encode($deletionResult));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseMissing('locations', ['id' => $this->branch->id]);
        $this->assertSame(1, $this->service->fresh()->quantity_total);
    }

    private function setQuantity(Location $location, int $quantity): void
    {
        ServiceLocationStock::withoutGlobalScope('organization')
            ->where('service_id', $this->service->id)
            ->where('location_id', $location->id)
            ->update(['quantity' => $quantity]);
    }

    /**
     * @param  array<string, int|string>  $options
     * @return array{process: resource, ready: string, out: string}
     */
    private function spawn(string $action, array $options): array
    {
        $base = sys_get_temp_dir().'/'.uniqid('concurrency_location_'.$action.'_', true);
        $command = [PHP_BINARY, __DIR__.'/Support/probe.php', '--action='.$action, '--ready-file='.$base.'.ready', '--out-file='.$base.'.out'];

        foreach ($options as $name => $value) {
            $command[] = "--{$name}={$value}";
        }

        $process = proc_open(
            $command,
            [1 => ['file', $base.'.stdout.log', 'w'], 2 => ['file', $base.'.stderr.log', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            null,
        );

        if (! is_resource($process)) {
            $this->fail('Failed to spawn concurrency probe process.');
        }

        return ['process' => $process, 'ready' => $base.'.ready', 'out' => $base.'.out'];
    }

    /**
     * @param  array{process: resource, ready: string, out: string}  $probe
     * @return array<string, mixed>
     */
    private function finish(array $probe): array
    {
        $this->waitForFile($probe['out'], 15.0);
        proc_close($probe['process']);

        return json_decode((string) file_get_contents($probe['out']), true, flags: JSON_THROW_ON_ERROR);
    }

    private function waitForFile(string $path, float $timeoutSeconds = 10.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (! file_exists($path) || filesize($path) === 0) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out after {$timeoutSeconds}s waiting for {$path}.");
            }

            usleep(10_000);
            clearstatcache(true, $path);
        }
    }
}
