<?php

namespace App\Filament\Resources\RentalCategoryResource\Pages;

use App\Filament\Resources\RentalCategoryResource;
use App\Models\RentalCategory;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListRentalCategories extends ListRecords
{
    protected static string $resource = RentalCategoryResource::class;

    /**
     * A new order is not an edit of the categories: a bumped `updated_at` would make a catalogue import
     * revert treat every dragged category as changed by the owner and keep it.
     *
     * @param  array<int | string>  $order
     */
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        RentalCategory::withoutTimestamps(fn () => parent::reorderTable($order, $draggedRecordKey));
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
