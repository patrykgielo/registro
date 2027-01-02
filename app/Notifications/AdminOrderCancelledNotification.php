<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Channels\EmailServiceChannel;
use App\Enums\CancellationReason;
use App\Enums\OrderParty;
use App\Enums\TemplateKey;
use App\Models\Order;
use App\Notifications\Concerns\BuildsOrderRentalEmailVariables;
use App\Notifications\Concerns\ShowsOrderSteps;
use App\Services\Email\EmailService;
use App\Support\Settings\SettingsManager;
use App\Support\TenantUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Tells the company that the customer or the system cancelled an order.
 *
 * Queue: emails.
 */
class AdminOrderCancelledNotification extends Notification implements ShouldQueueAfterCommit
{
    use BuildsOrderRentalEmailVariables;
    use Queueable;
    use ShowsOrderSteps;

    public function __construct(
        public Order $order,
        public CancellationReason $reason,
    ) {
        $this->onQueue('emails');
        $this->rememberSteps($order);
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [EmailServiceChannel::class];
    }

    public function toEmailService(object $notifiable, EmailService $emailService): void
    {
        $language = $notifiable->preferred_language ?? 'pl';
        $order = $this->order->loadMissing(['items', 'organization']);

        try {
            $emailService->sendFromTemplate(
                TemplateKey::ADMIN_ORDER_CANCELLED->value,
                $language,
                $notifiable->email,
                [
                    'customer_name' => trim($order->customer_first_name.' '.$order->customer_last_name),
                    'order_number' => $order->order_number,
                    'total_amount' => number_format((float) $order->total_amount, 2, ',', ' '),
                    'reason' => $this->reason->sentenceForCompany($language),
                    'admin_url' => TenantUrl::admin($order->organization, '/orders/'.$order->id),
                    'app_name' => app(SettingsManager::class)->appName(),
                    ...$this->buildRentalVariables($order),
                ],
                [
                    'order_id' => $order->id,
                    'recipient_type' => 'admin',
                    'notification' => 'AdminOrderCancelledNotification',
                ],
                organization: $order->organization,
                steps: $this->stepsFor(OrderParty::Company)
            );
        } catch (\Exception $e) {
            Log::error('AdminOrderCancelledNotification failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
