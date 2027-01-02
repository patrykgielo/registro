<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Channels\EmailServiceChannel;
use App\Enums\CancellationReason;
use App\Enums\OrderParty;
use App\Enums\TemplateKey;
use App\Models\Order;
use App\Notifications\Concerns\ShowsOrderSteps;
use App\Services\Email\EmailService;
use App\Support\TenantUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Order Cancelled Notification
 *
 * Sent to the customer when an order is cancelled (by admin or expiry).
 * Queue: emails | Unique per order for 5 minutes.
 */
class OrderCancelledNotification extends Notification implements ShouldBeUnique, ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;
    use ShowsOrderSteps;

    /**
     * Create a new notification instance.
     *
     * @param  string|null  $messageForCustomer  What staff wrote to the customer; replaces the
     *                                           standard sentence of the reason
     */
    public function __construct(
        public Order $order,
        public CancellationReason $reason = CancellationReason::Staff,
        public ?string $messageForCustomer = null,
    ) {
        $this->onQueue('emails');
        $this->rememberSteps($order);
    }

    /**
     * Get the unique ID for the notification.
     */
    public function uniqueId(): string
    {
        return 'order-cancelled:'.$this->order->id;
    }

    /**
     * Get the number of seconds the unique lock should be maintained.
     */
    public function uniqueFor(): int
    {
        return 300; // 5 minutes
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [EmailServiceChannel::class];
    }

    /**
     * Send via EmailService channel.
     */
    public function toEmailService(object $notifiable, EmailService $emailService): void
    {
        $language = $notifiable->preferred_language ?? 'pl';
        $order = $this->order;
        // The text version of the template ends the sentence itself.
        $message = rtrim(trim((string) $this->messageForCustomer), '.');
        $customerName = $this->customerName($order, $notifiable, $language);

        $order->loadMissing('organization');

        try {
            $emailService->sendFromTemplate(
                TemplateKey::ORDER_CANCELLED->value,
                $language,
                $this->customerAddress($order, $notifiable),
                [
                    'customer_name' => $customerName,
                    'order_number' => $order->order_number,
                    'reason' => $message ?: $this->reason->sentenceForCustomer($language),
                    'orders_url' => TenantUrl::route($order->organization, 'orders.index'),
                    'app_name' => app(\App\Support\Settings\SettingsManager::class)->appName(),
                ],
                [
                    'order_id' => $order->id,
                    'notification' => 'OrderCancelledNotification',
                ],
                organization: $order->organization,
                steps: $this->stepsFor(OrderParty::Customer)
            );
        } catch (\Exception $e) {
            Log::error('OrderCancelledNotification failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
