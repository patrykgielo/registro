<?php

declare(strict_types=1);

namespace App\Support\Rental;

use App\Enums\OrderParty;
use App\Enums\OrderStepState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use LogicException;

/**
 * OrderJourney in words, for one reader and one language. E-mails (HTML and text) and pages print the same
 * sentences; none of them is HTML-safe until the view escapes it.
 *
 * The headline says what happens now, the sentence under it what the reader does about it, the list the whole way.
 * A date stands in the headline and in the list, never a third time.
 */
final readonly class OrderJourneyWording
{
    private const MARK_DONE = '✓';

    private const MARK_NOW = '→';

    private const MARK_CANCELLED = '✕';

    public function __construct(
        private OrderJourney $journey,
        private OrderParty $reader,
        private string $language,
        private bool $extensionWaits = false,
    ) {}

    public function headline(): string
    {
        $step = $this->currentStep();

        if ($this->extensionWaits) {
            return $this->say('headline.extension');
        }

        return match (true) {
            $step === null => $this->say('headline.finished'),
            $step->state === OrderStepState::Stopped => $this->say('headline.cancelled'),
            $this->journey->isCancelled => $this->say('headline.cancelled_with_equipment_out'),
            $step->isOverdue, $step->isPartlyOverdue => $this->overdue($step),
            default => $this->whatHappensNow($step),
        };
    }

    /** @return list<string> */
    public function summary(): array
    {
        $step = $this->currentStep();

        if ($step === null) {
            return [];
        }

        if ($step->state === OrderStepState::Stopped) {
            return [$this->say("cancelled_before.{$step->key}")];
        }

        $sentences = [];

        // Here the headline speaks of something else, so the date of the return is said below it.
        if ($step->key === 'return' && ($this->extensionWaits || $this->journey->isCancelled)) {
            $sentences[] = $step->isOverdue || $step->isPartlyOverdue ? $this->overdue($step).'.' : $this->dated($step, "steps.{$this->reader->value}.{$step->key}").'.';
        }

        if (! $this->extensionWaits && $this->reader === OrderParty::Customer) {
            array_push($sentences, ...$this->whatToDo($step));
        }

        return $sentences;
    }

    /** @return list<array{mark: string, markName: ?string, text: string, isCurrent: bool}> `markName`: the mark for a screen reader */
    public function steps(): array
    {
        $lines = [];

        foreach ($this->journey->steps as $index => $step) {
            if ($step->state === OrderStepState::Stopped) {
                // What was to come after it will not happen.
                $lines[] = ['mark' => self::MARK_CANCELLED, 'markName' => $this->say('marks.cancelled'), 'text' => $this->say('headline.cancelled'), 'isCurrent' => true];

                break;
            }

            $lines[] = [
                'mark' => match ($step->state) {
                    OrderStepState::Done => self::MARK_DONE,
                    OrderStepState::Now => self::MARK_NOW,
                    default => ($index + 1).'.',
                },
                'markName' => match ($step->state) {
                    OrderStepState::Done => $this->say('marks.done'),
                    OrderStepState::Now => $this->say('marks.now'),
                    default => null,
                },
                'text' => $step->state === OrderStepState::Done ? $this->done($step) : $this->ahead($step),
                'isCurrent' => $step->state === OrderStepState::Now,
            ];
        }

        return $lines;
    }

    private function currentStep(): ?OrderStep
    {
        $number = $this->journey->currentNumber();

        return $number === null ? null : $this->journey->steps[$number - 1];
    }

    private function whatHappensNow(OrderStep $step): string
    {
        $key = "headline.{$this->reader->value}.{$step->key}";

        if ($step->key === 'pickup' && $this->journey->rentalDue > 0) {
            $key .= '_and_payment';
        }

        return $this->dated($step, $key);
    }

    private function overdue(OrderStep $step): string
    {
        return $this->say(
            ($step->isPartlyOverdue ? 'partly_overdue.' : 'overdue.').$step->key,
            ['when' => $step->isDeadline ? $this->moment($step) : $this->day($step->until !== null && ! $step->isPartlyOverdue ? $step->until : $step->from)],
        );
    }

    /** @return list<string> */
    private function whatToDo(OrderStep $step): array
    {
        if ($step->isOverdue || $step->isPartlyOverdue) {
            return [$this->say("to_do.overdue.{$step->key}")];
        }

        return match ($step->key) {
            'company_confirmation' => [
                $step->from === null ? $this->say('to_do.answer') : $this->say('to_do.answer_by', ['when' => $this->moment($step)]),
                $this->say('to_do.nothing'),
            ],
            default => [],
        };
    }

    private function done(OrderStep $step): string
    {
        $text = $this->say("done.{$step->key}");

        return $step->from === null ? $text : "{$text}, {$this->day($step->from)}";
    }

    private function ahead(OrderStep $step): string
    {
        $text = $this->dated($step, "steps.{$this->reader->value}.{$step->key}");

        return $step->key === 'pickup' && $this->money() !== ''
            ? $text.'. '.$this->say("money.{$this->reader->value}", ['amount' => $this->money()])
            : $text;
    }

    /** The same sentence in three shapes: without a date, with one, with a range. */
    private function dated(OrderStep $step, string $key): string
    {
        return match (true) {
            $step->from === null => $this->say("{$key}.plain"),
            $step->until !== null => $this->say("{$key}.range", ['from' => $this->day($step->from), 'until' => $this->day($step->until)]),
            default => $this->say("{$key}.on", ['when' => match (true) {
                $step->isDeadline => $this->say('deadline', ['day' => $this->day($step->from), 'hour' => $step->from->format('H:i')]),
                $step->closesAt !== null => $this->say('until_hour', ['day' => $this->day($step->from), 'hour' => $step->closesAt]),
                default => $this->day($step->from),
            }]),
        };
    }

    private function money(): string
    {
        $rental = $this->journey->rentalDue;
        $deposit = $this->journey->depositDue;

        return match (true) {
            $rental > 0 && $deposit > 0 => $this->say('money.both', ['rental' => $this->amount($rental), 'deposit' => $this->amount($deposit)]),
            $rental > 0 => $this->say('money.rental', ['rental' => $this->amount($rental)]),
            $deposit > 0 => $this->say('money.deposit', ['deposit' => $this->amount($deposit)]),
            default => '',
        };
    }

    /** Hard spaces: on a phone the line must not break inside an amount. */
    private function amount(float $amount): string
    {
        return number_format($amount, 2, ',', "\u{00A0}")."\u{00A0}zł";
    }

    private function moment(OrderStep $step): string
    {
        return $this->say('moment', ['day' => $this->day($step->from), 'hour' => $step->from->format('H:i')]);
    }

    /** A hard space here too: "7" alone at the end of a line is not a date. */
    private function day(CarbonImmutable $day): string
    {
        return str_replace(' ', "\u{00A0}", $day->locale($this->language)->isoFormat($day->isCurrentYear() ? 'D MMMM' : 'D MMMM YYYY'));
    }

    /** @param array<string, string> $values */
    private function say(string $key, array $values = []): string
    {
        $replacements = array_combine(array_map(fn (string $name): string => ":{$name}", array_keys($values)), $values);
        // Every group by its full name: the localisation tests check literal keys only.
        $text = Arr::get([
            'headline' => __('order_steps.headline', [], $this->language),
            'overdue' => __('order_steps.overdue', [], $this->language),
            'partly_overdue' => __('order_steps.partly_overdue', [], $this->language),
            'to_do' => __('order_steps.to_do', [], $this->language),
            'cancelled_before' => __('order_steps.cancelled_before', [], $this->language),
            'done' => __('order_steps.done', [], $this->language),
            'steps' => __('order_steps.steps', [], $this->language),
            'money' => __('order_steps.money', [], $this->language),
            'marks' => __('order_steps.marks', [], $this->language),
            'moment' => __('order_steps.moment', [], $this->language),
            'deadline' => __('order_steps.deadline', [], $this->language),
            'until_hour' => __('order_steps.until_hour', [], $this->language),
        ], $key);

        // A missing text must stop the tests, not go out to a customer as the name of a key.
        return strtr(is_string($text) ? $text : throw new LogicException("No text order_steps.{$key} in {$this->language}."), $replacements);
    }
}
