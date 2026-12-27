<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Support\ContentGrid\GridCategoryOptions;
use Filament\Forms;
use Filament\Schemas\Components\Utilities\Get;

/** "Wszystkie aktywne" or "Wybrane": the fields `source` and `category_ids` of the category blocks. */
final class CategoryPickFields
{
    /** @return array<int, Forms\Components\Field> */
    public static function make(int $max): array
    {
        return [
            BlockShell::fallBackTo(
                Forms\Components\ToggleButtons::make('source')
                    ->label('Które kategorie')
                    ->options(['all' => 'Wszystkie aktywne', 'picked' => 'Wybrane'])
                    ->default('all')
                    ->required()
                    ->inline()
                    ->live(),
                'all',
            ),

            Forms\Components\Select::make('category_ids')
                ->label('Kategorie')
                ->multiple()
                ->searchable()
                // The tenant's categories only; inactive ones are listed (and marked), so that a category
                // switched off later does not make the page unsaveable.
                ->options(fn (): array => app(GridCategoryOptions::class)->all())
                ->placeholder('Wybierz kategorie')
                ->helperText("Najwyżej {$max}. Kolejność na stronie = kolejność wybierania.")
                // Not required: deleting the last picked category must not block saving the page.
                ->maxItems($max)
                ->live()
                ->visible(fn (Get $get): bool => $get('source') === 'picked')
                // A deleted category would fail the options rule and block saving the whole page.
                ->afterStateHydrated(function (Forms\Components\Select $component, mixed $state): void {
                    $existing = app(GridCategoryOptions::class)->all();

                    $component->state(array_values(array_filter(
                        is_array($state) ? $state : [],
                        fn (mixed $id): bool => is_numeric($id) && isset($existing[(int) $id]),
                    )));
                }),
        ];
    }
}
