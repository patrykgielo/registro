<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Notifications\DataExportCompletedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class ProfileDataExportNotificationTest extends TestCase
{
    use CreatesProfileTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        config(['app.name' => 'Nazwa Platformy', 'mail.from.name' => 'Nazwa Platformy']);
    }

    public function test_link_and_brand_are_fixed_inside_the_request(): void
    {
        Notification::fake();
        $customer = $this->createCustomer(['preferred_language' => 'en']);
        $this->travelTo('2026-12-28 10:15:00');

        $this->actingAs($customer)->get($this->host.'/moje-konto/eksport-danych')->assertOk();

        Notification::assertSentTo(
            $customer,
            DataExportCompletedNotification::class,
            fn (DataExportCompletedNotification $notification): bool => $notification->securityUrl === $this->securityUrl()
                && $notification->branding['brand_name'] === 'Wypożyczalnia Profilowa'
                && $notification->downloadedAt === '28.12.2026 10:15'
                && $notification->locale === 'en'
        );
    }

    public function test_message_is_a_security_notice_from_the_rental_company(): void
    {
        $message = $this->downloadAndReadMail('pl');

        $this->assertSame('Twoje dane zostały pobrane - Wypożyczalnia Profilowa', $message->getSubject());
        $this->assertSame('Wypożyczalnia Profilowa', $message->getFrom()[0]->getName());

        foreach ([(string) $message->getHtmlBody(), (string) $message->getTextBody()] as $body) {
            $this->assertStringContainsString('Wypożyczalnia Profilowa', $body);
            $this->assertStringContainsString('28.12.2026 10:15', $body);
            $this->assertStringContainsString('Jeśli to nie Ty, zmień hasło.', $body);
            $this->assertStringContainsString($this->securityUrl(), $body);
            $this->assertStringNotContainsString('Nazwa Platformy', $body);
            $this->assertStringNotContainsString('24 godzin', $body);
        }
    }

    public function test_message_uses_the_customers_language(): void
    {
        $message = $this->downloadAndReadMail('en');

        $this->assertSame('Your data was downloaded - Wypożyczalnia Profilowa', $message->getSubject());
        $this->assertStringContainsString('If this was not you, change your password.', (string) $message->getTextBody());
        $this->assertStringContainsString('lang="en"', (string) $message->getHtmlBody());
    }

    private function downloadAndReadMail(string $language): Email
    {
        $customer = $this->createCustomer(['preferred_language' => $language]);
        $this->travelTo('2026-12-28 10:15:00');

        // QUEUE_CONNECTION=sync and MAIL_MAILER=array: the real message is rendered and captured.
        $this->actingAs($customer)->get($this->host.'/moje-konto/eksport-danych')->assertOk();

        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        return $messages->first()->getOriginalMessage();
    }
}
