<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why an order was cancelled. Kept in the order's status history as `reason_code`.
 */
enum CancellationReason: string
{
    /** Statuses of an order that is not finished yet. */
    public const OPEN_STATUSES = ['pending_payment', 'paid', 'confirmed', 'in_progress'];

    case CompanyTimeout = 'company_timeout';
    case PaymentTimeout = 'payment_timeout';
    case PaymentFailed = 'payment_failed';
    case Customer = 'customer';
    case Staff = 'staff';
    case Closing = 'closing';

    /**
     * What this side may cancel. OrderService::cancel() checks it after the row lock.
     *
     * @return list<string>
     */
    public function cancellableStatuses(): array
    {
        return match ($this) {
            self::Closing => self::OPEN_STATUSES,
            self::Staff => ['pending_payment', 'paid', 'confirmed'],
            default => ['pending_payment'],
        };
    }

    /** The company is told only about what it did not decide itself. */
    public function isNewsToTheCompany(): bool
    {
        return in_array($this, [self::CompanyTimeout, self::PaymentTimeout, self::Customer], strict: true);
    }

    public function sentenceForCustomer(string $locale): string
    {
        return match ($this) {
            self::CompanyTimeout => __('orders.cancellation.for_customer.company_timeout', [], $locale),
            self::PaymentTimeout => __('orders.cancellation.for_customer.payment_timeout', [], $locale),
            self::PaymentFailed => __('orders.cancellation.for_customer.payment_failed', [], $locale),
            self::Customer => __('orders.cancellation.for_customer.customer', [], $locale),
            self::Staff => __('orders.cancellation.for_customer.staff', [], $locale),
            self::Closing => __('orders.cancellation.for_customer.closing', [], $locale),
        };
    }

    /** Empty when the company gets no message: see isNewsToTheCompany(). */
    public function sentenceForCompany(string $locale): string
    {
        return match ($this) {
            self::CompanyTimeout => __('orders.cancellation.for_company.company_timeout', [], $locale),
            self::PaymentTimeout => __('orders.cancellation.for_company.payment_timeout', [], $locale),
            self::Customer => __('orders.cancellation.for_company.customer', [], $locale),
            default => '',
        };
    }
}
