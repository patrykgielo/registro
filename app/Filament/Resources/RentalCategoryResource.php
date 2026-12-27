<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RentalCategoryResource\Pages;
use App\Filament\Support\TenantScopedUniqueRule;
use App\Models\RentalCategory;
use App\Support\Heroicons;
use BackedEnum;
use Closure;
use Filament\Actions;
use Filament\Forms;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use UnitEnum;

class RentalCategoryResource extends BaseResource
{
    protected static ?string $model = RentalCategory::class;

    protected static ?string $module = 'rentals';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    protected static string|UnitEnum|null $navigationGroup = 'rentals';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'Kategoria wypożyczeń';

    protected static ?string $pluralModelLabel = 'Kategorie wypożyczeń';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Podstawowe')
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->label('Nazwa')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (string $state, callable $set) {
                            $set('slug', RentalCategory::storableSlug(Str::slug($state)));
                        }),

                    Forms\Components\TextInput::make('slug')
                        ->label('Slug')
                        ->required()
                        ->maxLength(255)
                        ->unique(
                            ignoreRecord: true,
                            modifyRuleUsing: TenantScopedUniqueRule::forCurrentTenant(),
                        )
                        // `/wypozyczalnia/produkt/{produkt}` is the address of a product with no category.
                        ->rules([
                            fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (is_string($value) && strtolower($value) === RentalCategory::RESERVED_SLUG) {
                                    $fail('Ten adres jest zarezerwowany (jest częścią adresu produktów bez kategorii). Wybierz inny.');
                                }
                            },
                        ])
                        ->helperText('Automatycznie generowany z nazwy'),

                    Forms\Components\Textarea::make('description')
                        ->label('Opis')
                        ->helperText('Krótki opis nad listą produktów na stronie kategorii.')
                        ->rows(3)
                        ->columnSpanFull(),

                    Forms\Components\Select::make('icon')
                        ->label('Ikona')
                        ->options(fn () => self::getHeroiconOptions())
                        ->afterStateHydrated(fn (Forms\Components\Select $component, mixed $state) => $component->state(Heroicons::repair($state, 's')))
                        ->searchable()
                        ->helperText('Pokazywana, gdy kategoria nie ma żadnego zdjęcia albo kafle są w układzie „Ikona”.'),

                    Forms\Components\TextInput::make('sort_order')
                        ->label('Kolejność')
                        ->required()
                        ->numeric()
                        ->default(0)
                        ->helperText('Niższe wartości = wyżej na liście'),

                    Forms\Components\Toggle::make('is_active')
                        ->label('Aktywna')
                        ->default(true),
                ])
                ->columns(2)
                ->columnSpanFull(),

            Section::make('Zdjęcie')
                ->schema([
                    // jpeg, png and webp only: an SVG can carry a script. "contain" keeps a cut-out machine whole.
                    Forms\Components\FileUpload::make('image')
                        ->label('Zdjęcie kategorii')
                        ->disk('public')
                        ->directory('categories')
                        ->visibility('public')
                        ->image()
                        ->imageEditor()
                        ->imageEditorAspectRatios(['4:3'])
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                        ->maxSize(6144)
                        // Checked on the server: decoding a huge picture can exhaust the memory of the request.
                        ->rules(['dimensions:max_width=8000,max_height=8000'])
                        ->validationMessages(['dimensions' => 'Zdjęcie jest za duże: najwyżej 8000 × 8000 pikseli. Zmniejsz je i dodaj ponownie.'])
                        // A path in the form state comes from the browser: only the record's own photo is accepted.
                        ->preventFilePathTampering()
                        ->imageResizeMode('contain')
                        ->imageResizeTargetWidth('1600')
                        ->imageResizeTargetHeight('1200')
                        ->imageResizeUpscale(false)
                        ->imagePreviewHeight('200')
                        ->extraAttributes(['class' => 'no-edit-icon'])
                        ->helperText('Widoczne na kaflu kategorii. Gdy go nie ma, kafel bierze zdjęcie pierwszego produktu z tej kategorii. JPG, PNG lub WebP, do 6 MB i 8000 pikseli na bok.'),
                ])
                ->columnSpanFull(),

            Section::make('Treść strony kategorii')
                ->description('Wyświetlana pod listą produktów na stronie kategorii.')
                ->schema([
                    // Same toolbar as the product description (ServiceResource).
                    Forms\Components\RichEditor::make('body')
                        ->label('Treść')
                        ->hiddenLabel()
                        ->toolbarButtons([
                            'bold', 'italic', 'underline',
                            'link', 'bulletList', 'orderedList',
                            'h2', 'h3', 'blockquote',
                        ])
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),

            Section::make('SEO')
                ->schema([
                    Forms\Components\TextInput::make('meta_title')
                        ->label('Meta tytuł')
                        ->maxLength(60)
                        ->helperText('Zalecane: do 60 znaków. Puste: nazwa kategorii i nazwa firmy.'),

                    Forms\Components\Textarea::make('meta_description')
                        ->label('Meta opis')
                        ->rows(3)
                        ->maxLength(160)
                        ->helperText('Zalecane: do 160 znaków. Puste: opis kategorii.'),
                ])
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('image')
                    ->label('Zdjęcie')
                    ->disk('public')
                    ->square()
                    ->placeholder('Brak zdjęcia'),

                Tables\Columns\TextColumn::make('name')
                    ->label('Nazwa')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('slug')
                    ->label('Slug')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('services_count')
                    ->counts('services')
                    ->label('Przedmioty'),

                Tables\Columns\IconColumn::make('is_active')
                    ->label('Aktywna')
                    ->boolean(),

                Tables\Columns\TextColumn::make('sort_order')
                    ->label('Kolejność')
                    ->numeric()
                    ->sortable(),
            ])
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Aktywna')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Tylko aktywne')
                    ->falseLabel('Tylko nieaktywne'),
            ])
            ->recordActions([
                Actions\EditAction::make(),
                Actions\DeleteAction::make(),
            ])
            ->toolbarActions([
                Actions\BulkActionGroup::make([
                    Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRentalCategories::route('/'),
            'create' => Pages\CreateRentalCategory::route('/create'),
            'edit' => Pages\EditRentalCategory::route('/{record}/edit'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->hasAnyRole(['admin', 'super-admin']) ?? false;
    }
}
