<?php

declare(strict_types=1);

namespace App\Actions\Inquiries;

use App\Channels\EmailServiceChannel;
use App\Enums\InquiryStatus;
use App\Models\Inquiry;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use App\Notifications\InquiryReceivedNotification;
use App\Support\Inquiries\InquiryNoticeBudget;
use App\Support\Inquiries\InquiryRecipient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Saves the inquiry, then tells the company. The record is what matters: nothing that happens to
 * the e-mail afterwards may lose it or reach the customer.
 */
final class SubmitInquiry
{
    public function __construct(
        private readonly InquiryRecipient $recipient,
        private readonly InquiryNoticeBudget $budget,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Validated form fields
     */
    public function handle(
        Organization $organization,
        ?Service $service,
        array $data,
        ?User $customer,
        ?Location $location,
        ?string $sourcePath,
    ): Inquiry {
        $inquiry = new Inquiry($data);
        $inquiry->organization_id = $organization->id;
        $inquiry->service_id = $service?->id;
        $inquiry->service_name = $service?->name;
        $inquiry->location_id = $location?->organization_id === $organization->id ? $location->id : null;
        $inquiry->user_id = $customer?->id;
        $inquiry->source_path = $sourcePath;
        $inquiry->status = InquiryStatus::New;
        $inquiry->save();

        $this->notify($organization, $inquiry);

        return $inquiry;
    }

    private function notify(Organization $organization, Inquiry $inquiry): void
    {
        try {
            $address = $this->recipient->for($organization);

            if ($address === null) {
                Log::warning('Inquiry saved, but the company has no address for the notice', [
                    'inquiry_id' => $inquiry->id,
                    'organization_id' => $organization->id,
                ]);

                return;
            }

            if (! $this->budget->take($organization)) {
                return;
            }

            // Built here, in the request: it has the company's own host on both stack models, and
            // the queue worker has none.
            $panelUrl = route('filament.admin.resources.inquiries.view', ['record' => $inquiry->id]);

            Notification::route(EmailServiceChannel::class, $address)
                ->notify(new InquiryReceivedNotification($inquiry->id, $panelUrl));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
