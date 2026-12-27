<?php

declare(strict_types=1);

namespace App\Filament\Sections;

use App\Filament\Forms\Components\SectionBuilder;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;

/**
 * Filament's Builder validates, dehydrates and sanitises only the entries whose block it renders; every other
 * entry of the submitted state reaches the database as sent, and `->visible()` on a block changes nothing about
 * that. So those entries must be exactly the ones stored now.
 */
final class SectionGuard implements ValidationRule
{
    public const MESSAGE = 'Sekcje z kodem HTML dodaje i zmienia tylko administrator platformy. Odśwież stronę i wprowadź zmiany jeszcze raz.';

    /** Laravel skips other rules for a null or missing value, and saving that would delete the stored sections. */
    public bool $implicit = true;

    public function __construct(private readonly SectionBuilder $builder) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->canonical($this->submitted()) !== $this->canonical($this->stored())) {
            $fail(self::MESSAGE);
        }
    }

    /** @return array<int, mixed> entries of the submitted state the form does not process */
    private function submitted(): array
    {
        // Before reading the state: building the items gives unsafe keys new ones.
        $rendered = $this->builder->getItems();
        $state = $this->builder->getRawState();

        // A rendered key is safe to take on trust: a dotted one would be read as a nested path, and Filament gives
        // it a new one before it builds the items (SectionGuardTest pins that).
        return array_values(array_filter(
            is_array($state) ? $state : [],
            fn (int|string $key): bool => ! isset($rendered[$key]),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /** @return array<int, mixed> the same kind of entries in the row as this request loaded it */
    private function stored(): array
    {
        // Livewire reloads the record on every request; the original ignores whatever was set on the model since.
        $record = $this->builder->getRecord();
        $content = $record instanceof Model ? $record->getOriginal($this->builder->getName()) : null;
        $types = $this->builder->offeredTypes();

        return array_values(array_filter(
            is_array($content) ? $content : [],
            fn (mixed $entry): bool => ! (is_array($entry) && in_array($entry['type'] ?? null, $types, true)),
        ));
    }

    /** Strict on values and types, blind to key order (MySQL reorders JSON keys) and to 1.0 against 1. */
    private function canonical(mixed $value): string
    {
        return json_encode($this->sortKeys($value), JSON_THROW_ON_ERROR);
    }

    private function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        ksort($value);

        return array_map($this->sortKeys(...), $value);
    }
}
