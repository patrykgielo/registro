<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Http\Middleware\ResolveTenant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemExtensionRequest;
use App\Models\Organization;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\RentalExtensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The end date of an extension is a calendar day. A value carrying a time zone offset used to lose a day
 * in diffInDays(), so the customer got N days and paid for N-1.
 */
class RentalExtensionDateTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-01-10 12:00:00');
        Notification::fake();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->customer = User::factory()->create();
        $this->service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 3,
            'price_per_day' => 100.00,
            'price_per_day_long' => null,
            'price_threshold_days' => null,
            'price_per_week' => null,
        ]);

        Setting::create([
            'group' => 'rentals',
            'key' => 'rental_extension_enabled',
            'value' => [true],
            'organization_id' => $this->org->id,
        ]);

        $this->withoutMiddleware([ThrottleRequests::class]);
        $this->app->bind(ResolveTenant::class, fn () => new class($this->org)
        {
            public function __construct(private Organization $org) {}

            public function handle($request, $next)
            {
                $request->attributes->set('tenant', $this->org);

                return $next($request);
            }
        });
    }

    /**
     * @return array{0: Order, 1: OrderItem}
     */
    private function orderEndingOn(string $endDate): array
    {
        $order = Order::factory()->paid()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->customer->id,
        ]);

        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'service_id' => $this->service->id,
            'quantity' => 1,
            'start_date' => Carbon::parse($endDate)->subDays(3),
            'end_date' => $endDate,
            'rental_days' => 4,
            'unit_price' => 100.00,
            'total_price' => 400.00,
        ]);

        return [$order, $item];
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function notCalendarDates(): array
    {
        return [
            'offset +14' => ['2027-01-19T00:00:00+14:00'],
            'offset -12' => ['2027-01-19T00:00:00-12:00'],
            'time of day' => ['2027-01-19 23:00:00'],
            'polish order' => ['19.01.2027'],
            'relative words' => ['next friday'],
            'array' => [['2027-01-19']],
        ];
    }

    #[DataProvider('notCalendarDates')]
    public function test_check_rejects_anything_but_a_plain_date(mixed $value): void
    {
        [$order, $item] = $this->orderEndingOn('2027-01-14');

        $this->actingAs($this->customer)
            ->getJson(route('orders.extension.check', [$order, $item]).'?'.http_build_query(['new_end_date' => $value]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['new_end_date']);
    }

    #[DataProvider('notCalendarDates')]
    public function test_store_rejects_anything_but_a_plain_date(mixed $value): void
    {
        [$order, $item] = $this->orderEndingOn('2027-01-14');

        $this->actingAs($this->customer)
            ->post(route('orders.extension.store', [$order, $item]), ['new_end_date' => $value])
            ->assertSessionHasErrors(['new_end_date']);

        $this->assertDatabaseCount('order_item_extension_requests', 0);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function formatMessages(): array
    {
        return [
            'pl' => ['pl', 'Podaj datę zakończenia w formacie RRRR-MM-DD.'],
            'en' => ['en', 'Enter the end date in the YYYY-MM-DD format.'],
        ];
    }

    #[DataProvider('formatMessages')]
    public function test_the_format_error_is_readable(string $locale, string $message): void
    {
        app()->setLocale($locale);
        [$order, $item] = $this->orderEndingOn('2027-01-14');
        $query = http_build_query(['new_end_date' => '2027-01-19T00:00:00+14:00']);

        $this->actingAs($this->customer)
            ->getJson(route('orders.extension.check', [$order, $item]).'?'.$query)
            ->assertJsonPath('errors.new_end_date', [$message]);

        $this->actingAs($this->customer)
            ->post(route('orders.extension.store', [$order, $item]), ['new_end_date' => '2027-01-19T00:00:00+14:00'])
            ->assertSessionHasErrors(['new_end_date' => $message]);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function outOfRange(): array
    {
        return [
            'pl, current end date' => ['pl', '2027-01-14', 'datę późniejszą niż 2027-01-14'],
            'en, current end date' => ['en', '2027-01-14', 'a date after 2027-01-14'],
            'pl, two years ahead' => ['pl', '2029-01-10', 'datę wcześniejszą niż 2029-01-10'],
            'en, two years ahead' => ['en', '2029-01-10', 'a date before 2029-01-10'],
        ];
    }

    #[DataProvider('outOfRange')]
    public function test_the_limits_stay(string $locale, string $value, string $message): void
    {
        app()->setLocale($locale);
        [$order, $item] = $this->orderEndingOn('2027-01-14');

        $response = $this->actingAs($this->customer)
            ->getJson(route('orders.extension.check', [$order, $item]).'?new_end_date='.$value)
            ->assertUnprocessable();

        $this->assertStringContainsString($message, $response->json('errors.new_end_date.0'));
    }

    /**
     * Clocks move on 2027-03-28 and 2027-10-31 in Europe/Warsaw.
     *
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function clockChanges(): array
    {
        return [
            'spring, over the night' => ['2027-03-27', '2027-03-28', 1],
            'spring, across' => ['2027-03-27', '2027-03-29', 2],
            'spring, two weeks' => ['2027-03-20', '2027-04-03', 14],
            'autumn, over the night' => ['2027-10-30', '2027-10-31', 1],
            'autumn, across' => ['2027-10-30', '2027-11-01', 2],
            'autumn, two weeks' => ['2027-10-23', '2027-11-06', 14],
        ];
    }

    #[DataProvider('clockChanges')]
    public function test_check_and_store_count_calendar_days_across_a_clock_change(string $end, string $newEnd, int $days): void
    {
        $this->assertSame('Europe/Warsaw', config('app.timezone'));
        [$order, $item] = $this->orderEndingOn($end);

        $this->actingAs($this->customer)
            ->getJson(route('orders.extension.check', [$order, $item]).'?new_end_date='.$newEnd)
            ->assertOk()
            ->assertJsonPath('additional_days', $days)
            ->assertJsonPath('estimated_amount', $days * 100);

        $this->actingAs($this->customer)
            ->post(route('orders.extension.store', [$order, $item]), ['new_end_date' => $newEnd])
            ->assertSessionHasNoErrors();

        $request = OrderItemExtensionRequest::sole();
        $this->assertSame($days, $request->additional_days);
        $this->assertSame($days * 100.0, (float) $request->additional_amount);
        $this->assertSame($newEnd, $request->requested_end_date->toDateString());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notNormalised(): array
    {
        return [
            'offset +14' => ['2027-01-19T00:00:00+14:00'],
            'offset -12' => ['2027-01-19T23:00:00-12:00'],
            'late in the day' => ['2027-01-19 23:59:59'],
        ];
    }

    #[DataProvider('notNormalised')]
    public function test_the_service_counts_the_written_day_whatever_the_caller_passes(string $value): void
    {
        [, $item] = $this->orderEndingOn('2027-01-14');
        $given = Carbon::parse($value);
        $before = $given->toIso8601String();

        $request = app(RentalExtensionService::class)->requestExtension($item, $this->customer, $given, null)->fresh();

        $this->assertSame(5, $request->additional_days);
        $this->assertSame(500.0, (float) $request->additional_amount);
        $this->assertSame('2027-01-19', $request->requested_end_date->toDateString());
        $this->assertSame($before, $given->toIso8601String(), 'the caller\'s object must not be changed');
    }
}
