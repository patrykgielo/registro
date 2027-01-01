<?php

declare(strict_types=1);

namespace App\Events;

use App\Enums\CancellationReason;
use App\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Order Cancelled Event
 *
 * Dispatched when an order is cancelled. Triggers an email to the customer and, when the
 * customer or the system cancelled, one to the company.
 */
class OrderCancelled
{
    use Dispatchable;
    use SerializesModels;

    /**
     * Create a new event instance.
     *
     * @param  \App\Models\Order  $order  The cancelled order
     * @param  string|null  $messageForCustomer  What staff wrote to the customer, if anything
     * @param  bool  $notify  Whether anyone should be told by email. False for internal-compensation scenarios (e.g. P24
     *                        registration failure) where the customer never actually
     *                        saw a completed order — see OrderService::cancel().
     */
    public function __construct(
        public Order $order,
        public CancellationReason $reason = CancellationReason::Staff,
        public ?string $messageForCustomer = null,
        public bool $notify = true,
    ) {}
}
