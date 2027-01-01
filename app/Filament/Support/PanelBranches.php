<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\Location;
use App\Models\Order;
use Closure;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * How the panel names a branch on lists and on an order, in one place: "(zamknięty)" when it is
 * closed, "(wyłączony)" when it is switched off, "(usunięty)" when only the name copied onto the
 * record is left.
 *
 * Make one instance per table or page. It remembers the branches of the current company, so it must
 * never be shared between requests.
 */
final class PanelBranches
{
    /** @var array<int, string>|null */
    private ?array $names = null;

    /**
     * Every branch of the current company, switched-off and closed ones too.
     *
     * @return array<int, string>
     */
    public function names(): array
    {
        return $this->names ??= Location::query()->ordered()->get(['id', 'name', 'is_active', 'closed_at'])
            ->mapWithKeys(fn (Location $branch): array => [
                $branch->id => $branch->name.match (true) {
                    $branch->isClosed() => ' (zamknięty)',
                    ! $branch->is_active => ' (wyłączony)',
                    default => '',
                },
            ])
            ->all();
    }

    /**
     * @param  mixed  $id  a filter value comes from the address bar, so it may be anything
     */
    public function name(mixed $id): ?string
    {
        return is_int($id) || is_string($id) ? ($this->names()[$id] ?? null) : null;
    }

    /**
     * A company with one branch has nothing to choose or tell apart.
     */
    public function areSeveral(): bool
    {
        return count($this->names()) > 1;
    }

    public function ofOrder(Order $order): ?string
    {
        return $this->name($order->pickup_location_id)
            ?? (filled($order->pickup_location_name) ? $order->pickup_location_name.' (usunięty)' : null);
    }

    /**
     * @param  Closure(Model): ?string  $nameOf
     */
    public function column(string $attribute, Closure $nameOf): TextColumn
    {
        return TextColumn::make($attribute)
            ->label('Oddział')
            ->state(fn (Model $record): ?string => $nameOf($record))
            ->placeholder('—')
            ->wrap()
            ->toggleable()
            ->visible(fn (): bool => $this->areSeveral());
    }

    /**
     * @param  (Closure(Builder, int): Builder)|null  $narrow  when "in this branch" is more than one column
     */
    public function filter(string $attribute, ?Closure $narrow = null): SelectFilter
    {
        return SelectFilter::make($attribute)
            ->label('Oddział')
            ->options(fn (): array => $this->names())
            // An unknown branch must not look like a branch without records: empty list AND a visible label.
            ->query(fn (Builder $query, array $data): Builder => match (true) {
                blank($data['value'] ?? null) => $query,
                $this->name($data['value']) === null => $query->whereRaw('1 = 0'),
                default => $narrow === null
                    ? $query->where($attribute, $data['value'])
                    : $narrow($query, (int) $data['value']),
            })
            ->indicateUsing(fn (array $state): array => blank($state['value'] ?? null)
                ? []
                : ['Oddział: '.($this->name($state['value']) ?? 'nieznany lub usunięty')])
            // Filament ignores a hidden filter even when the address carries its value. A saved link to a
            // branch deleted since would then open the whole company's list without a word.
            ->visible(fn (HasTable $livewire): bool => $this->areSeveral()
                || filled(data_get($livewire, "tableFilters.{$attribute}.value")));
    }

    /**
     * Shown in a company with one branch only when the order's own branch was deleted: its documents
     * still name that branch.
     */
    public static function orderEntry(): TextEntry
    {
        $branches = new self;

        return TextEntry::make('pickup_location_name')
            ->label('Oddział odbioru')
            ->state(fn (Order $record): ?string => $branches->ofOrder($record))
            ->placeholder('—')
            // The page has two columns; without this the line takes a cell and shifts every section.
            ->columnSpanFull()
            ->visible(fn (Order $record): bool => $branches->areSeveral()
                || (filled($record->pickup_location_name) && $branches->name($record->pickup_location_id) === null));
    }
}
