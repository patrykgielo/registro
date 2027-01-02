<?php

declare(strict_types=1);

namespace App\Support\Rental;

use App\Enums\OrderParty;
use App\Enums\OrderStepState;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The steps of an order as they stand at one moment: what is done, who acts now and until when, what comes next.
 * The one source for every place that shows them. Words are in OrderJourneyWording.
 *
 * A message takes it when it is created, not when it is sent: a queued e-mail must not show a later stage.
 */
final readonly class OrderJourney
{
    private const PLACED = 'placed';

    private const ONLINE_PAYMENT = 'online_payment';

    private const COMPANY_CONFIRMATION = 'company_confirmation';

    private const PICKUP = 'pickup';

    private const RETURN = 'return';

    /** @param non-empty-list<OrderStep> $steps */
    private function __construct(
        public array $steps,
        public bool $isCancelled,
    ) {}

    public static function of(Order $order): self
    {
        $isCancelled = $order->status === 'cancelled';
        $stage = $isCancelled ? self::statusBeforeCancellation($order) : (string) $order->status;

        $keys = self::stepsOf($order);
        $current = self::currentStep($order, $stage);
        $position = $current === null ? count($keys) : (int) array_search($current, $keys, true);
        // The equipment is still with the customer, so the return stays to be done.
        $isStopped = $isCancelled && $stage !== 'in_progress';
        $days = self::daysOf($order);

        $steps = [];

        foreach ($keys as $index => $key) {
            $state = match (true) {
                $index < $position => OrderStepState::Done,
                $index > $position => $isStopped ? OrderStepState::Dropped : OrderStepState::Later,
                default => $isStopped ? OrderStepState::Stopped : OrderStepState::Now,
            };

            $steps[] = self::step($order, $key, $state, $days);
        }

        return new self($steps, $isCancelled);
    }

    /** The step that waits for somebody, or the one the order was cancelled on. Null when everything is done. */
    public function currentNumber(): ?int
    {
        foreach ($this->steps as $index => $step) {
            if (in_array($step->state, [OrderStepState::Now, OrderStepState::Stopped], true)) {
                return $index + 1;
            }
        }

        return null;
    }

    /**
     * The path of this order. The number of steps and "what comes next" follow from this list, so a new step is
     * one entry here, its stage in currentStep(), its dates in step() and its name in `order_steps.titles`.
     *
     * @return non-empty-list<string>
     */
    private static function stepsOf(Order $order): array
    {
        return $order->isOfflineSettlement()
            ? [self::PLACED, self::COMPANY_CONFIRMATION, self::PICKUP, self::RETURN]
            : [self::PLACED, self::ONLINE_PAYMENT, self::COMPANY_CONFIRMATION, self::PICKUP, self::RETURN];
    }

    private static function currentStep(Order $order, string $stage): ?string
    {
        return match ($stage) {
            'paid' => self::COMPANY_CONFIRMATION,
            'confirmed' => self::PICKUP,
            'in_progress' => self::RETURN,
            'completed', 'refunded' => null,
            default => $order->isOfflineSettlement() ? self::COMPANY_CONFIRMATION : self::ONLINE_PAYMENT,
        };
    }

    /** @param array<string, CarbonImmutable|null> $days */
    private static function step(Order $order, string $key, OrderStepState $state, array $days): OrderStep
    {
        if ($state === OrderStepState::Done) {
            return new OrderStep(self::titleOf($order, $key), self::actorOf($key), $state, self::immutable(match ($key) {
                self::PLACED => $order->created_at,
                self::ONLINE_PAYMENT => $order->paid_at,
                self::RETURN => $order->completed_at,
                default => null,
            }));
        }

        if (in_array($key, [self::PICKUP, self::RETURN], true)) {
            $from = $days["{$key}_from"];
            $until = $days["{$key}_until"];
            $hasPassed = fn (?CarbonImmutable $day): bool => $state === OrderStepState::Now && $day?->isBefore(CarbonImmutable::today()) === true;

            return new OrderStep(
                self::titleOf($order, $key),
                self::actorOf($key),
                $state,
                $from,
                $from !== null && $until !== null && ! $until->isSameDay($from) ? $until : null,
                isOverdue: $hasPassed($until ?? $from),
                isPartlyOverdue: $hasPassed($from) && ! $hasPassed($until ?? $from),
            );
        }

        // `expires_at` keeps its old value once the order is paid or confirmed; then it is no deadline any more.
        $deadline = $state === OrderStepState::Now && $order->status === 'pending_payment' ? self::immutable($order->expires_at) : null;

        return new OrderStep(
            self::titleOf($order, $key),
            self::actorOf($key),
            $state,
            $deadline,
            isDeadline: $deadline !== null,
            isOverdue: $deadline?->isPast() === true,
        );
    }

    private static function titleOf(Order $order, string $key): string
    {
        return $key === self::PICKUP && $order->awaitsOfflinePayment() ? 'pickup_and_payment' : $key;
    }

    private static function actorOf(string $key): OrderParty
    {
        return $key === self::COMPANY_CONFIRMATION ? OrderParty::Company : OrderParty::Customer;
    }

    /**
     * First and last pickup and return day. Read from the database: an extension changes the items after the
     * order was loaded.
     *
     * @return array<string, CarbonImmutable|null>
     */
    private static function daysOf(Order $order): array
    {
        $row = $order->items()->toBase()->selectRaw(
            'MIN(start_date) as pickup_from, MAX(start_date) as pickup_until, MIN(end_date) as return_from, MAX(end_date) as return_until'
        )->first();

        $day = fn (?string $value): ?CarbonImmutable => $value === null ? null : CarbonImmutable::parse($value)->startOfDay();

        return [
            'pickup_from' => $day($row?->pickup_from) ?? self::immutable($order->pickup_at)?->startOfDay(),
            'pickup_until' => $day($row?->pickup_until),
            'return_from' => $day($row?->return_from),
            'return_until' => $day($row?->return_until),
        ];
    }

    /** A cancelled order does not keep its earlier status; the history does, and it is written before any event. */
    private static function statusBeforeCancellation(Order $order): string
    {
        return (string) ($order->stateHistory()
            ->forField('status')
            ->to('cancelled')
            ->latest('id')
            ->value('from') ?? 'pending_payment');
    }

    private static function immutable(?CarbonInterface $moment): ?CarbonImmutable
    {
        return $moment === null ? null : CarbonImmutable::instance($moment);
    }
}
