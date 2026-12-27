<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\ProductCardStyle;
use App\Filament\Forms\Components\LinkPicker;
use App\Rules\SafeLinkTarget;
use App\Support\ContentGrid\ContentGridDiagnostics;
use App\Support\ContentGrid\GridCategoryOptions;
use App\Support\ContentGrid\GridDiagnosis;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGridResolver;
use App\Support\TenantFeature;
use Closure;
use Filament\Actions;
use Filament\Forms;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use WeakMap;

/**
 * Centralized builder blocks for CMS content types.
 *
 * Provides reusable Filament Builder blocks for Pages, Posts, Promotions, Portfolio, and Services.
 * Blocks are organized into basic (text, media) and advanced (hero, grids, features).
 */
class BuilderBlocks
{
    /** @var WeakMap<GridDiagnosis, array{summary: string, fields: array<string, string>}>|null rendered parts of a diagnosis (dies with it) */
    private static ?WeakMap $renderedDiagnoses = null;

    /** Makes the section names of every rendered diagnosis unique (see renderedDiagnosis()). */
    private static int $renderCounter = 0;

    /**
     * Basic content blocks: text, images, galleries, videos, quotes, CTA, columns.
     *
     * @param  string  $directory  Storage directory for uploaded files (e.g., 'pages', 'posts')
     * @return array<Forms\Components\Builder\Block>
     */
    public static function basicBlocks(string $directory = 'pages'): array
    {
        return [
            Forms\Components\Builder\Block::make('text_block')
                ->label('Tekst')
                ->icon('heroicon-o-document-text')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\RichEditor::make('content')
                                        ->label('Treść')
                                        ->required()
                                        ->toolbarButtons([
                                            'bold', 'italic', 'link', 'bulletList',
                                            'orderedList', 'h2', 'h3', 'blockquote',
                                        ])
                                        ->extraInputAttributes(['style' => 'min-height: 20rem;']),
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
                ]),

            Forms\Components\Builder\Block::make('image')
                ->label('Zdjęcie')
                ->icon('heroicon-o-photo')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\FileUpload::make('image')
                                        ->label('Zdjęcie')
                                        ->image()
                                        ->required()
                                        ->directory($directory.'/images')
                                        ->afterStateUpdated(BlockStyling::keepNewestFile(...))
                                        ->maxSize(6144),

                                    Forms\Components\TextInput::make('alt')
                                        ->label('Opis zdjęcia (dla niewidomych i wyszukiwarek)')
                                        ->maxLength(255),

                                    Forms\Components\TextInput::make('caption')
                                        ->label('Podpis')
                                        ->maxLength(255),

                                    Forms\Components\Select::make('size')
                                        ->label('Rozmiar')
                                        ->options([
                                            'small' => 'Mały',
                                            'medium' => 'Średni',
                                            'large' => 'Duży',
                                            'full' => 'Pełna szerokość',
                                        ])
                                        ->default('large'),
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
                ]),

            Forms\Components\Builder\Block::make('gallery')
                ->label('Galeria')
                ->icon('heroicon-o-photo')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\FileUpload::make('images')
                                        ->label('Zdjęcia')
                                        ->image()
                                        ->multiple()
                                        ->required()
                                        ->directory($directory.'/galleries')
                                        ->maxSize(6144)
                                        ->maxFiles(20)
                                        ->reorderable(),

                                    Forms\Components\Select::make('columns')
                                        ->label('Liczba kolumn')
                                        ->options([
                                            '2' => '2 kolumny',
                                            '3' => '3 kolumny',
                                            '4' => '4 kolumny',
                                        ])
                                        ->default('3')
                                        ->helperText('Na telefonie zawsze 1 kolumna, na tablecie 2.'),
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
                ]),

            Forms\Components\Builder\Block::make('video')
                ->label('Wideo')
                ->icon('heroicon-o-film')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\TextInput::make('url')
                                        ->label('URL YouTube lub Vimeo')
                                        ->url()
                                        ->required()
                                        ->helperText('np. https://www.youtube.com/watch?v=...'),

                                    Forms\Components\TextInput::make('caption')
                                        ->label('Podpis')
                                        ->maxLength(255),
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
                ]),

            Forms\Components\Builder\Block::make('quote')
                ->label('Cytat')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\Textarea::make('quote')
                                        ->label('Cytat')
                                        ->required()
                                        ->rows(3)
                                        ->maxLength(500),

                                    Forms\Components\TextInput::make('author')
                                        ->label('Autor')
                                        ->maxLength(255),

                                    Forms\Components\TextInput::make('author_title')
                                        ->label('Tytuł autora')
                                        ->maxLength(255)
                                        ->helperText('np. CEO, Dyrektor'),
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
                ]),

            Forms\Components\Builder\Block::make('cta')
                ->label('Ramka z przyciskiem')
                ->icon('heroicon-o-cursor-arrow-ripple')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\TextInput::make('heading')
                                        ->label('Nagłówek')
                                        ->required()
                                        ->maxLength(255),

                                    Forms\Components\Textarea::make('description')
                                        ->label('Opis')
                                        ->rows(3)
                                        ->maxLength(500),

                                    Forms\Components\TextInput::make('button_text')
                                        ->label('Tekst przycisku')
                                        ->default('Dowiedz się więcej')
                                        ->maxLength(100),

                                    LinkPicker::make('button_url', 'Dokąd prowadzi przycisk'),

                                    Forms\Components\Select::make('style')
                                        ->label('Styl')
                                        ->options([
                                            'primary' => 'Główny (kolor marki)',
                                            'secondary' => 'Dodatkowy (szary)',
                                            'accent' => 'Wyróżniający (zielony)',
                                        ])
                                        ->default('primary'),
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
                ]),

            Forms\Components\Builder\Block::make('two_columns')
                ->label('Dwie kolumny')
                ->icon('heroicon-o-view-columns')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\RichEditor::make('left_column')
                                        ->label('Lewa kolumna')
                                        ->required()
                                        ->toolbarButtons([
                                            'bold', 'italic', 'link', 'bulletList',
                                            'orderedList', 'h3', 'blockquote',
                                        ]),

                                    Forms\Components\RichEditor::make('right_column')
                                        ->label('Prawa kolumna')
                                        ->required()
                                        ->toolbarButtons([
                                            'bold', 'italic', 'link', 'bulletList',
                                            'orderedList', 'h3', 'blockquote',
                                        ]),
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
                ]),

            Forms\Components\Builder\Block::make('three_columns')
                ->label('Trzy kolumny')
                ->icon('heroicon-o-squares-2x2')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\RichEditor::make('column_1')
                                        ->label('Kolumna 1')
                                        ->required()
                                        ->toolbarButtons([
                                            'bold', 'italic', 'link', 'bulletList',
                                        ]),

                                    Forms\Components\RichEditor::make('column_2')
                                        ->label('Kolumna 2')
                                        ->required()
                                        ->toolbarButtons([
                                            'bold', 'italic', 'link', 'bulletList',
                                        ]),

                                    Forms\Components\RichEditor::make('column_3')
                                        ->label('Kolumna 3')
                                        ->required()
                                        ->toolbarButtons([
                                            'bold', 'italic', 'link', 'bulletList',
                                        ]),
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
                ]),
        ];
    }

    /**
     * Advanced content blocks: hero, content grids, feature lists, CTA banners.
     *
     * @param  string  $directory  Storage directory for uploaded files (e.g., 'pages', 'posts')
     * @return array<Forms\Components\Builder\Block>
     */
    public static function advancedBlocks(string $directory = 'pages'): array
    {
        return [
            Forms\Components\Builder\Block::make('hero')
                ->label('Baner główny')
                ->icon('heroicon-o-photo')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\Select::make('background_type')
                                        ->label('Typ tła')
                                        ->options([
                                            'gradient' => 'Gradient',
                                            'solid' => 'Kolor',
                                            'image' => 'Obraz',
                                        ])
                                        ->default('gradient')
                                        ->required()
                                        ->live()
                                        ->afterStateUpdated(function ($state, callable $set) {
                                            if ($state !== 'image') {
                                                $set('background_image', null);
                                            }
                                            if ($state !== 'solid') {
                                                $set('background_color', null);
                                            }
                                        }),

                                    Forms\Components\FileUpload::make('background_image')
                                        ->label('Obraz tła')
                                        ->image()
                                        ->directory($directory.'/hero')
                                        ->afterStateUpdated(BlockStyling::keepNewestFile(...))
                                        ->maxSize(6144)
                                        ->visible(fn ($get) => $get('background_type') === 'image'),

                                    Forms\Components\ColorPicker::make('background_color')
                                        ->label('Kolor tła')
                                        ->visible(fn ($get) => $get('background_type') === 'solid'),

                                    Forms\Components\TextInput::make('title')
                                        ->label('Tytuł')
                                        ->required()
                                        ->maxLength(100),

                                    Forms\Components\Textarea::make('subtitle')
                                        ->label('Podtytuł')
                                        ->maxLength(200)
                                        ->rows(2),

                                    Forms\Components\Repeater::make('cta_buttons')
                                        ->label('Przyciski')
                                        ->schema([
                                            Forms\Components\TextInput::make('text')
                                                ->label('Tekst')
                                                ->required()
                                                ->maxLength(50),

                                            LinkPicker::make('url', 'Dokąd prowadzi przycisk', required: true),

                                            Forms\Components\Select::make('style')
                                                ->label('Styl')
                                                ->options([
                                                    'primary' => 'Główny (pełny)',
                                                    'secondary' => 'Dodatkowy (sam napis)',
                                                    'accent' => 'Wyróżniający (kolorowy)',
                                                ])
                                                ->default('primary')
                                                ->required(),
                                        ])
                                        ->defaultItems(1)
                                        ->maxItems(3),

                                    Forms\Components\Slider::make('overlay_opacity')
                                        ->label('Przezroczystość nakładki')
                                        ->default(50)
                                        ->minValue(0)
                                        ->maxValue(100)
                                        ->step(10),
                                ]),

                            Tabs\Tab::make('Wygląd')
                                ->icon('heroicon-o-paint-brush')
                                ->schema([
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
                ]),

            Forms\Components\Builder\Block::make('content_grid')
                ->label('Siatka treści')
                ->icon('heroicon-o-squares-2x2')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\Select::make('content_type')
                                        ->label('Typ treści')
                                        ->options(fn () => ContentGridResolver::availableContentTypes(TenantFeature::currentTenant()))
                                        ->required()
                                        ->live()
                                        ->afterStateUpdated(function ($set) {
                                            $set('content_items', []);
                                            $set('mode', 'manual');
                                        }),

                                    // Only products can be picked automatically. A block saved before this
                                    // field existed has NO `mode` key: afterStateHydrated turns that into
                                    // 'manual', otherwise every existing page would stop saving.
                                    Forms\Components\Select::make('mode')
                                        ->label('Sposób wyboru')
                                        ->options([
                                            'manual' => 'Ręcznie — wybieram produkty',
                                            'query' => 'Automatycznie — według kryteriów',
                                        ])
                                        ->default('manual')
                                        ->selectablePlaceholder(false)
                                        ->live()
                                        ->afterStateHydrated(function (Forms\Components\Select $component, mixed $state, Get $get, Set $set): void {
                                            $mode = in_array($state, ['manual', 'query'], true) ? $state : 'manual';
                                            $component->state($mode);

                                            if ($mode === 'query') {
                                                self::fillGridQueryDefaults($get, $set);
                                            }
                                        })
                                        // Switching an existing manual block to automatic: its `query` group has
                                        // never been filled, and `->default()` only applies to NEW blocks - an
                                        // empty required "Liczba produktów" would block the save.
                                        ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                                            if ($state === 'query') {
                                                self::fillGridQueryDefaults($get, $set);
                                            }
                                        })
                                        ->helperText('Automatycznie: lista sama się aktualizuje (nowe produkty, promocje, najczęściej zamawiane).')
                                        ->visible(fn ($get) => $get('content_type') === 'services'),

                                    Forms\Components\Select::make('content_items')
                                        ->label('Wybierz elementy')
                                        ->options(fn ($get) => ContentGridResolver::optionsForType($get('content_type')))
                                        ->multiple()
                                        ->searchable()
                                        ->visible(fn ($get) => self::gridIsManual($get))
                                        ->required(fn ($get) => self::gridIsManual($get)),

                                    // The summary and the criteria share ONE wrapper: the summary is sticky, and a
                                    // sticky box can only travel inside a parent that is taller than itself (the
                                    // wrapper's `.fi-sc` is switched to a flex column in admin.css, because a grid item
                                    // is confined to its own grid area). Same state path as before: no `statePath` here.
                                    Group::make([
                                        self::contentGridDiagnosis(),

                                        Group::make(self::contentGridQuerySchema())
                                            ->statePath('query')
                                            ->columnSpanFull(),
                                    ])
                                        ->extraAttributes(['class' => 'fi-content-grid-auto'])
                                        ->columnSpanFull()
                                        ->visible(fn ($get) => self::gridIsAutomatic($get)),

                                    Forms\Components\Select::make('product_card_style')
                                        ->label('Styl kafelków')
                                        ->options(['inherit' => 'Jak na całej stronie'] + ProductCardStyle::options())
                                        ->default('inherit')
                                        ->selectablePlaceholder(false)
                                        ->helperText('Styl dla całej strony ustawisz w Ustawieniach systemu, w zakładce „Wygląd”.')
                                        ->visible(fn ($get) => $get('content_type') === 'services'),

                                    Forms\Components\Select::make('service_card_variant')
                                        ->label('Kolorystyka kafelków')
                                        ->options([
                                            'auto' => 'Automatyczna (z tła sekcji)',
                                            'default' => 'Jasna',
                                            'dark' => 'Ciemna',
                                        ])
                                        ->default('auto')
                                        ->selectablePlaceholder(false)
                                        ->helperText('Automatyczna dobiera jasne albo ciemne kafelki do tła sekcji. W stylu Budowlanym panel kafelka jest zawsze ciemny.')
                                        ->visible(fn ($get) => $get('content_type') === 'services'),

                                    Forms\Components\Select::make('columns')
                                        ->label('Kolumny')
                                        ->options([
                                            '2' => '2',
                                            '3' => '3',
                                            '4' => '4',
                                        ])
                                        ->default('3')
                                        ->helperText('Na węższych ekranach kolumn jest mniej. Na telefonie 1, a kafelki produktów w stylu Katalogowym 2.')
                                        ->required(),

                                    Forms\Components\TextInput::make('heading')
                                        ->label('Nagłówek')
                                        ->maxLength(100),

                                    Forms\Components\Textarea::make('subheading')
                                        ->label('Podtytuł')
                                        ->maxLength(200)
                                        ->rows(2),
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
                ]),

            Forms\Components\Builder\Block::make('feature_list')
                ->label('Atuty firmy')
                ->icon('heroicon-o-star')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\Repeater::make('features')
                                        ->label('Funkcje')
                                        ->schema([
                                            Forms\Components\Select::make('icon')
                                                ->label('Ikona Heroicon')
                                                ->options(fn () => self::getHeroiconOptions())
                                                ->getSearchResultsUsing(function (string $search): array {
                                                    $allOptions = self::getHeroiconOptions();
                                                    $search = strtolower($search);

                                                    return collect($allOptions)
                                                        ->filter(fn ($label, $value) => str_contains(strtolower($value), $search)
                                                                || str_contains(strtolower($label), $search)
                                                        )
                                                        ->take(50)
                                                        ->toArray();
                                                })
                                                ->searchable()
                                                ->required()
                                                ->default('star')
                                                ->hintAction(
                                                    Actions\Action::make('browseIcons')
                                                        ->label('Przeglądaj ikony')
                                                        ->icon('heroicon-o-arrow-top-right-on-square')
                                                        ->url('https://heroicons.com', shouldOpenInNewTab: true)
                                                )
                                                ->helperText('Wyszukaj po nazwie (np. "clock" lub "shield-check") • Używaj ikon "Outline"'),

                                            Forms\Components\TextInput::make('title')
                                                ->label('Tytuł')
                                                ->required()
                                                ->maxLength(100),

                                            Forms\Components\Textarea::make('description')
                                                ->label('Opis')
                                                ->required()
                                                ->maxLength(200)
                                                ->rows(2),
                                        ])
                                        ->defaultItems(3)
                                        ->maxItems(8)
                                        ->collapsible(),

                                    Forms\Components\Select::make('layout')
                                        ->label('Układ')
                                        ->options([
                                            'grid' => 'Siatka',
                                            'split' => 'Podzielony (z obrazem)',
                                        ])
                                        ->default('grid')
                                        ->required()
                                        ->live()
                                        ->afterStateUpdated(function ($state, callable $set) {
                                            if ($state === 'grid') {
                                                $set('image', null);
                                            }
                                        }),

                                    Forms\Components\Select::make('columns')
                                        ->label('Kolumny (tylko siatka)')
                                        ->options([
                                            '2' => '2',
                                            '3' => '3',
                                            '4' => '4',
                                        ])
                                        ->default('3')
                                        ->helperText('Na telefonie zawsze 1 kolumna, na tablecie 2.')
                                        ->visible(fn ($get) => $get('layout') === 'grid'),

                                    Forms\Components\FileUpload::make('image')
                                        ->label('Obraz (tylko podzielony)')
                                        ->image()
                                        ->directory($directory.'/features')
                                        ->afterStateUpdated(BlockStyling::keepNewestFile(...))
                                        ->maxSize(6144)
                                        ->visible(fn ($get) => $get('layout') === 'split'),

                                    Forms\Components\TextInput::make('heading')
                                        ->label('Nagłówek')
                                        ->maxLength(100),

                                    Forms\Components\Textarea::make('subheading')
                                        ->label('Podtytuł')
                                        ->maxLength(200)
                                        ->rows(2),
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
                ]),

            Forms\Components\Builder\Block::make('cta_banner')
                ->label('Baner z przyciskami')
                ->icon('heroicon-o-cursor-arrow-ripple')
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\TextInput::make('heading')
                                        ->label('Nagłówek')
                                        ->required()
                                        ->maxLength(100),

                                    Forms\Components\Textarea::make('subheading')
                                        ->label('Podtytuł')
                                        ->maxLength(200)
                                        ->rows(2),

                                    Forms\Components\Repeater::make('cta_buttons')
                                        ->label('Przyciski')
                                        ->schema([
                                            Forms\Components\TextInput::make('text')
                                                ->label('Tekst')
                                                ->required()
                                                ->maxLength(50),

                                            LinkPicker::make('url', 'Dokąd prowadzi przycisk', required: true),

                                            Forms\Components\Select::make('style')
                                                ->label('Styl')
                                                ->options([
                                                    'primary' => 'Główny (pełny)',
                                                    'secondary' => 'Dodatkowy (z obwódką)',
                                                ])
                                                ->default('primary')
                                                ->required(),
                                        ])
                                        ->defaultItems(1)
                                        ->maxItems(2),
                                ]),

                            Tabs\Tab::make('Wygląd')
                                ->icon('heroicon-o-paint-brush')
                                ->schema([
                                    Section::make('Tło sekcji')
                                        ->description('Tło całej sekcji (zewnętrzne)')
                                        ->schema(BlockStyling::backgroundSchema($directory.'/backgrounds'))
                                        ->collapsible(),
                                    Section::make('Tło ramki z przyciskami')
                                        ->description('Tło wewnętrznego kontenera z zaokrągleniami')
                                        ->schema(BlockStyling::ctaContainerSchema())
                                        ->collapsible(),
                                    Section::make('Efekty')
                                        ->schema([
                                            Forms\Components\Toggle::make('background_orbs')
                                                ->label('Animowane tło')
                                                ->default(true)
                                                ->helperText('Dekoracyjne animowane kule. Zalecane dla jednolitego koloru lub gradientu.')
                                                ->visible(fn ($get) => in_array($get('background_type'), ['solid', 'gradient', null, 'none', ''])),
                                        ])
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
                ]),

            Forms\Components\Builder\Block::make('custom_html')
                ->label('Własny HTML')
                ->icon('heroicon-o-code-bracket')
                ->visible(fn () => auth()->user()?->hasRole('super-admin') ?? false)
                ->schema([
                    Tabs::make('block_settings')
                        ->tabs([
                            Tabs\Tab::make('Treść')
                                ->icon('heroicon-o-document-text')
                                ->schema([
                                    Forms\Components\Textarea::make('html')
                                        ->label('Kod HTML')
                                        ->required()
                                        ->rows(10)
                                        ->helperText('⚠️ Używaj ostrożnie. Tylko zaufany kod HTML.'),

                                    Forms\Components\Toggle::make('container_wrapper')
                                        ->label('Opakowanie kontenera')
                                        ->default(true)
                                        ->helperText('Dodaje kontener max-width wokół HTML'),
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
                ]),
        ];
    }

    /**
     * All blocks: basic + advanced.
     *
     * @param  string  $directory  Storage directory for uploaded files (e.g., 'pages', 'posts')
     * @return array<Forms\Components\Builder\Block>
     */
    public static function allBlocks(string $directory = 'pages'): array
    {
        return array_merge(
            self::basicBlocks($directory),
            self::advancedBlocks($directory)
        );
    }

    /**
     * Manual picks are used for every type except a `services` block switched to "Automatycznie".
     * A missing `mode` means manual (blocks saved before the automatic mode existed).
     */
    private static function gridIsManual(Get $get): bool
    {
        return ! self::gridIsAutomatic($get);
    }

    private static function gridIsAutomatic(Get $get): bool
    {
        return $get('content_type') === 'services' && $get('mode') === 'query';
    }

    /**
     * Options for the automatic block's category filter: ALL of the tenant's categories, inactive ones
     * marked. Filament rejects a stored value that is not among the options, so an inactive category
     * picked earlier must stay selectable or the whole page becomes unsaveable.
     *
     * @return array<int, string>
     */
    private static function gridCategoryOptions(): array
    {
        // Memoised per request: Filament evaluates options() and the hydration hook for every block.
        return app(GridCategoryOptions::class)->all();
    }

    /**
     * A complete `query` group of an automatic product grid. The section library's cards start from it too.
     *
     * @return array<string, mixed>
     */
    public static function gridQueryDefaults(): array
    {
        return [
            'category_ids' => [],
            'price_min' => null,
            'price_max' => null,
            'only_new' => false,
            'new_days' => ServiceGridCriteria::DEFAULT_NEW_DAYS,
            'only_promo' => false,
            'only_featured' => false,
            'only_in_stock' => false,
            'sort' => ServiceGridCriteria::SORT_MANUAL,
            'limit' => ServiceGridCriteria::DEFAULT_LIMIT,
            'see_all_url' => null,
            'see_all_label' => null,
        ];
    }

    /**
     * Fill the keys of the `query` group that are missing (or blank where a blank is not a valid
     * value), leaving everything the admin already chose untouched.
     */
    private static function fillGridQueryDefaults(Get $get, Set $set): void
    {
        $current = $get('query');
        $current = is_array($current) && ! array_is_list($current) ? $current : [];

        // Blank is "not set" only for the fields that cannot be blank.
        foreach (['new_days', 'sort', 'limit'] as $required) {
            if (($current[$required] ?? null) === null || $current[$required] === '') {
                unset($current[$required]);
            }
        }

        $set('query', $current + self::gridQueryDefaults());
    }

    /**
     * Fields of the `query` group of an automatic "Siatka treści" block. The JSON of the block becomes
     * `{"mode":"query","query":{...}}`; the criteria are interpreted by ServiceGridCriteria, which
     * treats the stored array as untrusted.
     *
     * @return array<int, \Filament\Schemas\Components\Component>
     */
    private static function contentGridQuerySchema(): array
    {
        return [
            // Editor-only: how many stored category ids were dropped on load. Held in form state for the
            // diagnostics below, never written to the saved block (dehydrated(false)).
            Forms\Components\Hidden::make('categories_pruned')->dehydrated(false),

            Section::make('Co pokazać')
                ->description('Z jakiej części oferty ma pochodzić lista.')
                ->icon('heroicon-o-magnifying-glass')
                ->compact()
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    // Categories exist only for rentals. On load, ids of categories deleted since the block was
                    // saved are dropped (they would fail the options check and block saving the whole page);
                    // how many were dropped is shown in the diagnostics below.
                    Forms\Components\Select::make('category_ids')
                        ->label('Kategorie')
                        ->multiple()
                        ->searchable()
                        ->options(fn () => self::gridCategoryOptions())
                        ->placeholder('Wszystkie kategorie')
                        ->helperText(self::gridFieldHelper(GridDiagnosis::FIELD_CATEGORY_IDS, 'Puste = wszystkie kategorie. Przy kilku wybranych produkt pasuje, gdy należy do którejkolwiek z nich.'))
                        ->columnSpanFull()
                        ->live()
                        ->visible(fn () => TenantFeature::currentTenant()?->supportsRentals() ?? false)
                        ->afterStateHydrated(function (Forms\Components\Select $component, mixed $state, $set): void {
                            $stored = is_array($state) ? array_values($state) : [];

                            if ($stored === []) {
                                if (! is_array($state)) {
                                    $component->state([]);
                                }

                                return;
                            }

                            $existing = array_keys(self::gridCategoryOptions());
                            $kept = array_values(array_filter($stored, fn ($id) => in_array((int) $id, $existing, true)));

                            if (count($kept) !== count($stored)) {
                                $component->state($kept);
                                $set('categories_pruned', count($stored) - count($kept));
                            } elseif (! is_array($state)) {
                                $component->state([]);
                            }
                        }),

                    Forms\Components\TextInput::make('price_min')
                        ->label('Cena od (zł)')
                        ->helperText(self::gridFieldHelper(GridDiagnosis::FIELD_PRICE, 'Wypożyczenia: cena za dobę. Puste = bez dolnej granicy.'))
                        ->numeric()
                        ->minValue(0)
                        ->live(onBlur: true)
                        ->rules([fn (Get $get) => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            $max = $get('price_max');
                            if (is_numeric($value) && is_numeric($max) && (float) $value > (float) $max) {
                                $fail('Cena „od" nie może być większa niż „do".');
                            }
                        }]),

                    Forms\Components\TextInput::make('price_max')
                        ->label('Cena do (zł)')
                        ->helperText('Puste = bez górnej granicy. Produkty bez ceny lub „na zapytanie" są wtedy pomijane.')
                        ->numeric()
                        ->minValue(0)
                        ->live(onBlur: true)
                        // The same check on this field, so the error shows on - and disappears from - BOTH.
                        ->rules([fn (Get $get) => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            $min = $get('price_min');
                            if (is_numeric($value) && is_numeric($min) && (float) $min > (float) $value) {
                                $fail('Cena „do" nie może być mniejsza niż „od".');
                            }
                        }]),
                ]),

            Section::make('Zawęź')
                ->description('Każdy włączony przełącznik zmniejsza listę — zostają tylko produkty spełniające wszystkie warunki naraz.')
                ->icon('heroicon-o-funnel')
                ->compact()
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    Group::make([
                        Forms\Components\Toggle::make('only_new')
                            ->label('Tylko nowe')
                            ->helperText(self::gridFieldHelper(GridDiagnosis::FIELD_ONLY_NEW, 'Liczy się data publikacji produktu (a gdy jej brak - data dodania).'))
                            ->live(),

                        Forms\Components\TextInput::make('new_days')
                            ->label('Nowe = dodane w ostatnich … dniach')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(ServiceGridCriteria::MAX_NEW_DAYS)
                            ->default(ServiceGridCriteria::DEFAULT_NEW_DAYS)
                            ->live(onBlur: true)
                            ->visible(fn (Get $get) => (bool) $get('only_new')),
                    ]),

                    Forms\Components\Toggle::make('only_promo')
                        ->label('Tylko w promocji')
                        ->helperText(self::gridFieldHelper(GridDiagnosis::FIELD_ONLY_PROMO, 'Produkty przypisane do aktywnej, ważnej promocji (Promocje → Produkty objęte promocją).'))
                        ->live(),

                    Forms\Components\Toggle::make('only_featured')
                        ->label('Tylko polecane')
                        ->helperText(self::gridFieldHelper(GridDiagnosis::FIELD_ONLY_FEATURED, 'Produkty z zaznaczonym „Polecane" w formularzu produktu.'))
                        ->live(),

                    Forms\Components\Toggle::make('only_in_stock')
                        ->label('Tylko produkty z ilością na stanie')
                        ->helperText(self::gridFieldHelper(GridDiagnosis::FIELD_ONLY_IN_STOCK, 'Nie uwzględnia rezerwacji na wybrane daty.'))
                        ->live(),
                ]),

            Section::make('Kolejność i liczba')
                ->description('Jak ułożyć produkty, ile ich pokazać i dokąd prowadzi link pod listą.')
                ->icon('heroicon-o-bars-arrow-down')
                ->compact()
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    Forms\Components\Select::make('sort')
                        ->label('Kolejność')
                        ->options([
                            ServiceGridCriteria::SORT_MANUAL => 'Ręczna kolejność produktów',
                            ServiceGridCriteria::SORT_NEWEST => 'Najnowsze',
                            ServiceGridCriteria::SORT_PRICE_ASC => 'Cena rosnąco',
                            ServiceGridCriteria::SORT_PRICE_DESC => 'Cena malejąco',
                            ServiceGridCriteria::SORT_POPULAR => 'Najczęściej zamawiane (ostatnie 90 dni)',
                        ])
                        ->default(ServiceGridCriteria::SORT_MANUAL)
                        ->selectablePlaceholder(false)
                        ->helperText(self::gridFieldHelper(GridDiagnosis::FIELD_SORT, '„Ręczna kolejność" = taka, jak na liście produktów.'))
                        ->live(),

                    Forms\Components\TextInput::make('limit')
                        ->label('Liczba produktów')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(ServiceGridCriteria::MAX_QUERY_ITEMS)
                        ->default(ServiceGridCriteria::DEFAULT_LIMIT)
                        ->required()
                        ->helperText('Od 1 do '.ServiceGridCriteria::MAX_QUERY_ITEMS.' — tyle kart pokaże strona.')
                        ->live(onBlur: true),

                    LinkPicker::make(
                        'see_all_url',
                        'Dokąd prowadzi link „Zobacz wszystkie"',
                        helperText: 'Pokazywany pod listą. Nie ma na liście? Wpisz adres i wybierz „Użyj własnego adresu”, np. /wypozyczalnia.',
                        live: true,
                        consequence: 'link jest teraz ukryty na stronie',
                        belowContent: self::gridFieldBelowHint(GridDiagnosis::FIELD_SEE_ALL_URL),
                    )
                        ->columnSpanFull(),

                    Forms\Components\TextInput::make('see_all_label')
                        ->label('Podpis linku')
                        ->placeholder('Zobacz wszystkie')
                        ->helperText('Puste = „Zobacz wszystkie".')
                        ->columnSpanFull()
                        ->maxLength(ServiceGridCriteria::MAX_LABEL_LENGTH),
                ]),
        ];
    }

    /**
     * The summary of an automatic block, directly under "Sposób wyboru" (offer phase 1, 1.11): how many
     * products match, where the list shrinks, what is missing in the shop as a whole. The hints about ONE
     * criteria field are not here - they sit under that field ({@see gridFieldHelper()}). It informs, it
     * never blocks a save - and it must never break the editor, so any failure renders nothing.
     */
    private static function contentGridDiagnosis(): Html
    {
        return Html::make(function (Get $get) {
            // First and cheapest check: a manual / non-product block costs nothing here.
            if (! self::gridIsAutomatic($get)) {
                return '';
            }

            $diagnosis = app(ContentGridDiagnostics::class)->forEditor($get('query'));

            return $diagnosis === null
                ? ''
                : new HtmlString(self::renderedDiagnosis($diagnosis)['summary']);
        })
            ->visible(fn (Get $get) => self::gridIsAutomatic($get))
            ->columnSpanFull();
    }

    /**
     * The hints of ONE criteria field, rendered, from inside the `query` group (one level below the block's
     * state). Every field and the summary ask {@see ContentGridDiagnostics::forEditor()}, which builds the
     * diagnosis once per request and hands the same object to all of them.
     *
     * @return string|null HTML, or null when this field has no hint
     */
    private static function gridFieldHintsHtml(Get $get, string $field): ?string
    {
        if ($get('../content_type') !== 'services' || $get('../mode') !== 'query') {
            return null;
        }

        $diagnosis = app(ContentGridDiagnostics::class)->forEditor($get('../query'));

        return $diagnosis === null ? null : (self::renderedDiagnosis($diagnosis)['fields'][$field] ?? null);
    }

    /**
     * Every part of a diagnosis in ONE Blade pass (`diagnosis.blade.php` defines them as named sections):
     * the summary and the hints of each field that has one. Filament evaluates a component closure several
     * times per render and every Blade view costs the global view composer, so this is done once per
     * diagnosis - the memoised object of the request, so the cache dies with it.
     *
     * The section names carry a prefix that is unique per call: while the page renders, the view factory is
     * not flushed and a section that already exists KEEPS ITS FIRST content, so a second block on the page
     * would show the first block's numbers. A failure (a view that throws) renders nothing, is logged once
     * and is remembered like a result.
     *
     * @return array{summary: string, fields: array<string, string>}
     */
    private static function renderedDiagnosis(GridDiagnosis $diagnosis): array
    {
        self::$renderedDiagnoses ??= new WeakMap;

        return self::$renderedDiagnoses[$diagnosis] ??= (function () use ($diagnosis): array {
            $prefix = 'cg'.(++self::$renderCounter);

            try {
                $sections = view('filament.content-grid.diagnosis', ['diagnosis' => $diagnosis, 'prefix' => $prefix])->renderSections();
                $fields = [];

                foreach (GridDiagnosis::FIELDS as $field) {
                    if ($diagnosis->hintsFor($field) !== []) {
                        $fields[$field] = (string) ($sections[$prefix.'-hints-'.$field] ?? '');
                    }
                }

                return ['summary' => (string) ($sections[$prefix.'-summary'] ?? ''), 'fields' => $fields];
            } catch (\Throwable $e) {
                Log::warning('Content grid diagnostics view failed', [
                    'organization_id' => TenantFeature::currentTenant()?->id,
                    'exception' => $e::class,
                    'message' => Str::limit($e->getMessage(), 200),
                ]);

                return ['summary' => '', 'fields' => []];
            }
        })();
    }

    /**
     * Helper text of a criteria field with the diagnosis hints of that field right under it. It goes
     * through `helperText()` - Filament's own slot under a field - so the hints stay inside the field's
     * grid cell, are read with the field (`aria-describedby`) and a field without a hint renders its plain
     * sentence exactly as before.
     */
    private static function gridFieldHelper(string $field, string $helperText): Closure
    {
        return function (Get $get) use ($field, $helperText): string|HtmlString {
            $html = self::gridFieldHintsHtml($get, $field);

            return $html === null ? $helperText : new HtmlString(e($helperText).$html);
        };
    }

    /**
     * Same for a field that has no helper text of its own to extend (the link picker): the hints go in the
     * field's `belowContent` slot.
     */
    private static function gridFieldBelowHint(string $field): Closure
    {
        return function (Get $get) use ($field): ?Html {
            $html = self::gridFieldHintsHtml($get, $field);

            return $html === null ? null : Html::make(new HtmlString($html));
        };
    }

    /**
     * A link target field (button URL). NOT `->url()`: that adds an absolute-only
     * rule and switches the input to type="url", so the browser rejects a path
     * like `/wypozyczalnia` before the form is submitted. See App\Support\Cms\LinkTarget.
     * Every new link field in a block must be built with this helper.
     */
    public static function linkField(string $name, string $label): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make($name)
            ->label($label)
            ->type('text')
            ->inputMode('url')
            ->rule(new SafeLinkTarget)
            ->maxLength(2048)
            ->placeholder('/wypozyczalnia lub https://…')
            ->helperText('Adres strony (https://…), ścieżka (/wypozyczalnia), #kotwica, mailto: lub tel: (bez spacji)');
    }

    /**
     * Get available Heroicon outline icons for selection.
     *
     * Dynamically scans blade-heroicons package for o-* (outline) icons.
     * Auto-updates when package is updated.
     *
     * @return array<string, string> Icon name => Human-readable label
     */
    protected static function getHeroiconOptions(): array
    {
        $iconPath = base_path('vendor/blade-ui-kit/blade-heroicons/resources/svg');
        $files = glob($iconPath.'/o-*.svg');

        if (empty($files)) {
            // Fallback to common icons if scan fails
            return [
                'star' => 'Star',
                'sparkles' => 'Sparkles',
                'shield-check' => 'Shield Check',
                'clock' => 'Clock',
                'check-circle' => 'Check Circle',
                'arrow-right' => 'Arrow Right',
            ];
        }

        $icons = [];
        foreach ($files as $file) {
            $name = str_replace('.svg', '', basename($file));
            $name = str_replace('o-', '', $name);

            // Format: "arrow-down" => "Arrow Down"
            $icons[$name] = ucwords(str_replace('-', ' ', $name));
        }

        asort($icons);

        return $icons;
    }
}
