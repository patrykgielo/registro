<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\CancellationReason;
use App\Models\EmailSend;
use App\Models\EmailTemplate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemExtensionRequest;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\AdminOrderCancelledNotification;
use App\Notifications\OrderAcceptedOfflineNotification;
use App\Notifications\OrderCancelledNotification;
use App\Notifications\OrderConfirmedNotification;
use App\Notifications\OrderHandedOverNotification;
use App\Notifications\OrderPaidNotification;
use App\Notifications\OrderReturnedNotification;
use App\Notifications\RentalExtensionApprovedNotification;
use App\Notifications\RentalExtensionRejectedNotification;
use App\Notifications\RentalExtensionRequestedNotification;
use App\Notifications\RentalReturnDueSoonNotification;
use App\Notifications\RentalReturnOverdueNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Every e-mail about an order opens with its steps and reaches the address typed in the order.
 * The e-mails are really rendered and stored here (FakeEmailGateway), nothing is mocked.
 */
class OrderStepsInMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const TYPED = 'typed-in-the-order@example.com';

    private Organization $company;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Organization::factory()->equipmentRental()->create();
        $this->customer = User::factory()->create(['email' => 'account@example.com', 'first_name' => 'Ewa', 'last_name' => 'Nowak']);
    }

    /** @param array<string, mixed> $attributes */
    private function order(string $status = 'pending_payment', array $attributes = []): Order
    {
        $order = Order::factory()->offline()->create($attributes + [
            'organization_id' => $this->company->id,
            'user_id' => $this->customer->id,
            'customer_email' => self::TYPED,
            'status' => $status,
        ]);

        OrderItem::factory()->create(['order_id' => $order->id]);

        return $order->load(['items', 'organization']);
    }

    private function extensionOf(Order $order): OrderItemExtensionRequest
    {
        return (new OrderItemExtensionRequest)->forceFill([
            'id' => 5,
            'order_id' => $order->id,
            'original_end_date' => now()->addDays(2),
            'requested_end_date' => now()->addDays(4),
            'additional_days' => 2,
            'additional_amount' => 100,
        ])->setRelation('order', $order)->setRelation('orderItem', $order->items->first());
    }

    private function sent(Notification $message, ?User $to = null): EmailSend
    {
        ($to ?? $this->customer)->notifyNow($message);

        return EmailSend::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, array{string, \Closure(self): Notification, string}> */
    public static function customerMessages(): array
    {
        return [
            'accepted' => ['pending_payment', fn (self $t, Order $o) => new OrderAcceptedOfflineNotification($o), 'Czekamy na potwierdzenie wypożyczalni', 'Waiting for the rental company to confirm'],
            'paid' => ['paid', fn (self $t, Order $o) => new OrderPaidNotification($o), 'Czekamy na potwierdzenie wypożyczalni', 'Waiting for the rental company to confirm'],
            'confirmed' => ['confirmed', fn (self $t, Order $o) => new OrderConfirmedNotification($o), 'Zamówienie potwierdzone. Zapraszamy po sprzęt', 'Order confirmed. Pick up the equipment'],
            'cancelled' => ['cancelled', fn (self $t, Order $o) => new OrderCancelledNotification($o), 'Anulowane przed potwierdzeniem', 'Cancelled before the rental company'],
            'handed over' => ['in_progress', fn (self $t, Order $o) => new OrderHandedOverNotification($o), 'Sprzęt jest u Państwa', 'You have the equipment'],
            'returned' => ['completed', fn (self $t, Order $o) => new OrderReturnedNotification($o), 'Zamówienie zakończone', 'Order completed'],
            'return tomorrow' => ['in_progress', fn (self $t, Order $o) => new RentalReturnDueSoonNotification($o, $o->items->first()), 'Sprzęt jest u Państwa', 'You have the equipment'],
            'return overdue' => ['in_progress', fn (self $t, Order $o) => new RentalReturnOverdueNotification($o, $o->items->first()), 'Sprzęt jest u Państwa', 'You have the equipment'],
            'extension approved' => ['in_progress', fn (self $t, Order $o) => new RentalExtensionApprovedNotification($t->extensionOf($o)), 'Sprzęt jest u Państwa', 'You have the equipment'],
            'extension rejected' => ['in_progress', fn (self $t, Order $o) => new RentalExtensionRejectedNotification($t->extensionOf($o)), 'Sprzęt jest u Państwa', 'You have the equipment'],
        ];
    }

    #[DataProvider('customerMessages')]
    public function test_every_customer_message_opens_with_the_steps_in_both_languages(string $status, \Closure $message, string $polish, string $english): void
    {
        $order = $this->order($status);

        foreach (['pl' => $polish, 'en' => $english] as $language => $words) {
            $this->customer->update(['preferred_language' => $language]);
            EmailSend::query()->delete();

            $send = $this->sent($message($this, $order));

            $this->assertSame(self::TYPED, $send->recipient_email);
            $this->assertSame($language, $send->language);
            $this->assertStringContainsString($words, $send->body_html);
            $this->assertStringContainsString($words, $send->body_text);
            $this->assertLessThan(60, mb_strpos($send->body_text, $words));
            $this->assertStepsComeFirst($send);
            $this->assertStringContainsString('<html lang="'.$language.'">', $send->body_html);
            $this->assertStringNotContainsString('order_steps.', $send->body_html.$send->body_text);
        }
    }

    /** One list of steps above the heading of the template, readable with the images turned off. */
    private function assertStepsComeFirst(EmailSend $send): void
    {
        $this->assertSame(1, substr_count($send->body_html, '<table role="list"'));
        $block = strpos($send->body_html, '<table role="list"');
        $heading = strpos($send->body_html, '<h1');
        $this->assertNotFalse($heading);
        $this->assertLessThan($heading, $block);
        $this->assertStringNotContainsString('<img', substr($send->body_html, strpos($send->body_html, '<td lang='), $heading - strpos($send->body_html, '<td lang=')));
    }

    /** @return array<string, array{string, \Closure(self): Notification, string}> */
    public static function companyMessages(): array
    {
        return [
            'new order, pay at pickup' => ['pending_payment', fn (self $t, Order $o) => new OrderAcceptedOfflineNotification($o, 'admin'), 'Potwierdź zamówienie', 'Confirm the order'],
            'new order, paid' => ['paid', fn (self $t, Order $o) => new OrderPaidNotification($o, 'admin'), 'Potwierdź zamówienie', 'Confirm the order'],
            'cancelled' => ['cancelled', fn (self $t, Order $o) => new AdminOrderCancelledNotification($o, CancellationReason::Customer), 'Anulowane przed potwierdzeniem', 'Cancelled before the rental company'],
            'extension requested' => ['in_progress', fn (self $t, Order $o) => new RentalExtensionRequestedNotification($t->extensionOf($o)), 'Wniosek o przedłużenie czeka na Twoją decyzję', 'An extension request is waiting for your decision'],
        ];
    }

    #[DataProvider('companyMessages')]
    public function test_every_company_message_has_the_steps_and_goes_to_the_company(string $status, \Closure $message, string $polish, string $english): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $order = $this->order($status);

        foreach (['pl' => $polish, 'en' => $english] as $language => $words) {
            $owner->update(['preferred_language' => $language]);
            EmailSend::query()->delete();

            $send = $this->sent($message($this, $order), $owner);

            $this->assertSame('owner@example.com', $send->recipient_email);
            $this->assertStepsComeFirst($send);
            $this->assertStringContainsString($words, $send->body_html);
            $this->assertStringContainsString($words, $send->body_text);
            $this->assertStringContainsString('<html lang="'.$language.'">', $send->body_html);
        }
    }

    public function test_a_message_sent_later_shows_the_step_from_the_moment_it_was_created(): void
    {
        $order = $this->order('pending_payment');
        $queued = serialize(new OrderAcceptedOfflineNotification($order));

        $order->update(['status' => 'in_progress']);

        $this->assertStringContainsString('Czekamy na potwierdzenie wypożyczalni', $this->sent(unserialize($queued))->body_html);
    }

    /** Messages waiting in the queue while this version is being installed. */
    public function test_a_message_queued_by_the_previous_version_is_still_sent(): void
    {
        $message = new OrderConfirmedNotification($this->order('confirmed'));
        $message->journey = null;
        $queued = serialize($message);
        $this->assertStringNotContainsString('journey', $queued, 'The payload must look like one from before the property existed.');

        $send = $this->sent(unserialize($queued));

        $this->assertSame('sent', $send->status);
        $this->assertStringNotContainsString('role="list"', $send->body_html);
    }

    public function test_a_company_with_its_own_template_has_the_steps_too(): void
    {
        $this->ownTemplate('<p>Nasz własny tekst.</p>', 'Nasz własny tekst.');

        $send = $this->sent(new OrderConfirmedNotification($this->order('confirmed')));

        $this->assertLessThan(strpos($send->body_html, 'Nasz własny tekst.'), strpos($send->body_html, 'Zamówienie potwierdzone. Odbierz'));
        $this->assertLessThan(strpos($send->body_text, 'Nasz własny tekst.'), strpos($send->body_text, 'Zamówienie potwierdzone. Odbierz'));
    }

    /** @return array<string, array{string, string}> */
    public static function documents(): array
    {
        return [
            'plain body' => ['<html><head><title>x</title></head><body>', '<p>A</p></body></html>'],
            'a bracket inside an attribute' => ['<html><body class="a" data-x="1 > 0" style=\'color:#000\'>', '<p>A</p></body></html>'],
            'a body tag inside a comment' => ['<html><head><!-- <body> --></head><BODY bgcolor="#fff">', '<p>A</p></BODY></html>'],
            'no body tag' => ['<html><head></head>', '<p>A</p></html>'],
            'neither head nor body' => ['<html lang="pl">', '<p>A</p></html>'],
        ];
    }

    #[DataProvider('documents')]
    public function test_in_a_complete_html_document_the_steps_go_to_the_start_of_the_body(string $before, string $after): void
    {
        $this->ownTemplate($before.$after, null);

        $html = $this->sent(new OrderConfirmedNotification($this->order('confirmed')))->body_html;

        $this->assertStringStartsWith($before.'<!--[if mso]><table role="presentation"', $html);
        $this->assertStringEndsWith($after, $html);
        $this->assertSame(1, substr_count(strtolower($html), '<html'));
    }

    public function test_a_template_without_a_text_version_does_not_get_one_with_the_steps_alone(): void
    {
        $this->ownTemplate('<p>A</p>', null);

        $this->assertNull($this->sent(new OrderConfirmedNotification($this->order('confirmed')))->body_text);
    }

    public function test_an_order_without_an_address_falls_back_to_the_account(): void
    {
        $order = $this->order('confirmed');
        $order->customer_email = '';
        $order->save();

        $this->assertSame('account@example.com', $this->sent(new OrderConfirmedNotification($order))->recipient_email);
    }

    /** The address is not confirmed, so the name must not be a way to write to a stranger under the company's name. */
    public function test_a_name_sent_to_a_typed_address_carries_no_link_and_no_number(): void
    {
        $order = $this->order('confirmed', [
            'customer_first_name' => 'Wygrana! https://zlo.example/x zadzwoń 600 700 800',
            'customer_last_name' => str_repeat('a', 90),
        ]);

        $send = $this->sent(new OrderConfirmedNotification($order));

        $this->assertStringNotContainsString('zlo.example', $send->body_html.$send->body_text);
        $this->assertStringNotContainsString('600', $send->body_text);
        $this->assertStringNotContainsString(str_repeat('a', 60), $send->body_text);
    }

    public function test_an_extension_request_does_not_present_the_return_date_as_the_time_to_answer(): void
    {
        $owner = User::factory()->create(['preferred_language' => 'pl']);
        $text = $this->sent(new RentalExtensionRequestedNotification($this->extensionOf($this->order('in_progress'))), $owner)->body_text;

        $this->assertStringContainsString("Wniosek o przedłużenie czeka na Twoją decyzję\nTermin zwrotu sprzętu: ", $text);
    }

    public function test_a_sentence_typed_as_a_name_is_cut_to_a_few_words(): void
    {
        $order = $this->order('confirmed', ['customer_first_name' => 'Pilne dopłać zaległość bo', 'customer_last_name' => 'sprawa trafi do sądu']);

        $this->assertStringNotContainsString('sprawa', $this->sent(new OrderConfirmedNotification($order))->body_text);
    }

    public function test_nothing_goes_to_the_typed_address_after_the_account_is_deleted(): void
    {
        $order = $this->order('confirmed');
        $placeholder = "deleted_{$this->customer->id}@deleted.local";
        $this->customer->forceFill(['email' => $placeholder])->save();
        $this->assertTrue($this->customer->isAnonymized());

        $this->assertSame($placeholder, $this->sent(new OrderConfirmedNotification($order))->recipient_email);
    }

    public function test_a_name_sent_to_the_confirmed_address_of_the_account_stays_as_typed(): void
    {
        $order = $this->order('confirmed', ['customer_email' => 'Account@example.com', 'customer_first_name' => 'Jan M.', 'customer_last_name' => 'Kowalski 2']);

        $this->assertStringContainsString('Jan M. Kowalski 2', $this->sent(new OrderConfirmedNotification($order))->body_text);

        $this->customer->forceFill(['email_verified_at' => null])->save();
        EmailSend::query()->delete();

        $this->assertStringNotContainsString('Kowalski 2', $this->sent(new OrderConfirmedNotification($order))->body_text);
    }

    public function test_a_company_that_rents_is_greeted_with_the_name_from_the_account(): void
    {
        $order = $this->order('confirmed', ['customer_first_name' => '', 'customer_last_name' => '']);

        $this->assertStringContainsString('Ewa Nowak', $this->sent(new OrderConfirmedNotification($order))->body_text);
    }

    #[TestWith(['pl', 'Dzień dobry, Szanowni Państwo!'])]
    #[TestWith(['en', 'Hello there,'])]
    public function test_a_customer_without_a_usable_name_is_greeted_politely(string $language, string $greeting): void
    {
        $this->customer->forceFill(['first_name' => '', 'last_name' => '', 'preferred_language' => $language, 'email_verified_at' => now()])->save();
        $noName = $this->order('confirmed', ['customer_email' => $this->customer->email, 'customer_first_name' => '', 'customer_last_name' => '']);
        $digits = $this->order('confirmed', ['customer_first_name' => '', 'customer_last_name' => '123']);

        $this->assertStringContainsString($greeting, $this->sent(new OrderConfirmedNotification($noName))->body_text);
        $this->assertStringContainsString($greeting, $this->sent(new OrderConfirmedNotification($digits))->body_text);
    }

    /** A new message about an order would otherwise go out without the steps and nobody would notice. */
    public function test_every_message_about_an_order_shows_its_steps(): void
    {
        // An internal alert for the platform operator, written with Laravel's own mail channel.
        $withoutSteps = ['PaymentReconciliationAlertNotification.php'];
        $missing = [];

        foreach (glob(app_path('Notifications').'/*.php') ?: [] as $file) {
            $code = (string) file_get_contents($file);
            $aboutAnOrder = preg_match('/^use App\\\\Models\\\\Order(ItemExtensionRequest)?;/m', $code) === 1;
            $sends = preg_match_all('/->sendFromTemplate\(/', $code);
            $withSteps = preg_match_all('/steps: \$this->stepsFor\(/', $code);

            if ($aboutAnOrder && ! in_array(basename($file), $withoutSteps, true) && ($sends === 0 || $sends !== $withSteps)) {
                $missing[] = basename($file);
            }
        }

        $this->assertSame([], $missing);
    }

    /** 600 px wide on a computer, as wide as the screen on a phone. */
    public function test_the_shared_frame_has_no_fixed_width_outside_outlook(): void
    {
        $html = $this->sent(new OrderConfirmedNotification($this->order('confirmed')))->body_html;
        $withoutOutlook = (string) preg_replace('/<!--\[if mso\]>.*?<!\[endif\]-->/s', '', $html);

        $this->assertStringContainsString('<!--[if mso]><table role="presentation" width="600"', $html);
        $this->assertStringContainsString('max-width:600px', $withoutOutlook);
        $this->assertDoesNotMatchRegularExpression('/width="\d+"/', $withoutOutlook);
    }

    private function ownTemplate(string $html, ?string $text): void
    {
        EmailTemplate::withoutGlobalScope('organization')->create([
            'organization_id' => $this->company->id,
            'key' => 'order-confirmed',
            'language' => 'pl',
            'subject' => 'Własny temat',
            'html_body' => $html,
            'text_body' => $text,
            'variables' => [],
            'active' => true,
        ]);
    }
}
