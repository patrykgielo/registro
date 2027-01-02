<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Enums\CancellationReason;
use App\Enums\OrderParty;
use App\Models\Location;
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
            'total_amount' => 1500,
            'deposit_amount' => 0,
            'deposit_status' => 'not_required',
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

        return array_map(fn (string $line): string => str_replace("\u{00A0}", ' ', $line), [
            $wording->headline(),
            implode(' ', $wording->summary()),
            ...array_map(fn (array $step): string => $step['mark'].' '.$step['text'], $wording->steps()),
        ]);
    }

    /** @return array<string, array{string, string, array<string, mixed>, list<string>}> */
    public static function stages(): array
    {
        return [
            'pay at pickup, waits for the company' => ['offline', 'pending_payment', [], [
                'Czekamy na potwierdzenie wypożyczalni',
                'Odpowiedź przyjdzie mailem najpóźniej 4 stycznia o 20:00. Na razie nie muszą Państwo nic robić.',
                '✓ Zamówienie złożone, 2 stycznia',
                '→ Wypożyczalnia potwierdza zamówienie, do 4 stycznia, 20:00',
                '3. Sprzęt czeka na odbiór 5 stycznia. Prosimy o przygotowanie wyliczonej kwoty: 1 500,00 zł za wynajem.',
                '4. Termin zwrotu sprzętu: 8 stycznia',
            ]],
            'pay at pickup, confirmed' => ['offline', 'confirmed', [], [
                'Zamówienie potwierdzone. Zapraszamy po sprzęt 5 stycznia, płatność na miejscu',
                '',
                '✓ Zamówienie złożone, 2 stycznia',
                '✓ Zamówienie potwierdzone',
                '→ Sprzęt czeka na odbiór 5 stycznia. Prosimy o przygotowanie wyliczonej kwoty: 1 500,00 zł za wynajem.',
                '4. Termin zwrotu sprzętu: 8 stycznia',
            ]],
            'pay at pickup, paid before the pickup' => ['offline', 'confirmed', ['paid_at' => '2027-01-02 09:00'], [
                'Zamówienie potwierdzone. Zapraszamy po sprzęt 5 stycznia',
                '',
                '✓ Zamówienie złożone, 2 stycznia',
                '✓ Zamówienie potwierdzone',
                '→ Sprzęt czeka na odbiór 5 stycznia',
                '4. Termin zwrotu sprzętu: 8 stycznia',
            ]],
            'online, waits for the payment' => ['online', 'pending_payment', ['expires_at' => '2027-01-02 10:20'], [
                'Czekamy na płatność do 2 stycznia, 10:20',
                '',
                '✓ Zamówienie złożone, 2 stycznia',
                '→ Płatność za zamówienie, do 2 stycznia, 10:20',
                '3. Wypożyczalnia potwierdza zamówienie',
                '4. Sprzęt czeka na odbiór 5 stycznia',
                '5. Termin zwrotu sprzętu: 8 stycznia',
            ]],
            'online, paid: the old payment deadline is not a deadline for the company' => ['online', 'paid', ['paid_at' => '2027-01-02 10:05'], [
                'Czekamy na potwierdzenie wypożyczalni',
                'Odpowiedź przyjdzie mailem. Na razie nie muszą Państwo nic robić.',
                '✓ Zamówienie złożone, 2 stycznia',
                '✓ Zamówienie opłacone, 2 stycznia',
                '→ Wypożyczalnia potwierdza zamówienie',
                '4. Sprzęt czeka na odbiór 5 stycznia',
                '5. Termin zwrotu sprzętu: 8 stycznia',
            ]],
            'handed over: nobody recorded the day, so no day is shown' => ['offline', 'in_progress', [], [
                'Sprzęt jest u Państwa. Termin zwrotu: 8 stycznia',
                '',
                '✓ Zamówienie złożone, 2 stycznia',
                '✓ Zamówienie potwierdzone',
                '✓ Sprzęt odebrany',
                '→ Termin zwrotu sprzętu: 8 stycznia',
            ]],
            'returned' => ['offline', 'completed', ['completed_at' => '2027-01-02 09:30'], [
                'Zamówienie zakończone',
                '',
                '✓ Zamówienie złożone, 2 stycznia',
                '✓ Zamówienie potwierdzone',
                '✓ Sprzęt odebrany',
                '✓ Sprzęt zwrócony, 2 stycznia',
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $words
     */
    #[DataProvider('stages')]
    public function test_every_stage_says_what_happens_now_and_what_comes_next(string $settlement, string $status, array $attributes, array $words): void
    {
        $this->assertSame($words, $this->words($this->order($settlement, $status, $attributes)));
    }

    public function test_the_company_reads_the_same_steps_from_its_own_side(): void
    {
        $waits = $this->words($this->order('offline', 'pending_payment'), OrderParty::Company);

        $this->assertSame('Potwierdź zamówienie do 4 stycznia, 20:00', $waits[0]);
        $this->assertSame('', $waits[1]);
        $this->assertSame('→ Potwierdzasz zamówienie, do 4 stycznia, 20:00', $waits[3]);
        $this->assertSame('3. Klient odbiera sprzęt 5 stycznia. Do pobrania: 1 500,00 zł za wynajem.', $waits[4]);
        $this->assertSame('Sprzęt jest u klienta. Termin zwrotu: 8 stycznia', $this->words($this->order('offline', 'in_progress'), OrderParty::Company)[0]);
    }

    public function test_the_steps_speak_english(): void
    {
        $this->assertSame([
            'Waiting for the rental company to confirm',
            'You will get an answer by email no later than 4 January at 20:00. You do not need to do anything for now.',
            '✓ Order placed, 2 January',
            '→ The rental company confirms the order, by 4 January, 20:00',
            '3. The equipment is ready for pickup on 5 January. Please bring the exact amount: 1 500,00 zł for the rental.',
            '4. Return the equipment on 8 January',
        ], $this->words($this->order('offline', 'pending_payment'), language: 'en'));
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function amounts(): array
    {
        $deposit = ['deposit_amount' => 8000, 'deposit_status' => 'pending'];

        return [
            'rental and deposit' => ['offline', $deposit, '. Prosimy o przygotowanie wyliczonej kwoty: 1 500,00 zł za wynajem i 8 000,00 zł kaucji.'],
            'rental paid, deposit left' => ['offline', $deposit + ['paid_at' => '2027-01-02 09:00'], '. Prosimy o przygotowanie wyliczonej kwoty: 8 000,00 zł kaucji.'],
            'paid online, deposit left' => ['online', $deposit, '. Prosimy o przygotowanie wyliczonej kwoty: 8 000,00 zł kaucji.'],
            'deposit already collected' => ['offline', ['deposit_amount' => 8000, 'deposit_status' => 'collected', 'paid_at' => '2027-01-02 09:00'], ''],
        ];
    }

    /** @param array<string, mixed> $attributes */
    #[DataProvider('amounts')]
    public function test_the_pickup_names_only_what_is_still_to_be_paid(string $settlement, array $attributes, string $ending): void
    {
        $lines = $this->words($this->order($settlement, 'confirmed', $attributes));

        $this->assertContains('→ Sprzęt czeka na odbiór 5 stycznia'.$ending, $lines);
    }

    /** @return array<string, array{array<string, mixed>, string}> 8 January 2027 is a Friday */
    public static function branchHours(): array
    {
        return [
            'open that day' => [['opening_hours' => [['label' => 'Poniedziałek - Piątek', 'hours' => '7:00 - 16:30']]], '8 stycznia do godziny 16:30'],
            'closed that day' => [['opening_hours' => [['label' => 'Poniedziałek - Czwartek', 'hours' => '7:00 - 16:30'], ['label' => 'Piątek', 'hours' => 'nieczynne']]], '8 stycznia'],
            'hours not given' => [['opening_hours' => null], '8 stycznia'],
        ];
    }

    /** @param array<string, mixed> $attributes */
    #[DataProvider('branchHours')]
    public function test_the_return_has_an_hour_only_when_the_branch_gave_its_hours(array $attributes, string $when): void
    {
        $order = $this->order('offline', 'in_progress');
        $branch = Location::factory()->create($attributes + ['organization_id' => $order->organization_id]);
        $order->forceFill(['pickup_location_id' => $branch->id])->save();

        $words = $this->words($order);

        $this->assertSame("Sprzęt jest u Państwa. Termin zwrotu: {$when}", $words[0]);
        $this->assertSame("→ Termin zwrotu sprzętu: {$when}", $words[5]);
    }

    /** The id alone is not trusted: a branch of another company gives no hour. */
    public function test_a_branch_of_another_company_gives_no_hour(): void
    {
        $order = $this->order('offline', 'in_progress');
        $foreign = Location::factory()->create(['opening_hours' => [['label' => 'Poniedziałek - Piątek', 'hours' => '7:00 - 16:30']]]);
        $order->forceFill(['pickup_location_id' => $foreign->id])->save();

        $this->assertSame('→ Termin zwrotu sprzętu: 8 stycznia', $this->words($order)[5]);
    }

    /** A paid order may ask for an extension before the company confirms it; the two things are not mixed. */
    public function test_an_extension_request_before_the_handover_says_nothing_about_the_step_in_progress(): void
    {
        $wording = new OrderJourneyWording(OrderJourney::of($this->order('online', 'paid')), OrderParty::Company, 'pl', extensionWaits: true);

        $this->assertSame('Wniosek o przedłużenie czeka na Twoją decyzję', $wording->headline());
        $this->assertSame([], $wording->summary());
    }

    public function test_a_date_in_another_year_has_the_year(): void
    {
        $order = $this->order('offline', 'in_progress');
        OrderItem::where('order_id', $order->id)->update(['end_date' => '2028-01-03']);

        $this->assertSame('→ Termin zwrotu sprzętu: 3 stycznia 2028', $this->words($order)[5]);
    }

    public function test_items_with_different_dates_are_not_given_one_common_date(): void
    {
        $order = $this->order('offline', 'confirmed');
        $this->item($order, '2027-01-06', '2027-01-12');

        $words = $this->words($order);

        $this->assertSame('Zamówienie potwierdzone. Zapraszamy po sprzęt w ustalonych terminach, płatność na miejscu', $words[0]);
        $this->assertSame('→ Sprzęt czeka na odbiór od 5 stycznia do 6 stycznia, zależnie od pozycji. Prosimy o przygotowanie wyliczonej kwoty: 1 500,00 zł za wynajem.', $words[4]);
        $this->assertSame('4. Termin zwrotu sprzętu: od 8 stycznia do 12 stycznia, zależnie od pozycji', $words[5]);
    }

    /** The order was loaded before the extension moved the date. */
    public function test_an_extension_moves_the_return_date_at_once(): void
    {
        $order = $this->order('offline', 'in_progress')->load('items');
        OrderItem::where('order_id', $order->id)->update(['end_date' => '2027-01-11']);

        $this->assertSame('→ Termin zwrotu sprzętu: 11 stycznia', $this->words($order)[5]);
    }

    public function test_a_missed_date_is_called_missed(): void
    {
        $order = $this->order('offline', 'in_progress');

        Carbon::setTestNow('2027-01-08 23:00');
        $this->assertSame('Sprzęt jest u Państwa. Termin zwrotu: 8 stycznia', $this->words($order)[0]);

        Carbon::setTestNow('2027-01-09 08:00');
        $words = $this->words($order);
        $this->assertSame('Termin zwrotu minął 8 stycznia', $words[0]);
        $this->assertSame('Prosimy jak najszybciej zwrócić sprzęt albo skontaktować się z wypożyczalnią.', $words[1]);
        $this->assertSame('', $this->words($order, OrderParty::Company)[1]);
    }

    public function test_a_date_missed_for_some_items_only_is_not_hidden_behind_the_later_one(): void
    {
        $order = $this->order('offline', 'in_progress');
        $this->item($order, '2027-01-05', '2027-01-20');

        Carbon::setTestNow('2027-01-09 08:00');

        $this->assertSame('Termin zwrotu części sprzętu minął 8 stycznia', $this->words($order)[0]);
        $this->assertSame('Some of the equipment was due back on 8 January', $this->words($order, language: 'en')[0]);
    }

    /** @return array<string, array{string, string, CancellationReason, string, int}> the last one: steps done before */
    public static function cancellations(): array
    {
        return [
            'the company did not answer' => ['offline', 'pending_payment', CancellationReason::CompanyTimeout, 'Anulowane przed potwierdzeniem przez wypożyczalnię.', 1],
            'not paid online' => ['online', 'pending_payment', CancellationReason::PaymentTimeout, 'Anulowane przed opłaceniem.', 1],
            'paid, cancelled by the company' => ['online', 'paid', CancellationReason::Staff, 'Anulowane przed potwierdzeniem przez wypożyczalnię.', 2],
            'confirmed, cancelled by the company' => ['offline', 'confirmed', CancellationReason::Staff, 'Anulowane przed odbiorem sprzętu.', 2],
        ];
    }

    #[DataProvider('cancellations')]
    public function test_a_cancelled_order_shows_what_was_done_and_nothing_that_was_to_come(string $settlement, string $status, CancellationReason $reason, string $summary, int $done): void
    {
        $order = $this->order($settlement, $status);

        app(OrderService::class)->cancel($order->cancelledBecause($reason), 'test');

        $words = $this->words($order->fresh());

        $this->assertSame('Zamówienie anulowane', $words[0]);
        $this->assertSame($summary, $words[1]);
        $this->assertCount($done + 3, $words);
        $this->assertCount($done, preg_grep('/^✓ /u', $words));
        $this->assertSame('✕ Zamówienie anulowane', end($words));
    }

    public function test_a_cancelled_order_with_the_equipment_out_still_asks_for_the_return(): void
    {
        $order = $this->order('offline', 'in_progress');

        app(OrderService::class)->cancel($order->cancelledBecause(CancellationReason::Closing), 'test');

        $words = $this->words($order->fresh());

        $this->assertSame('Zamówienie anulowane, ale sprzęt trzeba zwrócić', $words[0]);
        $this->assertSame('Termin zwrotu sprzętu: 8 stycznia.', $words[1]);
        $this->assertSame('→ Termin zwrotu sprzętu: 8 stycznia', $words[5]);
    }

    public function test_a_cancelled_order_without_history_and_an_order_without_items_still_have_steps(): void
    {
        $cancelled = Order::factory()->offline()->cancelled()->create();
        $empty = Order::factory()->offline()->create(['pickup_at' => '2027-01-05 08:00', 'deposit_status' => 'not_required', 'total_amount' => 1500]);

        $this->assertSame('Anulowane przed potwierdzeniem przez wypożyczalnię.', $this->words($cancelled)[1]);
        $this->assertSame('3. Sprzęt czeka na odbiór 5 stycznia. Prosimy o przygotowanie wyliczonej kwoty: 1 500,00 zł za wynajem.', $this->words($empty)[4]);
        $this->assertSame('4. Termin zwrotu sprzętu', $this->words($empty)[5]);
    }

    /** The step exists in the plan only; a customer must not be told to wait for it. */
    public function test_no_step_promises_that_the_customer_will_confirm_the_pickup(): void
    {
        foreach (['offline', 'online'] as $settlement) {
            $order = $this->order($settlement, 'pending_payment');

            $this->assertStringNotContainsStringIgnoringCase('potwierdzasz', implode("\n", $this->words($order)));
            $this->assertCount(1, preg_grep('/potwierdza/u', $this->words($order)));
            $this->assertStringNotContainsStringIgnoringCase('you confirm', implode("\n", $this->words($order, language: 'en')));
        }
    }

    /** The keys are put together at run time, so no other test would notice a missing text. */
    public function test_every_stage_has_its_words_for_both_readers_and_languages(): void
    {
        foreach (['offline', 'online'] as $settlement) {
            foreach (['pending_payment', 'paid', 'confirmed', 'in_progress', 'completed', 'refunded', 'cancelled'] as $status) {
                $order = $this->order($settlement, $status);

                // Before, partly and fully overdue; from the second moment on the items have different dates,
                // at the last one there are no items, so no dates either.
                foreach (['2027-01-02 10:00', '2027-01-04 10:00', '2027-01-09 10:00', '2027-02-02 10:00', '2027-02-02 11:00'] as $index => $now) {
                    Carbon::setTestNow($now);

                    if ($index === 1) {
                        $this->item($order, '2027-01-12', '2027-01-20');
                    }

                    if ($index === 4) {
                        $order->items()->delete();
                        $order->forceFill(['pickup_at' => null])->save();
                    }

                    foreach (OrderParty::cases() as $reader) {
                        foreach (['pl', 'en'] as $language) {
                            foreach ([false, true] as $extensionWaits) {
                                $wording = new OrderJourneyWording(OrderJourney::of($order), $reader, $language, $extensionWaits);
                                $text = implode("\n", [$wording->headline(), ...$wording->summary(), ...array_column($wording->steps(), 'text')]);

                                $this->assertStringNotContainsString('order_steps.', $text);
                                $this->assertDoesNotMatchRegularExpression('/:[a-z]/', $text);
                            }
                        }
                    }
                }

                Carbon::setTestNow('2027-01-02 10:00');
            }
        }
    }
}
