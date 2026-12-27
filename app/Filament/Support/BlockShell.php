<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\ProductCardStyle;
use Filament\Forms;
use Filament\Forms\Components\Builder\Block;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;

/** The frame of a section block: tabs, heading, background. A block only states what is its own. */
final class BlockShell
{
    /**
     * @param  array<int, \Filament\Schemas\Components\Component>  $content  fields of "Treść", under the heading
     */
    public static function make(string $type, string $label, string $icon, string $directory, array $content, ?string $heading = null): Block
    {
        return Block::make($type)
            ->label($label)
            ->icon($icon)
            ->schema([
                Tabs::make('block_settings')
                    ->tabs([
                        Tabs\Tab::make('Treść')
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Forms\Components\TextInput::make('heading')
                                    ->label('Nagłówek')
                                    ->default($heading)
                                    ->maxLength(100),

                                Forms\Components\Textarea::make('subheading')
                                    ->label('Podtytuł')
                                    ->maxLength(200)
                                    ->rows(2),

                                ...$content,
                            ]),

                        Tabs\Tab::make('Wygląd')
                            ->icon('heroicon-o-paint-brush')
                            ->schema([
                                Section::make('Tło sekcji')
                                    ->schema(BlockStyling::backgroundSchema($directory.'/backgrounds'))
                                    ->collapsible(),
                                Section::make('Układ')
                                    ->schema(BlockStyling::layoutSchema())
                                    ->collapsible(),
                            ]),

                        Tabs\Tab::make('Zaawansowane')
                            ->icon('heroicon-o-cog-6-tooth')
                            ->schema(BlockStyling::advancedSchema()),
                    ])
                    ->columnSpanFull()
                    ->persistTab(),
            ]);
    }

    /** @param  array<int, \Filament\Schemas\Components\Component>  $fields */
    public static function more(array $fields): Section
    {
        return Section::make('Więcej opcji')
            ->compact()
            ->collapsible()
            ->collapsed()
            ->schema($fields);
    }

    /** @return array{0: Forms\Components\Select, 1: Forms\Components\Select} style and colour theme of the tiles */
    public static function cardStyleFields(): array
    {
        return [
            Forms\Components\Select::make('product_card_style')
                ->label('Styl kafelków')
                ->options(['inherit' => 'Jak na całej stronie'] + ProductCardStyle::options())
                ->default('inherit')
                ->selectablePlaceholder(false)
                ->helperText('Styl dla całej strony ustawisz w Ustawieniach systemu, w zakładce „Wygląd”.'),

            Forms\Components\Select::make('service_card_variant')
                ->label('Kolorystyka kafelków')
                ->options([
                    'auto' => 'Automatyczna (z tła sekcji)',
                    'default' => 'Jasna',
                    'dark' => 'Ciemna',
                ])
                ->default('auto')
                ->selectablePlaceholder(false)
                ->helperText('Automatyczna dobiera jasne albo ciemne kafelki do tła sekcji. W stylu Budowlanym panel kafelka jest zawsze ciemny.'),
        ];
    }

    /**
     * For a choice field: a stored value that is missing or not among the options becomes the default.
     * Left as it is, it would fail the options rule and block saving the whole page.
     */
    public static function fallBackTo(Forms\Components\Select|Forms\Components\ToggleButtons $field, string|int $default): Forms\Components\Field
    {
        return $field->afterStateHydrated(function (Forms\Components\Field $component, mixed $state) use ($default): void {
            /** @var Forms\Components\Select|Forms\Components\ToggleButtons $component */
            $known = (is_string($state) || is_int($state)) && array_key_exists($state, $component->getOptions());

            $component->state($known ? $state : $default);
        });
    }
}
