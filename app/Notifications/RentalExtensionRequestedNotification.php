<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Channels\EmailServiceChannel;
use App\Enums\OrderParty;
use App\Enums\TemplateKey;
use App\Models\OrderItemExtensionRequest;
use App\Notifications\Concerns\ShowsOrderSteps;
use App\Services\Email\EmailService;
use App\Support\Settings\SettingsManager;
use App\Support\TenantUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

class RentalExtensionRequestedNotification extends Notification implements ShouldBeUnique, ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;
    use ShowsOrderSteps;

    public function __construct(public OrderItemExtensionRequest $extensionRequest)
    {
        $this->onQueue('emails');
        $this->rememberSteps($extensionRequest->order);
    }

    public function uniqueId(): string
    {
        return 'rental-extension-requested:'.$this->extensionRequest->id;
    }

    public function uniqueFor(): int
    {
        return 300;
    }

    public function via(object $notifiable): array
    {
        return [EmailServiceChannel::class];
    }

    public function toEmailService(object $notifiable, EmailService $emailService): void
    {
        $req = $this->extensionRequest;
        $appName = app(SettingsManager::class)->appName();

        try {
            $emailService->sendFromTemplate(
                TemplateKey::RENTAL_EXTENSION_REQUESTED->value,
                $notifiable->preferred_language ?? 'pl',
                $notifiable->email,
                [
                    'order_number' => $req->order->order_number,
                    'service_name' => $req->orderItem->service_name,
                    'original_end_date' => $req->original_end_date->format('d.m.Y'),
                    'requested_end_date' => $req->requested_end_date->format('d.m.Y'),
                    'additional_days' => $req->additional_days,
                    'additional_amount' => number_format((float) $req->additional_amount, 2, ',', ' '),
                    'admin_url' => TenantUrl::route($req->order->organization, 'filament.admin.resources.extension-requests.index'),
                    'app_name' => $appName,
                ],
                [
                    'extension_request_id' => $req->id,
                    'notification' => 'RentalExtensionRequestedNotification',
                ],
                organization: $req->order->organization,
                steps: $this->stepsFor(OrderParty::Company, extensionWaits: true)
            );
        } catch (\Exception $e) {
            Log::error('RentalExtensionRequestedNotification failed', [
                'extension_request_id' => $req->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
