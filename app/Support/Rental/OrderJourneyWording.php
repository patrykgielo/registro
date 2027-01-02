<?php

declare(strict_types=1);

namespace App\Support\Rental;

use App\Enums\OrderParty;
use App\Enums\OrderStepState;
use Carbon\CarbonImmutable;

/**
 * OrderJourney in words, for one reader and one language. E-mails (HTML and text) and pages print the same
 * sentences; none of them is HTML-safe until the view escapes it.
 */
final readonly class OrderJourneyWording
{
    public function __construct(
        private OrderJourney $journey,
        private OrderParty $reader,
        private string $language,
        private bool $extensionWaits = false,
    ) {}

    public function headline(): string
    {
        $number = $this->journey->currentNumber();

        if ($number === null) {
            return __('order_steps.headline.finished', [], $this->language);
        }

        if ($this->journey->steps[$number - 1]->state === OrderStepState::Stopped) {
            return __('order_steps.headline.cancelled', [], $this->language);
        }

        return __('order_steps.headline.current', $this->position($number), $this->language);
    }

    /**
     * Whose turn it is, until when, and what comes next.
     *
     * @return list<string>
     */
    public function summary(): array
    {
        $number = $this->journey->currentNumber();

        if ($number === null) {
            return [];
        }

        $step = $this->journey->steps[$number - 1];

        if ($step->state === OrderStepState::Stopped) {
            return [__('order_steps.cancelled_at', $this->position($number), $this->language)];
        }

        $sentences = $this->journey->isCancelled
            ? [__('order_steps.cancelled_with_equipment_out', [], $this->language)]
            : [];

        $sentences[] = match (true) {
            $this->extensionWaits => __('order_steps.turn.extension', [], $this->language),
            $step->actor === $this->reader => __('order_steps.turn.yours', [], $this->language),
            $step->actor === OrderParty::Customer => __('order_steps.turn.customer', [], $this->language),
            default => __('order_steps.turn.company', [], $this->language),
        };

        $when = $this->when($step);

        if ($when !== '') {
            $sentences[] = match (true) {
                $this->extensionWaits => __('order_steps.current_return', ['when' => $when], $this->language),
                $step->isOverdue => __('order_steps.overdue', ['when' => $when], $this->language),
                $step->isPartlyOverdue => __('order_steps.partly_overdue', ['when' => $this->day($step->from)], $this->language),
                $step->isDeadline => __('order_steps.deadline', ['when' => $when], $this->language),
                default => __('order_steps.when', ['when' => $when], $this->language),
            };
        }

        $next = $this->journey->steps[$number] ?? null;

        if ($next !== null) {
            $sentences[] = __('order_steps.next', ['step' => $this->joined($this->title($next), $this->when($next))], $this->language);
        }

        return $sentences;
    }

    /** @return list<array{title: string, state: string, isCurrent: bool}> */
    public function steps(): array
    {
        $states = __('order_steps.states', [], $this->language);

        return array_map(fn (OrderStep $step): array => [
            'title' => $this->title($step),
            'state' => $this->joined($states[$step->state->value], $this->listedWhen($step)),
            'isCurrent' => $step->state === OrderStepState::Now,
        ], $this->journey->steps);
    }

    /** @return array{number: int, count: int, step: string} */
    private function position(int $number): array
    {
        return [
            'number' => $number,
            'count' => count($this->journey->steps),
            'step' => $this->title($this->journey->steps[$number - 1]),
        ];
    }

    private function title(OrderStep $step): string
    {
        return __('order_steps.titles', [], $this->language)[$step->key];
    }

    /** A date on a cancelled step would read as one that still holds. */
    private function listedWhen(OrderStep $step): string
    {
        return in_array($step->state, [OrderStepState::Stopped, OrderStepState::Dropped], true) ? '' : $this->when($step);
    }

    private function when(OrderStep $step): string
    {
        if ($step->from === null) {
            return '';
        }

        if ($step->until !== null) {
            return __('order_steps.range', ['from' => $this->day($step->from), 'until' => $this->day($step->until)], $this->language);
        }

        if (! $step->isDeadline) {
            return $this->day($step->from);
        }

        $moment = $step->from->format('d.m.Y H:i');

        // "Passed: by 4 January" reads wrong.
        return $step->isOverdue ? $moment : __('order_steps.until', ['when' => $moment], $this->language);
    }

    private function day(CarbonImmutable $day): string
    {
        return $day->format('d.m.Y');
    }

    private function joined(string $words, string $when): string
    {
        return $when === '' ? $words : "{$words}, {$when}";
    }
}
