<?php

declare(strict_types=1);

namespace Tests\Feature\Inquiries;

use App\Enums\InquiryStatus;
use App\Models\Inquiry;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Service;
use App\Models\User;
use App\Notifications\InquiryReceivedNotification;
use App\Services\Email\SmtpMailer;
use App\Support\Cms\LegalLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Package 6A: the storefront form. Real Host header through the real ResolveTenant.
 */
class InquiryFormTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    private const HOST = 'http://zap.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->org = $this->organization('zap');
        $this->setting($this->org, 'checkout.inquiry_email', 'biuro@example.com');
        $this->product($this->org);
    }

    private function productPath(): string
    {
        return Service::withoutGlobalScope('organization')->where('slug', 'wycena')->sole()->publicUrl(false);
    }

    private function stored(): Inquiry
    {
        return Inquiry::withoutGlobalScope('organization')->sole();
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, Inquiry::withoutGlobalScope('organization')->count());
    }

    public function test_the_inquiry_is_saved_and_the_company_is_told_with_reply_to(): void
    {
        $this->captureMail();

        $this->submit(self::HOST, [
            'date_from' => today()->addDays(3)->toDateString(),
            'date_to' => today()->addDays(5)->toDateString(),
        ], headers: ['Referer' => self::HOST.'/wypozyczalnia/produkt/wycena?utm=1'])
            ->assertOk()->assertExactJson(['success' => true]);

        $inquiry = $this->stored();
        $this->assertSame($this->org->id, $inquiry->organization_id);
        $this->assertSame('Koparka', $inquiry->service_name);
        $this->assertSame(InquiryStatus::New, $inquiry->status);
        $this->assertSame(today()->addDays(5)->toDateString(), $inquiry->date_to->toDateString());
        $this->assertSame('/wypozyczalnia/produkt/wycena', $inquiry->source_path);
        $this->assertNull($inquiry->user_id);

        $this->assertCount(1, $this->sentMails);
        $mail = $this->sentMails[0];
        $this->assertSame('biuro@example.com', $mail['to']);
        $this->assertSame('jan@example.com', $mail['metadata']['reply_to']);
        $this->assertSame($inquiry->id, $mail['metadata']['inquiry_id']);
        $this->assertStringContainsString('Koparka', $mail['subject']);
        $this->assertStringContainsString('/admin/inquiries/'.$inquiry->id, $mail['html']);
    }

    public function test_what_the_customer_typed_is_escaped_in_the_mail(): void
    {
        $this->captureMail();

        $this->submit(self::HOST, ['name' => '<b>Jan</b>', 'message' => '<script>alert(1)</script>'])->assertOk();

        $this->assertStringNotContainsString('<script>', $this->sentMails[0]['html']);
        $this->assertStringNotContainsString('<b>Jan</b>', $this->sentMails[0]['html']);
        $this->assertStringContainsString('&lt;script&gt;', $this->sentMails[0]['html']);
    }

    public function test_a_line_break_in_the_name_is_refused(): void
    {
        $this->submit(self::HOST, ['name' => "Jan\r\nBcc: other@example.com"])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $this->assertNothingStored();
    }

    public function test_the_smtp_gateway_sets_the_reply_to_header(): void
    {
        $replyTo = null;
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$replyTo): bool {
            $replyTo = $event->message->getReplyTo()[0]->getAddress();

            return false;
        });

        app(SmtpMailer::class)->send('biuro@example.com', 'Temat', '<p>x</p>', 'x', ['reply_to' => 'jan@example.com']);

        $this->assertSame('jan@example.com', $replyTo);
    }

    public function test_the_queue_holds_the_id_and_none_of_the_customers_data(): void
    {
        Queue::fake();

        $this->submit(self::HOST)->assertOk();

        Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job): bool {
            $payload = serialize(clone $job);

            return $job->notification instanceof InquiryReceivedNotification
                && ! str_contains($payload, 'jan@example.com')
                && ! str_contains($payload, 'Kowalski');
        });
    }

    public function test_a_company_without_a_real_address_still_gets_the_record(): void
    {
        $this->captureMail();
        $this->setting($this->org, 'checkout.inquiry_email', '');
        $this->setting($this->org, 'email.from_address', 'noreply@registro.local');

        $this->submit(self::HOST)->assertOk()->assertExactJson(['success' => true]);

        $this->assertSame('jan@example.com', $this->stored()->email);
        $this->assertSame([], $this->sentMails);
    }

    public function test_the_sender_address_is_used_when_there_is_no_inquiry_address(): void
    {
        $this->captureMail();
        $this->setting($this->org, 'checkout.inquiry_email', '');
        $this->setting($this->org, 'email.from_address', 'firma@example.com');

        $this->submit(self::HOST)->assertOk();

        $this->assertSame('firma@example.com', $this->sentMails[0]['to']);
    }

    public function test_a_mail_failure_loses_nothing_and_shows_no_error(): void
    {
        $this->captureMail(down: true);

        $this->submit(self::HOST)->assertOk()->assertExactJson(['success' => true]);

        $this->assertSame('jan@example.com', $this->stored()->email);
    }

    public function test_validation_answers_in_json(): void
    {
        $this->submit(self::HOST, ['name' => '', 'email' => 'nie-adres'])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'email']);

        $this->submit(self::HOST, ['date_from' => today()->subDay()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('date_from');

        $this->assertNothingStored();
    }

    public function test_the_end_date_cannot_precede_the_start_or_stand_alone(): void
    {
        $this->submit(self::HOST, [
            'date_from' => today()->addDays(5)->toDateString(),
            'date_to' => today()->addDays(2)->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('date_to');

        $this->submit(self::HOST, ['date_to' => today()->addDays(2)->toDateString(), 'email' => 'inny@example.com'])
            ->assertStatus(422)->assertJsonValidationErrors('date_from');

        $this->assertNothingStored();
    }

    public function test_the_honeypot_and_a_too_fast_submit_look_like_success_and_store_nothing(): void
    {
        $this->captureMail();

        $this->submit(self::HOST, ['contact_confirm_url' => 'http://spam.example'])
            ->assertOk()->assertExactJson(['success' => true]);
        $this->submit(self::HOST, ['form_token' => $this->formToken(0)])
            ->assertOk()->assertExactJson(['success' => true]);

        $this->assertNothingStored();
        $this->assertSame([], $this->sentMails);
    }

    public function test_a_made_up_token_is_answered_with_an_error_not_silently_dropped(): void
    {
        foreach (['', '1700000000', 'abc'] as $token) {
            $this->submit(self::HOST, ['form_token' => $token])
                ->assertStatus(422)->assertJsonValidationErrors('form_token');
        }

        $this->assertNothingStored();
    }

    public function test_a_page_left_open_for_days_still_sends(): void
    {
        $this->submit(self::HOST, ['form_token' => $this->formToken(5 * 24 * 3600)])->assertOk();

        $this->stored();
    }

    public function test_the_sixth_submit_in_a_minute_from_one_address_is_refused_in_json(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->submit(self::HOST, ['email' => "osoba{$i}@example.com"])->assertOk();
        }

        $this->submit(self::HOST, ['email' => 'osoba6@example.com'])
            ->assertStatus(429)
            ->assertExactJson(['message' => __('services.inquiry.too_many')])
            ->assertHeader('Retry-After');
    }

    public function test_one_mailbox_is_limited_across_ip_addresses(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])->submit(self::HOST)->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->submit(self::HOST, ['email' => ' JAN@example.com '])->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->submit(self::HOST, ['email' => 'ktos.inny@example.com'])->assertOk();
    }

    public function test_browsing_the_catalogue_does_not_use_up_the_inquiry_limit(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->get(self::HOST.'/wypozyczalnia')->assertOk();
        }

        $this->submit(self::HOST)->assertOk();
    }

    public function test_another_companys_product_is_not_found(): void
    {
        $other = $this->organization('inna');
        $this->product($other, 'cudzy');

        $this->submit(self::HOST, slug: 'cudzy')->assertNotFound();

        $this->assertNothingStored();
    }

    public function test_an_inactive_product_takes_no_inquiry(): void
    {
        $this->product($this->org, 'wylaczony', ['is_active' => false]);

        $this->submit(self::HOST, slug: 'wylaczony')->assertNotFound();

        $this->assertNothingStored();
    }

    public function test_the_signed_in_customer_and_the_only_branch_are_attached(): void
    {
        $branch = Location::factory()->create(['organization_id' => $this->org->id]);
        $customer = User::factory()->create();

        $this->actingAs($customer)->submit(self::HOST)->assertOk();

        $this->assertSame($customer->id, $this->stored()->user_id);
        $this->assertSame($branch->id, $this->stored()->location_id);
    }

    public function test_a_branch_of_another_company_in_the_session_is_not_attached(): void
    {
        $foreign = Location::factory()->create(['organization_id' => $this->organization('inna')->id]);

        $this->withSession(['selected_location_id' => $foreign->id])->submit(self::HOST)->assertOk();

        $this->assertNull($this->stored()->location_id);
    }

    public function test_the_product_page_renders_the_form_with_the_privacy_link(): void
    {
        $page = Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Polityka prywatności',
            'slug' => 'polityka-prywatnosci',
            'published_at' => now()->subDay(),
        ]);
        $this->setting($this->org, 'cms.'.LegalLinks::PRIVACY, $page->id);

        $this->get(self::HOST.$this->productPath())
            ->assertOk()
            ->assertSee('contact_confirm_url', false)
            ->assertSee('form_token', false)
            ->assertSee(__('services.inquiry.privacy_notice'))
            ->assertSee(__('services.inquiry.privacy_link'));

        // Without it validation errors and the 429 come back as HTML. The request lives in the bundle.
        $this->assertStringContainsString("Accept: 'application/json'", file_get_contents(resource_path('js/inquiry-form.js')));
    }
}
