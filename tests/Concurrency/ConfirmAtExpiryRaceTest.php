<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Exceptions\RentalUnavailableException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The company confirms a pay-at-pickup order just before its hold ends, and the confirmation is
 * still uncommitted when the hold ends. Whoever comes next (the cleanup job, another customer)
 * must wait for it and see a confirmed order. Needs two MySQL connections: see
 * scripts/test-concurrency.sh.
 */
final class ConfirmAtExpiryRaceTest extends TestCase
{
    use DatabaseTruncation;

    /** @var array<int, string> */
    protected array $connectionsToTruncate = ['mysql'];

    private Organization $org;

    private Service $service;

    private Order $order;

    /** @var resource|null */
    private $probe = null;

    private string $outFile;

    protected function setUp(): void
    {
        // Before parent::setUp(), which already touches the database: see CartCheckoutRaceTest.
        if (getenv('DB_CONNECTION') !== 'mysql') {
            $this->markTestSkipped('Needs a real MySQL connection: run scripts/test-concurrency.sh.');
        }

        if (in_array((string) getenv('DB_HOST'), ['mysql', 'registro-mysql', '127.0.0.1', 'localhost', ''], true)
            || in_array((string) getenv('DB_DATABASE'), ['registro', ''], true)) {
            throw new RuntimeException('Refusing to run against what looks like the dev database.');
        }

        parent::setUp();

        $this->org = Organization::factory()->itemRental()->create();
        $this->service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 1,
            'price_per_day' => 100,
        ]);
    }

    public function test_the_cleanup_job_leaves_an_order_that_was_just_confirmed(): void
    {
        $this->confirmInAnotherProcessAcrossTheDeadline();

        $cancelled = app(OrderService::class)->cleanupExpired();

        $this->assertProbeConfirmed();
        $this->assertSame(0, $cancelled);
        $this->assertSame('confirmed', $this->order->fresh()->status);
    }

    public function test_another_customer_does_not_get_the_equipment_of_an_order_that_was_just_confirmed(): void
    {
        $this->confirmInAnotherProcessAcrossTheDeadline();
        $cart = $this->cartForTheSameEquipment();

        try {
            app(CartService::class)->convertToOrder($cart, [
                'customer_email' => 'b@example.com',
                'customer_first_name' => 'Proba',
                'customer_last_name' => 'B',
            ]);
            $this->fail('The same equipment was booked twice.');
        } catch (RentalUnavailableException) {
            $this->assertProbeConfirmed();
            $this->assertDatabaseCount('orders', 1);
        }
    }

    public function test_a_confirmation_that_had_to_wait_past_the_deadline_is_refused(): void
    {
        $deadline = $this->orderWithDeadline();

        DB::beginTransaction();
        Order::whereKey($this->order->id)->lockForUpdate()->first();
        $this->startProbe(holdUntil: 0, returnOn: 'starting');
        $this->assertLessThan($deadline->getTimestamp() - 1, microtime(true), 'The other process started too late to prove anything.');
        time_sleep_until($deadline->getTimestamp() + 1);
        DB::commit();

        proc_close($this->probe);
        $result = json_decode((string) file_get_contents($this->outFile), true);
        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('Minął czas na potwierdzenie', $result['message']);
        $this->assertSame('pending_payment', $this->order->fresh()->status);
    }

    /** Returns after the hold ended, while the other process still holds its transaction open. */
    private function confirmInAnotherProcessAcrossTheDeadline(): void
    {
        $deadline = $this->orderWithDeadline();
        $this->startProbe(holdUntil: $deadline->getTimestamp() + 4, returnOn: 'holding');
        time_sleep_until($deadline->getTimestamp() + 1);
    }

    private function orderWithDeadline(): Carbon
    {
        $deadline = now()->addSeconds(8)->startOfSecond();

        $this->order = Order::factory()->offline()->create([
            'organization_id' => $this->org->id,
            'expires_at' => $deadline,
        ]);
        OrderItem::factory()->create([
            'order_id' => $this->order->id,
            'service_id' => $this->service->id,
            'quantity' => 1,
            'start_date' => $this->start()->toDateString(),
            'end_date' => $this->start()->addDays(2)->toDateString(),
        ]);

        return $deadline;
    }

    /** Starts the confirmation in another process and returns once that process reports $returnOn. */
    private function startProbe(int $holdUntil, string $returnOn): void
    {
        $base = sys_get_temp_dir().'/'.uniqid('confirm_race_', true);
        $this->outFile = $base.'.out';
        $ready = $base.'.ready';

        $this->probe = proc_open([
            PHP_BINARY,
            __DIR__.'/Support/confirm-probe.php',
            '--order-id='.$this->order->id,
            '--hold-until='.$holdUntil,
            '--ready-file='.$ready,
            '--out-file='.$this->outFile,
        ], [1 => ['file', $base.'.log', 'w'], 2 => ['file', $base.'.err', 'w']], $pipes, dirname(__DIR__, 2), null);

        $giveUp = microtime(true) + 15;
        while (! in_array($state = (string) @file_get_contents($ready), [$returnOn, 'failed'], true)) {
            $this->assertLessThan($giveUp, microtime(true), 'The other process never got the order: '.@file_get_contents($base.'.err'));
            usleep(10_000);
        }
        $this->assertSame($returnOn, $state, (string) @file_get_contents($this->outFile));
    }

    private function assertProbeConfirmed(): void
    {
        proc_close($this->probe);

        $this->assertSame(['status' => 'ok'], json_decode((string) file_get_contents($this->outFile), true));
    }

    private function cartForTheSameEquipment(): Cart
    {
        $cart = Cart::factory()->active()->create([
            'organization_id' => $this->org->id,
            'user_id' => User::factory()->create()->id,
        ]);
        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'service_id' => $this->service->id,
            'location_id' => null,
            'quantity' => 1,
            'start_date' => $this->start()->toDateString(),
            'end_date' => $this->start()->addDays(2)->toDateString(),
            'rental_days' => 3,
            'unit_price' => 100.00,
            'total_price' => 300.00,
        ]);

        return $cart;
    }

    private function start(): Carbon
    {
        return Carbon::today()->addDays(10);
    }
}
