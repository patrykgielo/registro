<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Security notice: "your data was downloaded". The file itself is returned by the request, so
 * there is no link to it and nothing that expires.
 *
 * Every tenant-dependent value arrives as a constructor argument, resolved inside the request:
 * a queue worker has no tenant and no request host, so `route()`, the brand name and the logo URL
 * would all fall back to the platform's (architecture-models.md, "Kolejka nie ma kontekstu
 * żądania"). The default Laravel mail layout is not used for the same reason - its header and
 * footer print `config('app.name')`; the tenant e-mail shell is rendered instead.
 */
class DataExportCompletedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{logo_url: ?string, brand_color: ?string, brand_name: string}  $branding  SettingsManager::emailBrandingFor()
     * @param  array{address_line: string, postal_code: string, city: string, phone: string, email: string}  $contact  SettingsManager::contactDetailsFor()
     */
    public function __construct(
        public readonly string $downloadedAt,
        public readonly string $securityUrl,
        public readonly array $branding,
        public readonly array $contact,
        string $language
    ) {
        $this->locale($language);
        $this->onQueue('emails');
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $brandName = $this->branding['brand_name'];

        $content = [
            'firstName' => $notifiable->first_name,
            'downloadedAt' => $this->downloadedAt,
            'securityUrl' => $this->securityUrl,
            'brandName' => $brandName,
        ];

        return (new MailMessage)
            ->subject(__('account.data_export.mail.subject', ['company' => $brandName]))
            ->from(config('mail.from.address'), $brandName)
            ->view(['emails.branded-layout', 'emails.data-export-downloaded-text'], $content + [
                'bodyHtml' => view('emails.data-export-downloaded', $content)->render(),
                'logoUrl' => $this->branding['logo_url'],
                'brandColor' => $this->branding['brand_color'] ?? '#e5e7eb',
                'contact' => $this->contact,
            ]);
    }
}
