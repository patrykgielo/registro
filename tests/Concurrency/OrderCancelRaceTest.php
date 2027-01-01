<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Enums\CancellationReason;
use App\Enums\ExtensionRequestStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemExtensionRequest;
use App\Models\Organization;
use App\Models\Service;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/**
 * One side changes the order and has not committed yet when the other side arrives with a copy read
 * before that change. The second one must wait and then see the first one's result. Needs two MySQL
 * connections: see scripts/test-concurrency.sh.
 */
final class OrderCancelRaceTest extends TestCase
{
    use DatabaseTruncation;

    private const HOLD_SECONDS = 2;

    /** @var array<int, string> */
    protected array $connectionsToTruncate = ['mysql'];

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

        $org = Organization::factory()->itemRental()->create();
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $org->id,
            'quantity_total' => 1,
            'price_per_day' => 100,
        ]);
        $this->order = Order::factory()->offline()->create([
            'organization_id' => $org->id,
            'expires_at' => now()->addDay(),
        ]);
        OrderItem::factory()->create([
            'order_id' => $this->order->id,
            'service_id' => $service->id,
            'quantity' => 1,
            'start_date' => today()->addDays(10)->toDateString(),
            'end_date' => today()->addDays(12)->toDateString(),
        ]);
    }

    #[TestWith(['confirm', 'confirmed'])]
    #[TestWith(['pay', 'paid'])]
    public function test_the_customer_cannot_cancel_what_the_company_has_just_accepted(string $action, string $status): void
    {
        $staleCopy = $this->order->fresh();
        $this->startAndHold($action);

        $this->assertRefused(fn () => $this->orders()->cancel($staleCopy->cancelledBecause(CancellationReason::Customer), 'race'));

        $this->assertProbeSucceeded();
        $this->assertSame($status, $this->order->fresh()->status);
        $this->assertNull($this->order->fresh()->cancelled_at);
    }

    #[TestWith(['confirm'])]
    #[TestWith(['pay'])]
    public function test_the_company_cannot_accept_what_the_customer_has_just_cancelled(string $action): void
    {
        $staleCopy = $this->order->fresh();
        $this->startAndHold('cancel');

        $this->assertRefused(fn () => $action === 'confirm'
            ? $this->orders()->confirm($staleCopy)
            : $this->orders()->recordOfflinePayment($staleCopy, (float) $staleCopy->total_amount, 'cash', null, $staleCopy->user_id));

        $this->assertProbeSucceeded();
        $this->assertSame('cancelled', $this->order->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
    }

    /**
     * approve() locks the request first and the order last. The other process stops between the two,
     * so a cancellation that closed the requests while it holds the order would deadlock here.
     */
    public function test_closing_the_requests_does_not_deadlock_with_an_approval(): void
    {
        $request = $this->pendingExtension();
        $this->startAndHold('extension-locks');

        $this->orders()->cancel($this->order->fresh()->cancelledBecause(CancellationReason::Customer), 'race');

        $this->assertProbeSucceeded();
        $this->assertSame('cancelled', $this->order->fresh()->status);
        $this->assertSame(ExtensionRequestStatus::Rejected, $request->fresh()->status);
    }

    public function test_an_order_can_be_cancelled_right_after_its_extension_was_approved(): void
    {
        $this->orders()->confirm($this->order);
        $request = $this->pendingExtension();
        $this->startAndHold('approve-extension');

        $this->orders()->cancel($this->order->fresh()->cancelledBecause(CancellationReason::Staff), 'race');

        $this->assertProbeSucceeded();
        $this->assertSame('cancelled', $this->order->fresh()->status);
        $this->assertSame(ExtensionRequestStatus::Approved, $request->fresh()->status);
    }

    private function orders(): OrderService
    {
        return app(OrderService::class);
    }

    private function pendingExtension(): OrderItemExtensionRequest
    {
        // Only this migration writes the message about an approval, and the truncation removes it.
        (require database_path('migrations/2026_07_07_000001_seed_rental_extension_email_templates.php'))->up();
        $item = $this->order->items()->sole();

        return OrderItemExtensionRequest::create([
            'organization_id' => $this->order->organization_id,
            'order_id' => $this->order->id,
            'order_item_id' => $item->id,
            'requested_by_user_id' => $this->order->user_id,
            'status' => ExtensionRequestStatus::Pending,
            'original_end_date' => $item->end_date,
            'requested_end_date' => $item->end_date->copy()->addDays(2),
            'additional_days' => 2,
            'additional_amount' => 200,
        ]);
    }

    private function assertRefused(callable $change): void
    {
        $startedAt = microtime(true);

        try {
            $change();
            $this->fail('Both changes went through.');
        } catch (\LogicException) {
            $this->assertGreaterThan(0.5, microtime(true) - $startedAt, 'The second change did not wait for the first one.');
        }
    }

    /** Returns once the other process has made its change and keeps the transaction open. */
    private function startAndHold(string $action): void
    {
        $base = sys_get_temp_dir().'/'.uniqid('cancel_race_', true);
        $this->outFile = $base.'.out';
        $ready = $base.'.ready';

        $this->probe = proc_open([
            PHP_BINARY,
            __DIR__.'/Support/confirm-probe.php',
            '--action='.$action,
            '--order-id='.$this->order->id,
            '--hold-for='.self::HOLD_SECONDS,
            '--hold-until=0',
            '--ready-file='.$ready,
            '--out-file='.$this->outFile,
        ], [1 => ['file', $base.'.log', 'w'], 2 => ['file', $base.'.err', 'w']], $pipes, dirname(__DIR__, 2), null);

        $giveUp = microtime(true) + 15;
        while (! in_array($state = (string) @file_get_contents($ready), ['holding', 'failed'], true)) {
            $this->assertLessThan($giveUp, microtime(true), 'The other process never got the order: '.@file_get_contents($base.'.err'));
            usleep(10_000);
        }
        $this->assertSame('holding', $state, (string) @file_get_contents($this->outFile));
    }

    private function assertProbeSucceeded(): void
    {
        proc_close($this->probe);

        $this->assertSame(['status' => 'ok'], json_decode((string) file_get_contents($this->outFile), true));
    }
}
