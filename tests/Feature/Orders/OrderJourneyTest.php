<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Enums\CancellationReason;
use App\Enums\OrderParty;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Order\OrderService;
use App\Support\Rental\OrderJourney;
use App\Support\Rental\OrderJourneyWording;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderJourneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-01-02 10:00');
        Notification::fake();
    }

    /** @param array<string, mixed> $attributes */
    private function order(string $settlement, string $status, array $attributes = []): Order
    {
        $order = Order::factory()->create($attributes + [
            'settlement_method' => $settlement,
            'status' => $status,
            'expires_at' => '2027-01-04 20:00',
        ]);

        $this->item($order, '2027-01-05', '2027-01-08');

        return $order;
    }

    private function item(Order $order, string $start, string $end): OrderItem
    {
        return OrderItem::factory()->create(['order_id' => $order->id, 'start_date' => $start, 'end_date' => $end]);
    }

    /** @return list<string> headline, summary in one line, then every step */
    private function words(Order $order, OrderParty $reader = OrderParty::Customer, string $language = 'pl'): array
    {
        $wording = new OrderJourneyWording(OrderJourney::of($order), $reader, $language);

        return [
            $wording->headline(),
            implode(' ', $wording->summary()),
            ...array_map(fn (array $step): string => $step['title'].': '.$step['state'], $wording->steps()),
        ];
    }

    /** @return array<string, array{string, string, array<string, mixed>, list<string>}> */
    public static function stages(): array
    {
        return [
            'pay at pickup, waits for the company' => ['offline', 'pending_payment', [], [
                'Krok 2 z 4: Potwierdzenie przez wypożyczalnię',
                'Teraz kolej na wypożyczalnię. Termin: do 04.01.2027 20:00. Potem: Odbiór sprzętu i zapłata, 05.01.2027.',
                'Złożenie zamówienia: Gotowe, 02.01.2027',
                'Potwierdzenie przez wypożyczalnię: Teraz, do 04.01.2027 20:00',
                'Odbiór sprzętu i zapłata: Później, 05.01.2027',
                'Zwrot sprzętu: Później, 08.01.2027',
            ]],
            'pay at pickup, confirmed' => ['offline', 'confirmed', [], [
                'Krok 3 z 4: Odbiór sprzętu i zapłata',
                'Teraz Twoja kolej. Termin: 05.01.2027. Potem: Zwrot sprzętu, 08.01.2027.',
                'Złożenie zamówienia: Gotowe, 02.01.2027',
                'Potwierdzenie przez wypożyczalnię: Gotowe',
                'Odbiór sprzętu i zapłata: Teraz, 05.01.2027',
                'Zwrot sprzętu: Później, 08.01.2027',
            ]],
            'pay at pickup, paid before the pickup' => ['offline', 'confirmed', ['paid_at' => '2027-01-02 09:00'], [
                'Krok 3 z 4: Odbiór sprzętu',
                'Teraz Twoja kolej. Termin: 05.01.2027. Potem: Zwrot sprzętu, 08.01.2027.',
                'Złożenie zamówienia: Gotowe, 02.01.2027',
                'Potwierdzenie przez wypożyczalnię: Gotowe',
                'Odbiór sprzętu: Teraz, 05.01.2027',
                'Zwrot sprzętu: Później, 08.01.2027',
            ]],
            'online, waits for the payment' => ['online', 'pending_payment', ['expires_at' => '2027-01-02 10:20'], [
                'Krok 2 z 5: Płatność online',
                'Teraz Twoja kolej. Termin: do 02.01.2027 10:20. Potem: Potwierdzenie przez wypożyczalnię.',
                'Złożenie zamówienia: Gotowe, 02.01.2027',
                'Płatność online: Teraz, do 02.01.2027 10:20',
                'Potwierdzenie przez wypożyczalnię: Później',
                'Odbiór sprzętu: Później, 05.01.2027',
                'Zwrot sprzętu: Później, 08.01.2027',
            ]],
            'online, paid: the old payment deadline is not a deadline for the company' => ['online', 'paid', ['paid_at' => '2027-01-02 10:05'], [
                'Krok 3 z 5: Potwierdzenie przez wypożyczalnię',
                'Teraz kolej na wypożyczalnię. Potem: Odbiór sprzętu, 05.01.2027.',
                'Złożenie zamówienia: Gotowe, 02.01.2027',
                'Płatność online: Gotowe, 02.01.2027',
                'Potwierdzenie przez wypożyczalnię: Teraz',
                'Odbiór sprzętu: Później, 05.01.2027',
                'Zwrot sprzętu: Później, 08.01.2027',
            ]],
            'handed over: nobody recorded the day, so no day is shown' => ['offline', 'in_progress', [], [
                'Krok 4 z 4: Zwrot sprzętu',
                'Teraz Twoja kolej. Termin: 08.01.2027.',
                'Złożenie zamówienia: Gotowe, 02.01.2027',
                'Potwierdzenie przez wypożyczalnię: Gotowe',
                'Odbiór sprzętu: Gotowe',
                'Zwrot sprzętu: Teraz, 08.01.2027',
            ]],
            'returned' => ['offline', 'completed', ['completed_at' => '2027-01-02 09:30'], [
                'Wszystkie kroki zakończone',
                '',
                'Złożenie zamówienia: Gotowe, 02.01.2027',
                'Potwierdzenie przez wypożyczalnię: Gotowe',
                'Odbiór sprzętu: Gotowe',
                'Zwrot sprzętu: Gotowe, 02.01.2027',
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $words
     */
    #[DataProvider('stages')]
    public function test_every_stage_says_whose_turn_it_is_and_what_comes_next(string $settlement, string $status, array $attributes, array $words): void
    {
        $this->assertSame($words, $this->words($this->order($settlement, $status, $attributes)));
    }

    public function test_the_company_reads_the_same_steps_from_its_own_side(): void
    {
        $this->assertStringStartsWith('Teraz Twoja kolej.', $this->words($this->order('offline', 'pending_payment'), OrderParty::Company)[1]);
        $this->assertStringStartsWith('Teraz kolej na klienta.', $this->words($this->order('offline', 'in_progress'), OrderParty::Company)[1]);
    }

    public function test_the_steps_speak_english(): void
    {
        $this->assertSame([
            'Step 2 of 4: Confirmation by the rental company',
            "It is the rental company's turn now. Deadline: by 04.01.2027 20:00. Next: Equipment pickup and payment, 05.01.2027.",
            'Order placed: Done, 02.01.2027',
            'Confirmation by the rental company: Now, by 04.01.2027 20:00',
            'Equipment pickup and payment: Later, 05.01.2027',
            'Equipment return: Later, 08.01.2027',
        ], $this->words($this->order('offline', 'pending_payment'), language: 'en'));
    }

    public function test_items_with_different_dates_are_not_given_one_common_date(): void
    {
        $order = $this->order('offline', 'confirmed');
        $this->item($order, '2027-01-06', '2027-01-12');

        $words = $this->words($order);

        $this->assertSame('Odbiór sprzętu i zapłata: Teraz, od 05.01.2027 do 06.01.2027, zależnie od pozycji', $words[4]);
        $this->assertSame('Zwrot sprzętu: Później, od 08.01.2027 do 12.01.2027, zależnie od pozycji', $words[5]);
    }

    /** The order was loaded before the extension moved the date. */
    public function test_an_extension_moves_the_return_date_at_once(): void
    {
        $order = $this->order('offline', 'in_progress')->load('items');
        OrderItem::where('order_id', $order->id)->update(['end_date' => '2027-01-11']);

        $this->assertSame('Zwrot sprzętu: Teraz, 11.01.2027', $this->words($order)[5]);
    }

    public function test_a_missed_date_is_called_missed(): void
    {
        $order = $this->order('offline', 'in_progress');

        Carbon::setTestNow('2027-01-08 23:00');
        $this->assertSame('Teraz Twoja kolej. Termin: 08.01.2027.', $this->words($order)[1]);

        Carbon::setTestNow('2027-01-09 08:00');
        $this->assertSame('Teraz Twoja kolej. Termin minął: 08.01.2027.', $this->words($order)[1]);
    }

    public function test_a_date_missed_for_some_items_only_is_not_hidden_behind_the_later_one(): void
    {
        $order = $this->order('offline', 'in_progress');
        $this->item($order, '2027-01-05', '2027-01-20');

        Carbon::setTestNow('2027-01-09 08:00');

        $this->assertSame('Teraz Twoja kolej. Termin części pozycji minął: 08.01.2027.', $this->words($order)[1]);
        $this->assertStringContainsString('The date of some items has passed: 08.01.2027.', $this->words($order, language: 'en')[1]);
    }

    /** @return array<string, array{string, string, CancellationReason, string, list<string>}> */
    public static function cancellations(): array
    {
        return [
            'the company did not answer' => ['offline', 'pending_payment', CancellationReason::CompanyTimeout,
                'Przerwane w kroku 2 z 4: Potwierdzenie przez wypożyczalnię.', ['Gotowe', 'Przerwane', 'Odwołane', 'Odwołane']],
            'not paid online' => ['online', 'pending_payment', CancellationReason::PaymentTimeout,
                'Przerwane w kroku 2 z 5: Płatność online.', ['Gotowe', 'Przerwane', 'Odwołane', 'Odwołane', 'Odwołane']],
            'paid, cancelled by the company' => ['online', 'paid', CancellationReason::Staff,
                'Przerwane w kroku 3 z 5: Potwierdzenie przez wypożyczalnię.', ['Gotowe', 'Gotowe', 'Przerwane', 'Odwołane', 'Odwołane']],
            'confirmed, cancelled by the company' => ['offline', 'confirmed', CancellationReason::Staff,
                'Przerwane w kroku 3 z 4: Odbiór sprzętu.', ['Gotowe', 'Gotowe', 'Przerwane', 'Odwołane']],
        ];
    }

    /** @param list<string> $states */
    #[DataProvider('cancellations')]
    public function test_a_cancelled_order_shows_the_step_it_stopped_at(string $settlement, string $status, CancellationReason $reason, string $summary, array $states): void
    {
        $order = $this->order($settlement, $status);

        app(OrderService::class)->cancel($order->cancelledBecause($reason), 'test');

        $words = $this->words($order->fresh());

        $this->assertSame('Zamówienie anulowane', $words[0]);
        $this->assertSame($summary, $words[1]);

        foreach ($states as $index => $state) {
            $this->assertMatchesRegularExpression('/: '.$state.'(, 02\.01\.2027)?$/u', $words[$index + 2]);
        }
    }

    public function test_a_cancelled_order_with_the_equipment_out_still_asks_for_the_return(): void
    {
        $order = $this->order('offline', 'in_progress');

        app(OrderService::class)->cancel($order->cancelledBecause(CancellationReason::Closing), 'test');

        $words = $this->words($order->fresh());

        $this->assertSame('Krok 4 z 4: Zwrot sprzętu', $words[0]);
        $this->assertSame('Zamówienie jest anulowane, ale sprzęt nadal trzeba zwrócić. Teraz Twoja kolej. Termin: 08.01.2027.', $words[1]);
    }

    public function test_a_cancelled_order_without_history_and_an_order_without_items_still_have_steps(): void
    {
        $cancelled = Order::factory()->offline()->cancelled()->create();
        $empty = Order::factory()->offline()->create(['pickup_at' => '2027-01-05 08:00']);

        $this->assertSame('Przerwane w kroku 2 z 4: Potwierdzenie przez wypożyczalnię.', $this->words($cancelled)[1]);
        $this->assertSame('Odbiór sprzętu i zapłata: Później, 05.01.2027', $this->words($empty)[4]);
        $this->assertSame('Zwrot sprzętu: Później', $this->words($empty)[5]);
    }

    /** The step exists in the plan only; a customer must not be told to wait for it. */
    public function test_no_step_promises_that_the_customer_will_confirm_the_pickup(): void
    {
        foreach (['offline', 'online'] as $settlement) {
            $text = implode("\n", $this->words($this->order($settlement, 'pending_payment')));

            $this->assertStringNotContainsStringIgnoringCase('potwierdzasz', $text);
            $this->assertSame(1, substr_count($text, "\nPotwierdzenie"));

            $text = implode("\n", $this->words($this->order($settlement, 'pending_payment'), language: 'en'));
            $this->assertSame(1, substr_count($text, "\nConfirmation by the rental company"));
            $this->assertSame(1, substr_count($text, "\nConfirmation"));
        }
    }
}
