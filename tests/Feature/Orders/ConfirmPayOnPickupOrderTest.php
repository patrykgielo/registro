<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Events\OrderAcceptedOffline;
use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\EmailSend;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\OrderConfirmedNotification;
use App\Notifications\OrderPaidNotification;
use App\Services\Email\EmailGatewayInterface;
use App\Services\Email\EmailService;
use App\Services\Order\OrderService;
use Asantibanez\LaravelEloquentStateMachines\Exceptions\TransitionNotAllowedException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The company confirms a pay-at-pickup order. A confirmed order keeps its equipment until pickup;
 * without a confirmation the order is cancelled when the hold ends (owner's decision, 2027-01-01).
 */
class ConfirmPayOnPickupOrderTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $customer;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->customer = User::factory()->create(['preferred_language' => 'pl']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']));
    }

    private function pickupOrder(array $attributes = []): Order
    {
        $order = Order::factory()->offline()->pendingPayment()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->customer->id,
            'customer_email' => $this->customer->email,
            'total_amount' => 300,
            'expires_at' => now()->addHours(48),
            ...$attributes,
        ]);

        OrderItem::factory()->create(['order_id' => $order->id]);

        return $order;
    }

    private function confirmedOrder(): Order
    {
        return $this->orders()->confirm($this->pickupOrder());
    }

    private function orders(): OrderService
    {
        return app(OrderService::class);
    }

    private function blocksEquipment(Order $order): bool
    {
        return OrderItem::blockingAvailability()->where('order_items.order_id', $order->id)->exists();
    }

    private function actingInPanel(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);
    }

    private function fakeMailGateway(): void
    {
        $gateway = Mockery::mock(EmailGatewayInterface::class);
        $gateway->shouldReceive('send')->andReturnTrue();
        $this->app->instance(EmailGatewayInterface::class, $gateway);
        $this->app->forgetInstance(EmailService::class);
    }

    // ---- The hold -------------------------------------------------------------------------

    public function test_a_confirmed_order_outlives_the_hold_and_keeps_its_equipment(): void
    {
        Notification::fake();
        $order = $this->confirmedOrder();

        $this->travel(30)->days();

        $this->assertSame(0, $this->orders()->cleanupExpired());
        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertNull($order->fresh()->paid_at);
        $this->assertTrue($this->blocksEquipment($order));
        Notification::assertSentTo($this->customer, OrderConfirmedNotification::class);
    }

    public function test_an_order_nobody_confirmed_is_cancelled_when_the_hold_ends(): void
    {
        Notification::fake();
        $order = $this->pickupOrder();

        $this->travel(49)->hours();

        $this->assertFalse($this->blocksEquipment($order));
        $this->assertSame(1, $this->orders()->cleanupExpired());
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_an_order_cannot_be_confirmed_after_the_hold_ended(): void
    {
        $order = $this->pickupOrder();
        $this->travel(49)->hours();

        try {
            $this->orders()->confirm($order);
            $this->fail('An expired order was confirmed.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('Minął czas na potwierdzenie', $e->getMessage());
        }

        $this->assertSame('pending_payment', $order->fresh()->status);
    }

    public function test_a_payment_cannot_bring_back_an_order_whose_hold_ended(): void
    {
        $this->actingInPanel();
        $order = $this->pickupOrder();
        Livewire::test(ListOrders::class)->assertTableActionVisible('record_offline_payment', $order);

        $this->travel(49)->hours();

        Livewire::test(ListOrders::class)->assertTableActionHidden('record_offline_payment', $order);
        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('record_offline_payment')
            ->assertSee('Minął czas na potwierdzenie');

        try {
            $this->orders()->recordOfflinePayment($order, 300.0, 'cash', null, $this->admin->id);
            $this->fail('A payment was recorded on an expired order.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('Nie przyjmuj wpłaty', $e->getMessage());
        }

        $this->assertSame('pending_payment', $order->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_confirming_reads_the_order_again_instead_of_trusting_the_open_page(): void
    {
        Notification::fake();
        $openInPanel = $this->pickupOrder();
        $this->orders()->cancel(Order::findOrFail($openInPanel->id), 'Anulowane przez klienta');

        $this->expectException(\LogicException::class);

        $this->orders()->confirm($openInPanel);
    }

    // ---- Online orders --------------------------------------------------------------------

    public function test_an_unpaid_online_order_cannot_be_confirmed(): void
    {
        $order = $this->pickupOrder(['settlement_method' => 'online']);

        try {
            $this->orders()->confirm($order);
            $this->fail('An unpaid online order was confirmed.');
        } catch (\LogicException) {
            $this->assertSame('pending_payment', $order->fresh()->status);
        }

        $this->expectException(TransitionNotAllowedException::class);
        $order->status()->transitionTo('confirmed');
    }

    public function test_a_paid_order_is_still_confirmed_as_before(): void
    {
        Notification::fake();
        $order = $this->pickupOrder(['settlement_method' => 'online', 'status' => 'paid', 'paid_at' => now()]);

        $this->assertSame('confirmed', $this->orders()->confirm($order)->fresh()->status);
        Notification::assertSentTo($this->customer, OrderConfirmedNotification::class);
    }

    // ---- Payment and handover -------------------------------------------------------------

    public function test_the_payment_is_recorded_once_on_a_confirmed_order(): void
    {
        Notification::fake();
        $order = $this->confirmedOrder();

        $this->orders()->recordOfflinePayment($order, 300.0, 'cash', null, $this->admin->id);

        $order->refresh();
        $this->assertSame('confirmed', $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'amount' => 30000, 'status' => 'success']);

        try {
            $this->orders()->recordOfflinePayment($order, 300.0, 'cash', null, $this->admin->id);
            $this->fail('The payment was recorded twice.');
        } catch (\LogicException) {
            $this->assertDatabaseCount('payments', 1);
        }
    }

    public function test_the_equipment_is_handed_over_only_after_the_payment(): void
    {
        Notification::fake();
        $order = $this->confirmedOrder();

        try {
            $this->orders()->handOver($order, []);
            $this->fail('The equipment was handed over without a payment.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('Najpierw odnotuj wpłatę', $e->getMessage());
        }

        $this->orders()->recordOfflinePayment($order, 300.0, 'cash', null, $this->admin->id);

        $this->assertSame('in_progress', $this->orders()->handOver($order, [])->fresh()->status);
    }

    public function test_the_company_is_not_asked_to_confirm_an_order_it_already_confirmed(): void
    {
        Notification::fake();
        $order = $this->confirmedOrder();

        $this->orders()->recordOfflinePayment($order, 300.0, 'cash', null, $this->admin->id);

        Notification::assertSentTo($this->customer, OrderPaidNotification::class);
        Notification::assertNotSentTo($this->org->owner, OrderPaidNotification::class);
    }

    // ---- Panel ----------------------------------------------------------------------------

    public function test_the_order_page_leads_from_confirmation_through_payment_to_handover(): void
    {
        Notification::fake();
        $this->actingInPanel();
        $order = $this->pickupOrder();

        Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('confirm')
            ->assertSee('Potwierdź zamówienie do '.$order->expires_at->format('d.m.Y H:i'))
            ->assertActionHidden('mark_in_progress')
            ->callAction('confirm')
            ->assertActionHidden('confirm')
            ->assertActionHidden('mark_in_progress')
            ->assertActionVisible('record_offline_payment')
            ->assertSee('Gdy klient zapłaci, kliknij „Odnotuj wpłatę”')
            ->callAction('record_offline_payment', ['amount' => 300, 'method' => 'cash'])
            ->assertHasNoActionErrors()
            ->assertActionHidden('record_offline_payment')
            ->assertActionVisible('mark_in_progress');

        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_the_order_list_shows_what_is_left_to_do(): void
    {
        Notification::fake();
        $this->actingInPanel();
        $waiting = $this->pickupOrder();
        $expired = $this->pickupOrder(['expires_at' => now()->subMinute()]);
        $online = $this->pickupOrder(['settlement_method' => 'online']);

        Livewire::test(ListOrders::class)
            ->assertSee('Czeka na potwierdzenie')
            ->assertSee('Potwierdź do '.$waiting->expires_at->format('d.m.Y H:i'))
            ->assertSee('Minął czas na potwierdzenie')
            ->assertTableActionHidden('confirm', $expired)
            ->assertTableActionHidden('confirm', $online)
            ->callTableAction('confirm', $waiting)
            ->assertSee('Zapłata przy odbiorze')
            ->assertTableActionHidden('mark_in_progress', $waiting);

        $this->assertSame('confirmed', $waiting->fresh()->status);
    }

    // ---- What the customer and the company read -------------------------------------------

    public static function locales(): array
    {
        return [
            'pl' => ['pl', 'Czeka na potwierdzenie', 'Wypożyczalnia ma czas na potwierdzenie do', 'Wypożyczalnia potwierdziła zamówienie', 'zostało opłacone'],
            'en' => ['en', 'Awaiting confirmation', 'The rental company has until', 'The rental company has confirmed the order', 'has been paid'],
        ];
    }

    #[DataProvider('locales')]
    public function test_the_customer_pages_tell_waiting_confirmed_and_paid_apart(string $locale, string $badge, string $waiting, string $confirmed, string $paid): void
    {
        Notification::fake();
        app()->setLocale($locale);
        $this->actingAsTenant($this->org);
        $order = $this->pickupOrder();
        $deadline = $order->expires_at->format('d.m.Y H:i');
        $visit = fn (string $route, array $parameters) => $this->actingAs($this->customer)
            ->get(route($route, $parameters))
            ->assertOk();

        $visit('orders.index', [])->assertSee($badge);
        $visit('orders.show', ['order' => $order])->assertSee($badge)->assertSee($waiting)->assertSee($deadline);
        $visit('checkout.return', ['order' => $order->id])->assertSee($waiting)->assertSee($deadline)->assertDontSee($paid);

        $this->orders()->confirm($order);

        $visit('orders.index', [])->assertDontSee($badge);
        $visit('orders.show', ['order' => $order])->assertSee($confirmed)->assertDontSee($waiting)->assertDontSee($badge);
        $visit('checkout.return', ['order' => $order->id])->assertSee($confirmed)->assertDontSee($deadline)->assertDontSee($paid);

        $this->orders()->recordOfflinePayment($order, 300.0, 'cash', null, $this->admin->id);

        $visit('orders.show', ['order' => $order])->assertDontSee($confirmed);
        $visit('checkout.return', ['order' => $order->id])->assertSee($paid);
    }

    #[TestWith(['pl'])]
    #[TestWith(['en'])]
    public function test_the_checkout_promises_what_will_happen(string $locale): void
    {
        app()->setLocale($locale);
        $texts = implode(' ', [
            __('checkout.pay_offline_hint', ['date' => '12.01.2027 20:00']),
            __('checkout.next_offline_1'),
            __('checkout.next_offline_2', ['date' => '12.01.2027 20:00']),
            __('checkout.next_offline_3'),
        ]);

        $this->assertStringContainsString(['pl' => 'Bez potwierdzenia zamówienie zostanie automatycznie anulowane', 'en' => 'Without confirmation it will be cancelled automatically'][$locale], $texts);
        $this->assertStringNotContainsString(['pl' => 'nie odbierzesz sprzętu w tym czasie', 'en' => 'do not collect the equipment within that time'][$locale], $texts);
        $this->assertStringNotContainsString(':hours', $texts);
        $this->assertStringNotContainsString(':date', $texts);
    }

    public function test_both_messages_about_a_new_order_name_the_deadline(): void
    {
        $this->fakeMailGateway();
        $this->org->owner->update(['preferred_language' => 'pl']);
        $order = $this->pickupOrder();
        $deadline = $order->expires_at->format('d.m.Y H:i');

        event(new OrderAcceptedOffline($order));

        $body = fn (string $key): string => EmailSend::where('template_key', $key)->firstOrFail()->body_html;
        $this->assertStringContainsString("Potwierdź zamówienie do {$deadline}", $body('admin-new-order'));
        $this->assertStringNotContainsString('..', EmailSend::where('template_key', 'admin-new-order')->firstOrFail()->body_text);
        $this->assertStringContainsString('Czeka na potwierdzenie do:</strong> '.$deadline, $body('order-accepted-offline'));
        $this->assertStringContainsString('Bez potwierdzenia', $body('order-accepted-offline'));
    }

    public function test_no_message_leaves_when_the_change_is_rolled_back(): void
    {
        $email = Mockery::mock(EmailService::class);
        $email->shouldNotReceive('sendFromTemplate');
        $this->app->instance(EmailService::class, $email);
        $order = $this->pickupOrder();

        try {
            DB::transaction(function () use ($order): void {
                $this->orders()->cancel($this->orders()->confirm($order), 'Test');
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame('pending_payment', $order->fresh()->status);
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
