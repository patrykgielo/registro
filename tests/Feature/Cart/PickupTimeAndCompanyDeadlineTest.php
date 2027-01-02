<?php

declare(strict_types=1);

namespace Tests\Feature\Cart;

use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Http\Middleware\ResolveTenant;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Location;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use App\Notifications\OrderAcceptedOfflineNotification;
use App\Services\Cart\CartService;
use App\Services\Email\EmailService;
use App\Services\Order\OrderService;
use App\Support\Settings\SettingsManager;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The order keeps its pickup time, and the company answers before the pickup, not after it (owner's decision,
 * 2027-01-01). Wednesday 2027-01-13 is the pickup day unless a test says otherwise. The rule itself, hour by hour:
 * PickupScheduleTest.
 */
class PickupTimeAndCompanyDeadlineTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $customer;

    private Location $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([ThrottleRequests::class]);
        Notification::fake();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->customer = User::factory()->create(['preferred_language' => 'pl']);
        $this->branch = Location::factory()->create([
            'organization_id' => $this->org->id,
            'name' => 'Centrum',
            'opening_hours' => [
                ['label' => 'Pon-Pt', 'hours' => '7-17'],
                ['label' => 'Sobota', 'hours' => '9:00-13:00'],
                ['label' => 'Niedziela', 'hours' => 'Zamknięte'],
            ],
        ]);

        $this->travelTo(CarbonImmutable::parse('2027-01-11 10:15'));
        $this->app['request']->attributes->set('tenant', $this->org);
    }

    private function cart(array $pickupDays = ['2027-01-13'], ?Location $branch = null): Cart
    {
        $cart = Cart::factory()->active()->create([
            'user_id' => $this->customer->id,
            'organization_id' => $this->org->id,
            'location_id' => $branch?->id,
        ]);

        foreach ($pickupDays as $day) {
            $service = Service::factory()->itemRental()->create([
                'organization_id' => $this->org->id,
                'price_per_day' => 100,
                'quantity_total' => 5,
            ]);

            if ($branch !== null) {
                $service->locationStocks()->updateOrCreate(['location_id' => $branch->id], ['quantity' => 5]);
            }

            CartItem::factory()->create([
                'cart_id' => $cart->id,
                'service_id' => $service->id,
                'location_id' => $branch?->id,
                'start_date' => $day,
                'end_date' => $day,
                'quantity' => 1,
                'rental_days' => 1,
                'unit_price' => 100,
                'total_price' => 100,
            ]);
        }

        return $cart;
    }

    private function place(Cart $cart, string $settlement = 'offline', array $extra = []): Order
    {
        return app(CartService::class)->convertToOrder($cart, [
            'customer_email' => 'jan@example.com',
            'customer_first_name' => 'Jan',
            'customer_last_name' => 'Testowy',
            'settlement_method' => $settlement,
            ...$extra,
        ])->fresh();
    }

    private function assertTimes(Order $order, string $pickup, string $deadline): void
    {
        $this->assertSame(
            [$pickup, $deadline],
            [$order->pickup_at?->format('Y-m-d H:i'), $order->expires_at->format('Y-m-d H:i')],
        );
    }

    public function test_the_order_keeps_the_opening_of_its_branch_and_the_deadline_of_the_company(): void
    {
        $this->assertTimes($this->place($this->cart(branch: $this->branch)), '2027-01-13 07:00', '2027-01-12 20:00');
    }

    public function test_the_earliest_of_several_dates_counts(): void
    {
        $order = $this->place($this->cart(['2027-01-20', '2027-01-16', '2027-01-27'], $this->branch));

        $this->assertTimes($order, '2027-01-16 09:00', '2027-01-13 10:15');
    }

    public function test_a_cart_without_a_branch_uses_the_only_branch_of_the_company(): void
    {
        Location::factory()->create(['opening_hours' => [['label' => 'Pon-Nd', 'hours' => '5-23']]]);

        $this->assertTimes($this->place($this->cart()), '2027-01-13 07:00', '2027-01-12 20:00');
    }

    public function test_a_company_without_branches_counts_from_eight(): void
    {
        $this->org = Organization::factory()->equipmentRental()->create();
        $this->app['request']->attributes->set('tenant', $this->org);

        $this->assertTimes($this->place($this->cart()), '2027-01-13 08:00', '2027-01-12 20:00');
    }

    public function test_later_changes_of_the_hours_do_not_touch_the_order(): void
    {
        $order = $this->place($this->cart(branch: $this->branch));

        $this->branch->update([
            'opening_hours' => [['label' => 'Pon-Nd', 'hours' => '12-15']],
            'opening_exceptions' => [['date' => '2027-01-13', 'hours' => null]],
        ]);

        $this->assertTimes($order->fresh(), '2027-01-13 07:00', '2027-01-12 20:00');
    }

    public function test_an_order_for_today_placed_after_opening_gives_the_company_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-13 11:00'));
        $order = $this->place($this->cart(branch: $this->branch));

        $this->assertTimes($order, '2027-01-13 07:00', '2027-01-13 17:00');

        app(OrderService::class)->cleanupExpired();
        $this->assertSame('pending_payment', $order->fresh()->status);
        $this->assertTrue($order->fresh()->canBeConfirmed());

        $this->travelTo(CarbonImmutable::parse('2027-01-13 17:01'));
        app(OrderService::class)->cleanupExpired();
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_an_online_order_keeps_its_twenty_minutes(): void
    {
        $this->assertTimes($this->place($this->cart(branch: $this->branch), 'online'), '2027-01-13 07:00', '2027-01-11 10:35');
    }

    public function test_the_customer_cannot_send_their_own_times(): void
    {
        $order = $this->place($this->cart(branch: $this->branch), extra: [
            'pickup_at' => '2030-01-01 00:00',
            'expires_at' => '2030-01-01 00:00',
        ]);

        $this->assertTimes($order, '2027-01-13 07:00', '2027-01-12 20:00');
    }

    // ---- What people read -----------------------------------------------------------------

    public function test_checkout_names_the_date_the_order_will_get(): void
    {
        $cart = $this->cart(branch: $this->branch);
        $texts = ['pl' => "będzie miała czas na potwierdzenie zamówienia do 12.01.2027\u{00A0}20:00", 'en' => "will have until 12.01.2027\u{00A0}20:00 to confirm the order"];

        foreach ($texts as $locale => $text) {
            app()->setLocale($locale);
            $page = $this->actingAs($this->customer)->inTheCompanysShop()
                ->get(route('checkout.show'))->assertOk()->getContent();

            $this->assertStringContainsString($text, $page);
            $this->assertDoesNotMatchRegularExpression('/\b48[\s\x{00A0}]*h\b/u', $page);
        }

        $this->assertSame('12.01.2027 20:00', $this->place($cart)->expires_at->format('d.m.Y H:i'));
    }

    /** The date on the page follows the cart's branch and the company's setting, like the order's. */
    public function test_checkout_reads_the_branch_of_the_cart_and_the_hours_of_the_company(): void
    {
        Location::factory()->create([
            'organization_id' => $this->org->id,
            'name' => 'Lotnisko',
            'opening_hours' => [['label' => 'Pon-Nd', 'hours' => '6-22']],
        ]);

        $this->travelTo(CarbonImmutable::parse('2027-01-12 19:00'));
        $this->assertCheckoutAndOrderSay('13.01.2027 17:00', $this->cart(branch: $this->branch));

        app(SettingsManager::class)->set('checkout.offline_reservation_hold_hours', 72);
        $this->travelTo(CarbonImmutable::parse('2027-01-11 10:15'));
        $this->assertCheckoutAndOrderSay('14.01.2027 10:15', $this->cart(['2027-01-20'], $this->branch));
    }

    private function assertCheckoutAndOrderSay(string $deadline, Cart $cart): void
    {
        $this->actingAs($this->customer)->inTheCompanysShop()->get(route('checkout.show'))
            ->assertOk()->assertSee('zamówienia do '.str_replace(' ', "\u{00A0}", $deadline));

        $this->assertSame($deadline, $this->place($cart)->expires_at->format('d.m.Y H:i'));
    }

    public function test_both_messages_name_the_same_deadline(): void
    {
        $order = $this->place($this->cart(branch: $this->branch));
        $sent = [];
        $mailer = $this->mock(EmailService::class);
        $mailer->shouldReceive('sendFromTemplate')->twice()->andReturnUsing(function (...$arguments) use (&$sent) {
            $sent[] = $arguments[3];

            return new \App\Models\EmailSend;
        });

        foreach (['customer', 'admin'] as $recipient) {
            (new OrderAcceptedOfflineNotification($order, $recipient))->toEmailService($this->customer, $mailer);
        }

        $this->assertSame('12.01.2027 20:00', $sent[0]['hold_until']);
        $this->assertStringContainsString('Potwierdź zamówienie do 12.01.2027 20:00', $sent[1]['payment_note']);
    }

    public function test_the_panel_warns_when_the_branch_is_closed_on_the_pickup_day(): void
    {
        $sunday = $this->place($this->cart(['2027-01-17'], $this->branch));
        $monday = $this->place($this->cart(['2027-01-18'], $this->branch));
        $warning = ['Oddział zamknięty w dniu odbioru. Potwierdzić mimo to?', 'Oddział „Centrum” jest zamknięty w dniu odbioru (17.01.2027)'];
        $this->actingInPanel();

        Livewire::test(EditOrder::class, ['record' => $sunday->getRouteKey()])
            ->assertSee('Potwierdź zamówienie do 13.01.2027 10:15')
            ->mountAction('confirm')->assertMountedActionModalSee($warning);
        Livewire::test(ListOrders::class)->mountTableAction('confirm', $sunday)->assertMountedActionModalSee($warning);

        Livewire::test(EditOrder::class, ['record' => $monday->getRouteKey()])
            ->mountAction('confirm')
            ->assertMountedActionModalSee('Klient zapłaci przy odbiorze')
            ->assertMountedActionModalSee('Potwierdź')
            ->assertMountedActionModalDontSee('zamknięty w dniu odbioru');
    }

    /** Nothing known is not "closed"; the warning reads the hours as they are now. */
    public function test_the_panel_says_nothing_it_does_not_know(): void
    {
        $order = $this->place($this->cart(branch: $this->branch));
        $this->actingInPanel();
        $window = fn () => Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])->mountAction('confirm');

        $this->branch->update(['opening_hours' => null]);
        $window()->assertMountedActionModalDontSee('jest zamknięty w dniu odbioru');

        $this->branch->update(['name' => '<b>Centrum</b>', 'opening_exceptions' => [['date' => '2027-01-13', 'hours' => null]]]);
        $window()->assertMountedActionModalSee('Oddział „<b>Centrum</b>” jest zamknięty w dniu odbioru (13.01.2027)');

        // An order from before this column: the day is read from its lines.
        $order->forceFill(['pickup_at' => null])->save();
        $window()->assertMountedActionModalSee('jest zamknięty w dniu odbioru (13.01.2027)');
    }

    private function actingInPanel(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']));

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
    }

    private function inTheCompanysShop(): static
    {
        $org = $this->org;

        $this->app->bind(ResolveTenant::class, fn () => new class($org)
        {
            public function __construct(private Organization $org) {}

            public function handle($request, $next)
            {
                $request->attributes->set('tenant', $this->org);

                return $next($request);
            }
        });

        return $this;
    }
}
