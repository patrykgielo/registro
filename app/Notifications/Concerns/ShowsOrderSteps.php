<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

use App\Enums\OrderParty;
use App\Models\Order;
use App\Models\User;
use App\Support\Email\GreetingName;
use App\Support\Email\OrderStepsBlock;
use App\Support\Rental\OrderJourney;

/**
 * Every e-mail about an order shows the steps of that order and, when it is for the customer, goes to the address
 * typed in the order.
 */
trait ShowsOrderSteps
{
    /** Null only in a message queued before this property existed; that one goes out without the steps. */
    public ?OrderJourney $journey = null;

    /** Call it in the constructor: the worker reloads the order, and by then it may have moved on. */
    private function rememberSteps(Order $order): void
    {
        $this->journey = OrderJourney::of($order);
    }

    /** @param bool $extensionWaits the message asks the company to answer an extension request */
    private function stepsFor(OrderParty $reader, bool $extensionWaits = false): ?OrderStepsBlock
    {
        return $this->journey === null ? null : new OrderStepsBlock($this->journey, $reader, $extensionWaits);
    }

    private function customerAddress(Order $order, User $notifiable): string
    {
        // After the account is deleted nothing may reach the person any more; its address leads nowhere on purpose.
        return $notifiable->isAnonymized() ? $notifiable->email : ($order->customer_email ?: $notifiable->email);
    }

    /** A company that rents gives no first and last name in the order; then the name comes from the account. */
    private function customerName(Order $order, User $notifiable, string $language): string
    {
        $name = trim($order->customer_first_name.' '.$order->customer_last_name)
            ?: trim($notifiable->first_name.' '.$notifiable->last_name);

        $nameless = __('orders.nameless_customer', [], $language);

        return GreetingName::isConfirmedAddressOf($notifiable, $this->customerAddress($order, $notifiable))
            ? ($name ?: $nameless)
            : GreetingName::forUnverifiedAddress($name, $language, maxWords: 4, fallback: $nameless);
    }
}
