<?php

declare(strict_types=1);

namespace App\Support\Rental;

use App\Enums\OrderParty;
use App\Enums\OrderStepState;
use Carbon\CarbonImmutable;

/**
 * One step of OrderJourney. Travels inside queued messages, so it holds plain values only.
 */
final readonly class OrderStep
{
    /**
     * @param  string  $key  name in `order_steps.steps`
     * @param  CarbonImmutable|null  $from  a done step: when it happened, null when nobody recorded it. Any other: its date
     * @param  CarbonImmutable|null  $until  set only when the items of the order have different dates
     * @param  bool  $isDeadline  the date is a limit with an hour ("until"), not a day the step is planned for
     * @param  string|null  $closesAt  'HH:MM', when the branch closes on the return day; null when its hours are not known
     * @param  bool  $isPartlyOverdue  the date has passed for some items only; $from is the first of those dates
     */
    public function __construct(
        public string $key,
        public OrderParty $actor,
        public OrderStepState $state,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $until = null,
        public bool $isDeadline = false,
        public bool $isOverdue = false,
        public bool $isPartlyOverdue = false,
        public ?string $closesAt = null,
    ) {}
}
