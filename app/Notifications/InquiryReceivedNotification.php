<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Channels\EmailServiceChannel;
use App\Enums\TemplateKey;
use App\Models\Inquiry;
use App\Services\Email\EmailService;
use App\Support\Inquiries\InquiryEmailCopies;
use App\Support\Settings\SettingsManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Tells the company about a new inquiry. The queue holds the id and the panel link only, so the
 * customer's data does not sit in the queue or in failed_jobs.
 */
class InquiryReceivedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @var list<int> Seconds between attempts, so a short mail outage does not use them all up. */
    public array $backoff = [60, 300, 900];

    public function __construct(
        public readonly int $inquiryId,
        public readonly string $panelUrl,
    ) {
        $this->onQueue('emails');
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [EmailServiceChannel::class];
    }

    public function toEmailService(AnonymousNotifiable $notifiable, EmailService $emailService): void
    {
        // No tenant in a queue worker: the organization comes from the inquiry itself.
        $inquiry = Inquiry::withoutGlobalScope('organization')->find($this->inquiryId);

        if ($inquiry === null) {
            return;
        }

        $organization = $inquiry->organization;
        $location = $inquiry->location()->withoutGlobalScope('organization')->first();
        $notGiven = __('services.inquiry.not_given', [], 'pl');
        $product = $inquiry->service_name ?? __('services.inquiry.general_question', [], 'pl');

        try {
            $emailService->sendFromTemplate(
                TemplateKey::INQUIRY_RECEIVED->value,
                'pl',
                $notifiable->routes[EmailServiceChannel::class],
                [
                    'customer_name' => $inquiry->name,
                    'customer_email' => $inquiry->email,
                    'customer_phone' => $inquiry->phone ?? $notGiven,
                    'product_name' => $product,
                    // The subject is logged and limited to 255 characters: no name, a short product.
                    'product_short' => Str::limit($product, 80),
                    'dates' => $inquiry->datesLabel() ?? $notGiven,
                    'location_name' => $location?->name ?? $notGiven,
                    'message' => $inquiry->message ?? '',
                    'panel_url' => $this->panelUrl,
                    'app_name' => app(SettingsManager::class)->getForOrganization('general.app_name', $organization, $organization->name),
                ],
                [
                    'inquiry_id' => $inquiry->id,
                    'reply_to' => $inquiry->email,
                    'recipient_type' => 'admin',
                    'notification' => 'InquiryReceivedNotification',
                ],
                organization: $organization
            );
        } finally {
            // Also for a send that failed: its row holds the same data.
            app(InquiryEmailCopies::class)->assign($inquiry->id, $organization->id);
        }
    }
}
