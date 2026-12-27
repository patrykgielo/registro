<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\CategoryTileLayout;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\Storefront\ProductTabsBlock;
use Filament\Forms;
use Filament\Forms\Components\Builder\Block;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The blocks built from the rental categories. What they save is read by CategoryTilesBlock and
 * ProductTabsBlock: the keys never change.
 */
final class CategoryBlocks
{
    /** @return array<int, Block> */
    public static function make(string $directory): array
    {
        return [self::tiles($directory), self::tabs($directory)];
    }

    private static function tiles(string $directory): Block
    {
        [$style, $theme] = BlockShell::cardStyleFields();

        return BlockShell::make('category_tiles', 'Kategorie', 'heroicon-o-squares-plus', $directory, [
            VisualChoice::make('layout', 'Wygląd kafli', [
                CategoryTileLayout::Photo->value => [CategoryTileLayout::Photo->label(), 'tiles-photo'],
                CategoryTileLayout::Overlay->value => [CategoryTileLayout::Overlay->label(), 'tiles-overlay'],
                CategoryTileLayout::Icon->value => [CategoryTileLayout::Icon->label(), 'tiles-icon'],
            ], CategoryTileLayout::Photo->value)->live(),

            ...CategoryPickFields::make(ServiceGridCriteria::MAX_CATEGORY_IDS),

            Html::make(fn (Get $get) => app(CategoryBlockDiagnostics::class)->tiles([
                'source' => $get('source'),
                'category_ids' => $get('category_ids'),
                'layout' => $get('layout'),
            ])),

            BlockShell::fallBackTo(
                Forms\Components\Select::make('columns')
                    ->label('Kolumny na komputerze')
                    ->options([2 => '2', 3 => '3', 4 => '4'])
                    ->default(4)
                    ->selectablePlaceholder(false)
                    ->helperText('Na telefonie dwa kafle w rzędzie.'),
                4,
            ),

            BlockShell::more([
                Forms\Components\Toggle::make('show_count')->label('Pokaż liczbę produktów')->default(true),
                Forms\Components\Toggle::make('show_price')->label('Pokaż cenę „od”')->default(true),
                Forms\Components\Toggle::make('show_catalogue_link')->label('Pokaż link do całej wypożyczalni')->default(true),
                BlockShell::fallBackTo($style, 'inherit'),
                BlockShell::fallBackTo($theme, 'auto'),
            ]),
        ], heading: 'Kategorie');
    }

    private static function tabs(string $directory): Block
    {
        [$style, $theme] = BlockShell::cardStyleFields();

        return BlockShell::make('product_tabs', 'Produkty w zakładkach', 'heroicon-o-rectangle-group', $directory, [
            ...CategoryPickFields::make(ProductTabsBlock::MAX_TABS),

            Html::make(fn (Get $get) => app(CategoryBlockDiagnostics::class)->tabs([
                'source' => $get('source'),
                'category_ids' => $get('category_ids'),
            ])),

            BlockShell::fallBackTo(
                Forms\Components\Select::make('per_tab')
                    ->label('Produktów w zakładce')
                    ->options(array_combine(ProductTabsBlock::PER_TAB, ProductTabsBlock::PER_TAB))
                    ->default(ProductTabsBlock::PER_TAB[0])
                    ->selectablePlaceholder(false),
                ProductTabsBlock::PER_TAB[0],
            ),

            BlockShell::fallBackTo(
                Forms\Components\Select::make('sort')
                    ->label('Kolejność produktów')
                    ->options([
                        ServiceGridCriteria::SORT_MANUAL => 'Twoja kolejność',
                        ServiceGridCriteria::SORT_POPULAR => 'Najczęściej wynajmowane',
                        ServiceGridCriteria::SORT_PRICE_ASC => 'Cena rosnąco',
                        ServiceGridCriteria::SORT_PRICE_DESC => 'Cena malejąco',
                        ServiceGridCriteria::SORT_NEWEST => 'Najnowsze',
                    ])
                    ->default(ServiceGridCriteria::SORT_MANUAL)
                    ->selectablePlaceholder(false),
                ServiceGridCriteria::SORT_MANUAL,
            ),

            BlockShell::more([
                BlockShell::fallBackTo($style, 'inherit'),
                BlockShell::fallBackTo($theme, 'auto'),
            ]),
        ]);
    }
}
