<?php

declare(strict_types=1);

namespace App\Filament\Forms\Components;

use App\Models\Location;
use App\Support\Storefront\OpeningHoursEditor;
use App\Support\Storefront\WeeklyHours;
use Closure;
use Filament\Forms\Components\Field;

/**
 * The ordinary week: seven fixed days, each on or off with a time range. Its state is the editor's own
 * (OpeningHoursEditor::weekState); the column keeps the {label, hours} rows.
 *
 * Errors sit on `<path>.<day>.open`, one message per day, naming the day.
 */
final class OpeningWeekField extends Field
{
    protected string $view = 'filament.forms.components.opening-week';

    protected function setUp(): void
    {
        parent::setUp();

        $this->afterStateHydrated(fn (self $component, mixed $state, ?Location $record) => $component->state(
            OpeningHoursEditor::weekState($state, $record?->opening_note),
        ));
        $this->dehydrateStateUsing(fn (mixed $state, ?Location $record): ?array => OpeningHoursEditor::storedWeek(
            $state,
            $record?->opening_hours,
            $record?->opening_note,
        ));
    }

    /**
     * Whether saving would move part of an old free-text entry out of the days and into the note.
     */
    public function hasUnreadEntries(): bool
    {
        $record = $this->getRecord();

        if (! $record instanceof Location) {
            return false;
        }

        $weekly = WeeklyHours::from($record->opening_hours);

        return ! $weekly->readable;
    }

    public function dehydrateValidationRules(array &$rules): void
    {
        $path = $this->getStatePath();
        $state = $this->getState();

        $rules[$path] = ['required', function (string $attribute, mixed $value, Closure $fail): void {
            if (! self::isWeek($value)) {
                $fail(__('opening_hours.errors.week'));
            }
        }];

        if (! self::isWeek($state)) {
            return;
        }

        foreach ($state as $index => $day) {
            $rules["{$path}.{$index}.unknown"] = ['nullable'];
            $rules["{$path}.{$index}.from"] = ['nullable'];
            $rules["{$path}.{$index}.to"] = ['nullable'];
            $rules["{$path}.{$index}.open"] = [function (string $attribute, mixed $value, Closure $fail) use ($day, $index): void {
                if (! OpeningHoursEditor::isOpen($day)) {
                    return;
                }

                $name = ['day' => __('storefront.hours.days')[strtolower(WeeklyHours::DAYS[$index])]];
                $from = OpeningHoursEditor::time($day['from'] ?? null);
                $to = OpeningHoursEditor::time($day['to'] ?? null);

                if ($from === null || $to === null) {
                    $fail(__('opening_hours.errors.day_times', $name));
                } elseif (OpeningHoursEditor::minutes($to) <= OpeningHoursEditor::minutes($from)) {
                    $fail(__('opening_hours.errors.day_order', $name));
                }
            }];
        }
    }

    /** Exactly seven days, Monday to Sunday, each a list of values. */
    private static function isWeek(mixed $state): bool
    {
        return is_array($state)
            && array_keys($state) === array_keys(WeeklyHours::DAYS)
            && array_filter($state, fn (mixed $day): bool => ! is_array($day) || ! array_key_exists('open', $day)) === [];
    }
}
