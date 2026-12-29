<?php

declare(strict_types=1);

namespace App\Filament\Forms\Components;

use App\Models\Location;
use App\Support\Storefront\OpeningExceptions;
use App\Support\Storefront\OpeningHoursEditor;
use App\Support\Storefront\PolishHolidays;
use App\Support\Storefront\WeeklyHours;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Support\Components\Attributes\Exposed;
use Livewire\Attributes\Renderless;

/**
 * "Other hours on chosen dates": one line per date. Errors sit on `<path>.<row>.open`.
 */
final class OpeningExceptionsField extends Field
{
    protected string $view = 'filament.forms.components.opening-exceptions';

    protected function setUp(): void
    {
        parent::setUp();

        $this->default([]);
        $this->afterStateHydrated(fn (self $component, mixed $state, ?Location $record) => $component->state(
            OpeningHoursEditor::exceptionState($state, self::today(), $record?->opening_hours),
        ));
        $this->dehydrateStateUsing(fn (mixed $state): ?array => OpeningHoursEditor::storedExceptions($state, self::today()));
    }

    /** The sibling week field's state, which the holiday button reads in the browser. */
    public function getWeekStatePath(): string
    {
        return preg_replace('/opening_exceptions\z/', 'opening_hours', $this->getStatePath()) ?? '';
    }

    /**
     * The holidays of the next twelve months that are not in the list yet, as closed days. A holiday that falls on
     * a weekday the branch is closed anyway is left out; with no open day at all the closed days say nothing.
     *
     * @return list<array{date: string, reason: string, open: bool, from: string, to: string}>
     */
    #[Exposed]
    #[Renderless]
    public function holidayRows(mixed $week = null, mixed $dates = null): array
    {
        $closed = [];
        $anyOpen = false;

        foreach (WeeklyHours::DAYS as $index => $day) {
            $state = is_array($week) && is_array($week[$index] ?? null) ? $week[$index] : ['unknown' => true];

            if (OpeningHoursEditor::isOpen($state)) {
                $anyOpen = true;
            } elseif (! OpeningHoursEditor::isUnknown($state)) {
                $closed[] = $day;
            }
        }

        $skip = $anyOpen ? $closed : [];

        $taken = is_array($dates) ? array_filter($dates, is_string(...)) : [];
        $rows = [];

        foreach (PolishHolidays::nextTwelveMonths(now(config('app.timezone'))) as $date => $key) {
            $weekday = date('l', strtotime($date));

            if (in_array($date, $taken, true) || in_array($weekday, $skip, true)) {
                continue;
            }

            $rows[] = ['date' => $date, 'reason' => __('opening_hours.holidays')[$key], 'open' => false, 'from' => '', 'to' => ''];
        }

        return $rows;
    }

    public function dehydrateValidationRules(array &$rules): void
    {
        $path = $this->getStatePath();
        $state = $this->getState();

        $rules[$path] = ['present', function (string $attribute, mixed $value, Closure $fail): void {
            if (! self::isList($value)) {
                $fail(__('opening_hours.errors.exceptions'));
            } elseif (count($value) > OpeningHoursEditor::MAX_EXCEPTIONS) {
                $fail(__('opening_hours.errors.too_many', ['max' => OpeningHoursEditor::MAX_EXCEPTIONS]));
            }
        }];

        if (! self::isList($state) || count($state) > OpeningHoursEditor::MAX_EXCEPTIONS) {
            return;
        }

        $seen = [];
        $number = 0;

        foreach ($state as $index => $row) {
            $number++;
            $date = OpeningExceptions::isDate($row['date'] ?? null) ? $row['date'] : null;
            $repeated = $date !== null && isset($seen[$date]);

            if ($date !== null) {
                $seen[$date] = true;
            }

            foreach (['date', 'reason', 'from', 'to'] as $key) {
                $rules["{$path}.{$index}.{$key}"] = ['nullable'];
            }

            $rules["{$path}.{$index}.open"] = [function (string $attribute, mixed $value, Closure $fail) use ($row, $number, $date, $repeated): void {
                $error = self::rowError($row, $number, $date, $repeated);

                if ($error !== null) {
                    $fail($error);
                }
            }];
        }
    }

    /** @param array<mixed> $row */
    private static function rowError(array $row, int $number, ?string $date, bool $repeated): ?string
    {
        if ($date === null) {
            return __('opening_hours.errors.date', ['number' => $number]);
        }

        // Dropped on save, so nothing about it needs fixing.
        if ($date < self::today()) {
            return null;
        }

        $name = ['date' => date('d.m.Y', strtotime($date))];
        $reason = $row['reason'] ?? null;

        if ($repeated) {
            return __('opening_hours.errors.repeated', $name);
        }

        if ($reason !== null && (! is_string($reason) || mb_strlen($reason) > OpeningHoursEditor::MAX_REASON)) {
            return __('opening_hours.errors.reason', $name + ['max' => OpeningHoursEditor::MAX_REASON]);
        }

        if (! OpeningHoursEditor::isOpen($row)) {
            return null;
        }

        $from = OpeningHoursEditor::time($row['from'] ?? null);
        $to = OpeningHoursEditor::time($row['to'] ?? null);

        return match (true) {
            $from === null || $to === null => __('opening_hours.errors.date_times', $name),
            OpeningHoursEditor::minutes($to) <= OpeningHoursEditor::minutes($from) => __('opening_hours.errors.date_order', $name),
            default => null,
        };
    }

    /** A list of rows that each say whether the day is open. */
    private static function isList(mixed $state): bool
    {
        // A key with a dot in it would be read as a path by the validator.
        return is_array($state)
            && array_is_list($state)
            && array_filter($state, fn (mixed $row): bool => ! is_array($row) || ! array_key_exists('open', $row)) === [];
    }

    private static function today(): string
    {
        return now(config('app.timezone'))->format('Y-m-d');
    }
}
