<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Enums\CancellationReason;
use App\Enums\ExtensionRequestStatus;
use App\Events\OrderCancelled;
use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Jobs\CancelInFlightObligationsJob;
use App\Models\EmailSend;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemExtensionRequest;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\AdminOrderCancelledNotification;
use App\Notifications\RentalExtensionRejectedNotification;
use App\Services\Email\EmailGatewayInterface;
use App\Services\Email\EmailService;
use App\Services\Order\OrderService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who may cancel an order and when, and what the customer and the company read about it. The
 * simultaneous cases need two MySQL connections: tests/Concurrency/OrderCancelRaceTest.
 */
class OrderCancellationTest extends TestCase
{
    use RefreshDatabase;

    private const INTERNAL_NOTE = 'Klient zalega z kaucja, notatka wewnetrzna';

    private Organization $org;

    private User $customer;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->org->owner->update(['preferred_language' => 'pl']);
        $this->customer = User::factory()->create(['preferred_language' => 'pl']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']));
    }

    private function order(string $status = 'pending_payment', array $attributes = []): Order
    {
        $order = Order::factory()->offline()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->customer->id,
            'customer_email' => $this->customer->email,
            'total_amount' => 300,
            'status' => $status,
            'expires_at' => now()->addHours(48),
            ...$attributes,
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'service_name' => 'Mlot wyburzeniowy']);

        return $order;
    }

    /** By name, so that the file still loads on code without the enum (scripts/local/red-run.sh). */
    private function reason(string $name): CancellationReason
    {
        return constant(CancellationReason::class.'::'.$name);
    }

    private function orders(): OrderService
    {
        return app(OrderService::class);
    }

    private function deliverMail(): void
    {
        $gateway = Mockery::mock(EmailGatewayInterface::class);
        $gateway->shouldReceive('send')->andReturnTrue();
        $this->app->instance(EmailGatewayInterface::class, $gateway);
        $this->app->forgetInstance(EmailService::class);
    }

    private function mail(string $key): EmailSend
    {
        return EmailSend::where('template_key', $key)->sole();
    }

    private function pendingExtension(Order $order): OrderItemExtensionRequest
    {
        $item = $order->items()->firstOrFail();

        return OrderItemExtensionRequest::create([
            'organization_id' => $order->organization_id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'requested_by_user_id' => $this->customer->id,
            'status' => ExtensionRequestStatus::Pending,
            'original_end_date' => '2027-03-10',
            'requested_end_date' => '2027-03-12',
            'additional_days' => 2,
            'additional_amount' => 200,
        ]);
    }

    // ---- Who may cancel what ---------------------------------------------------------------

    public static function refusedCancellations(): array
    {
        return [
            'customer, confirmed meanwhile' => ['Customer', 'confirmed'],
            'customer, paid meanwhile' => ['Customer', 'paid'],
            'customer, handed over meanwhile' => ['Customer', 'in_progress'],
            'job, confirmed meanwhile' => ['CompanyTimeout', 'confirmed'],
            'job, paid meanwhile' => ['PaymentTimeout', 'paid'],
            'staff, handed over meanwhile' => ['Staff', 'in_progress'],
            'closing, already finished' => ['Closing', 'completed'],
        ];
    }

    /** The caller holds a copy read before the change, as every request does. */
    #[DataProvider('refusedCancellations')]
    public function test_a_change_made_in_the_meantime_is_not_overwritten(string $reasonName, string $meanwhile): void
    {
        $reason = $this->reason($reasonName);
        Notification::fake();
        $order = $this->order();
        $staleCopy = $order->fresh();
        DB::table('orders')->where('id', $order->id)->update(['status' => $meanwhile]);

        try {
            $this->orders()->cancel($staleCopy->cancelledBecause($reason), 'Test');
            $this->fail("The order was cancelled although it is '{$meanwhile}'.");
        } catch (\LogicException $e) {
            $this->assertStringContainsString("Zamówienie o statusie '{$meanwhile}' nie może zostać anulowane", $e->getMessage());
        }

        $this->assertSame($meanwhile, $order->fresh()->status);
        $this->assertNull($order->fresh()->cancelled_at);
        Notification::assertNothingSent();
    }

    #[TestWith(['Staff', 'paid'])]
    #[TestWith(['Staff', 'confirmed'])]
    #[TestWith(['Closing', 'in_progress'])]
    public function test_staff_and_closing_keep_what_they_could_cancel(string $reasonName, string $status): void
    {
        $reason = $this->reason($reasonName);
        Notification::fake();

        $cancelled = $this->orders()->cancel($this->order($status)->cancelledBecause($reason), 'Test');

        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertNotNull($cancelled->fresh()->cancelled_at);
    }

    public function test_the_customer_sees_a_refusal_when_the_company_was_faster(): void
    {
        $this->actingAsTenant($this->org);
        $order = $this->order();
        $this->mock(OrderService::class)->shouldReceive('cancel')->once()->andThrow(new \LogicException('confirmed'));

        $this->actingAs($this->customer)->post(route('orders.cancel', $order))->assertForbidden();
    }

    public function test_one_failing_order_does_not_stop_the_cleanup(): void
    {
        Notification::fake();
        $failing = $this->order(attributes: ['expires_at' => now()->subHour()]);
        $next = $this->order(attributes: ['expires_at' => now()->subHour()]);
        Event::listen(OrderCancelled::class, function (OrderCancelled $event) use ($failing): void {
            if ($event->order->is($failing)) {
                throw new \RuntimeException('broken order');
            }
        });

        $this->assertSame(1, $this->orders()->cleanupExpired());
        $this->assertSame('pending_payment', $failing->fresh()->status);
        $this->assertSame('cancelled', $next->fresh()->status);
    }

    // ---- What the customer reads -----------------------------------------------------------

    #[TestWith(['company_timeout', 'pl', 'Wypożyczalnia nie potwierdziła zamówienia'])]
    #[TestWith(['company_timeout', 'en', 'did not confirm the order'])]
    #[TestWith(['payment_timeout', 'pl', 'Nie otrzymaliśmy płatności'])]
    #[TestWith(['payment_timeout', 'en', 'did not receive the payment'])]
    #[TestWith(['customer', 'pl', 'na Państwa prośbę'])]
    #[TestWith(['customer', 'en', 'at your request'])]
    #[TestWith(['staff', 'pl', 'Zamówienie anulowała wypożyczalnia'])]
    #[TestWith(['staff', 'en', 'The rental company cancelled the order'])]
    #[TestWith(['closing', 'pl', 'nie obsługuje już zamówień przez internet'])]
    #[TestWith(['closing', 'en', 'no longer takes online orders'])]
    public function test_the_customer_reads_the_real_reason(string $code, string $locale, string $sentence): void
    {
        $this->deliverMail();
        $this->customer->update(['preferred_language' => $locale]);
        $expired = ['expires_at' => now()->subHour()];

        $order = $this->order(attributes: match ($code) {
            'company_timeout' => $expired,
            'payment_timeout' => [...$expired, 'settlement_method' => 'online'],
            default => [],
        });

        match ($code) {
            'company_timeout', 'payment_timeout' => $this->orders()->cleanupExpired(),
            'customer' => $this->cancelAsCustomer($order),
            'staff' => $this->cancelInPanel($order, ['reason' => self::INTERNAL_NOTE]),
            'closing' => (new CancelInFlightObligationsJob($this->org->id, 'Zamknięcie działalności'))->handle($this->orders()),
        };

        $mail = $this->mail('order-cancelled');
        foreach ([$mail->body_html, $mail->body_text] as $body) {
            $this->assertStringContainsString($sentence, $body);
            foreach (['TTL', 'Nie podano powodu', self::INTERNAL_NOTE, 'orders.cancellation', '..'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $body);
            }
        }
        $this->assertSame($this->customer->email, $mail->recipient_email);
        $this->assertSame($code, $order->status()->history()->where('to', 'cancelled')->sole()->getCustomProperty('reason_code'));
    }

    public function test_every_reason_has_its_own_sentence_in_both_languages(): void
    {
        foreach (['pl', 'en'] as $locale) {
            $sentences = array_map(fn (CancellationReason $reason): string => $reason->sentenceForCustomer($locale), CancellationReason::cases());

            $this->assertCount(count(CancellationReason::cases()), array_unique($sentences));
            $this->assertStringNotContainsString('orders.', implode(' ', $sentences));
        }
        foreach (CancellationReason::cases() as $reason) {
            $this->assertNotSame($reason->sentenceForCustomer('pl'), $reason->sentenceForCustomer('en'));
        }
    }

    public function test_the_message_from_staff_reaches_the_customer_as_plain_text(): void
    {
        $this->deliverMail();
        $order = $this->order('confirmed');

        $this->cancelInPanel($order, ['reason' => self::INTERNAL_NOTE, 'customer_message' => 'Sprzęt <b>zepsuł się</b> wczoraj']);

        $mail = $this->mail('order-cancelled');
        $this->assertStringContainsString('Sprzęt &lt;b&gt;zepsuł się&lt;/b&gt; wczoraj', $mail->body_html);
        $this->assertStringNotContainsString(self::INTERNAL_NOTE, $mail->body_html.$mail->body_text);
        $history = $order->status()->history()->where('to', 'cancelled')->sole();
        $this->assertSame(self::INTERNAL_NOTE, $history->getCustomProperty('reason'));
        $this->assertStringNotContainsString('wczoraj', json_encode($history->custom_properties, JSON_UNESCAPED_UNICODE));
    }

    // ---- What the company reads ------------------------------------------------------------

    #[TestWith(['pl', 'Klient anulował zamówienie', 'Zobacz zamówienie'])]
    #[TestWith(['en', 'The customer cancelled the order', 'View Order'])]
    public function test_the_company_learns_that_the_customer_cancelled(string $locale, string $sentence, string $button): void
    {
        $this->deliverMail();
        $this->org->owner->update(['preferred_language' => $locale]);
        $order = $this->order();

        $this->cancelAsCustomer($order);

        $mail = $this->mail('admin-order-cancelled');
        $this->assertSame($this->org->owner->email, $mail->recipient_email);
        $this->assertStringContainsString($order->order_number, $mail->subject);
        foreach ([$sentence, 'Mlot wyburzeniowy', $button, '/admin/orders/'.$order->id] as $expected) {
            $this->assertStringContainsString($expected, $mail->body_html);
        }
        $this->assertStringNotContainsString('{{', $mail->subject.$mail->body_html.$mail->body_text);
    }

    #[TestWith(['offline', 'Minął czas na potwierdzenie zamówienia'])]
    #[TestWith(['online', 'Klient nie zapłacił w wyznaczonym czasie'])]
    public function test_the_company_learns_that_the_deadline_passed(string $settlement, string $sentence): void
    {
        $this->deliverMail();
        $this->order(attributes: ['expires_at' => now()->subHour(), 'settlement_method' => $settlement]);

        $this->orders()->cleanupExpired();

        $this->assertStringContainsString($sentence, $this->mail('admin-order-cancelled')->body_html);
    }

    #[TestWith(['Staff', true])]
    #[TestWith(['Closing', true])]
    #[TestWith(['PaymentFailed', false])]
    #[TestWith(['Customer', false])]
    public function test_the_company_gets_no_message_about_its_own_decision_or_a_silent_cancellation(string $reasonName, bool $notify): void
    {
        $reason = $this->reason($reasonName);
        Notification::fake();

        $this->orders()->cancel($this->order()->cancelledBecause($reason), 'Test', notify: $notify);

        Notification::assertSentTimes(AdminOrderCancelledNotification::class, 0);
    }

    // ---- Extension requests ----------------------------------------------------------------

    public function test_open_extension_requests_are_closed_with_the_order(): void
    {
        Notification::fake();
        $order = $this->order('confirmed');
        $open = $this->pendingExtension($order);
        $approved = tap($this->pendingExtension($order))->update(['status' => ExtensionRequestStatus::Approved]);
        $other = $this->pendingExtension($this->order('confirmed'));

        $this->orders()->cancel($order->cancelledBecause(CancellationReason::Staff), 'Test');

        $this->assertSame(ExtensionRequestStatus::Rejected, $open->fresh()->status);
        $this->assertNotEmpty($open->fresh()->rejection_reason);
        $this->assertSame(ExtensionRequestStatus::Approved, $approved->fresh()->status);
        $this->assertSame(ExtensionRequestStatus::Pending, $other->fresh()->status);
        Notification::assertSentTimes(RentalExtensionRejectedNotification::class, 0);
    }

    public function test_extension_requests_wait_for_the_cancellation_to_be_final(): void
    {
        Notification::fake();
        $order = $this->order('confirmed');
        $request = $this->pendingExtension($order);

        try {
            DB::transaction(function () use ($order, $request): void {
                $this->orders()->cancel($order->cancelledBecause(CancellationReason::Staff), 'Test');
                $this->assertSame(ExtensionRequestStatus::Pending, $request->fresh()->status);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertSame(ExtensionRequestStatus::Pending, $request->fresh()->status);
    }

    /** The order is cancelled even when its message cannot be sent, so nothing else may be left half done. */
    public function test_a_message_that_cannot_be_sent_leaves_no_open_request_and_no_stale_page(): void
    {
        $gateway = Mockery::mock(EmailGatewayInterface::class);
        $gateway->shouldReceive('send')->andThrow(new \RuntimeException('no connection'));
        $this->app->instance(EmailGatewayInterface::class, $gateway);
        $this->app->forgetInstance(EmailService::class);
        $order = $this->order('confirmed');
        $request = $this->pendingExtension($order);

        $this->cancelInPanel($order, ['reason' => self::INTERNAL_NOTE]);

        $this->assertSame(ExtensionRequestStatus::Rejected, $request->fresh()->status);
    }

    // ---- Panel -----------------------------------------------------------------------------

    public function test_both_cancel_forms_say_who_reads_which_field(): void
    {
        $this->actingInPanel();
        $order = $this->order();

        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])
            ->mountAction('cancel')
            ->assertMountedActionModalSee(['klient zobaczy tę treść', 'klient go nie zobaczy', 'Wróć']);

        Livewire::test(ListOrders::class)
            ->mountTableAction('cancel', $order)
            ->assertMountedActionModalSee(['klient zobaczy tę treść', 'klient go nie zobaczy', 'Wróć']);
    }

    public function test_cancelling_from_the_list_passes_the_message_on(): void
    {
        $this->deliverMail();
        $this->actingInPanel();
        $order = $this->order();

        Livewire::test(ListOrders::class)
            ->callTableAction('cancel', $order, ['reason' => self::INTERNAL_NOTE, 'customer_message' => 'Zapraszamy za tydzień.'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('cancelled', $order->fresh()->status);
        $mail = $this->mail('order-cancelled');
        $this->assertStringContainsString('Zapraszamy za tydzień', $mail->body_html);
        $this->assertStringNotContainsString('tydzień..', $mail->body_text);
    }

    private function cancelInPanel(Order $order, array $data): void
    {
        $this->actingInPanel();

        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('cancel', $data)
            ->assertHasNoActionErrors()
            ->assertActionHidden('cancel')
            ->assertActionHidden('confirm');

        $this->assertSame('cancelled', $order->fresh()->status);
    }

    private function actingInPanel(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);
    }

    private function cancelAsCustomer(Order $order): void
    {
        $this->actingAsTenant($this->org);

        $this->actingAs($this->customer)
            ->post(route('orders.cancel', $order))
            ->assertRedirect(route('orders.show', $order));
    }

    private function actingAsTenant(Organization $org): void
    {
        $this->app->bind(\App\Http\Middleware\ResolveTenant::class, fn () => new class($org)
        {
            public function __construct(private Organization $org) {}

            public function handle($request, $next)
            {
                $request->attributes->set('tenant', $this->org);

                return $next($request);
            }
        });
    }
}
