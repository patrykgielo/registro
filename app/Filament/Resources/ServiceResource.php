<?php

namespace App\Filament\Resources;

use App\Actions\Inventory\RouteQuantityFieldToPrimaryLocationStock;
use App\Enums\ServiceType;
use App\Filament\Resources\ServiceResource\Pages;
use App\Filament\Resources\ServiceResource\RelationManagers\LocationStocksRelationManager;
use App\Filament\Resources\ServiceResource\RelationManagers\UnitsRelationManager;
use App\Filament\Support\BuilderBlocks;
use App\Filament\Support\BuilderBlockSummary;
use App\Filament\Support\TenantScopedUniqueRule;
use App\Models\Service;
use App\Support\Heroicons;
use App\Support\TenantFeature;
use App\Support\Terminology;
use BackedEnum;
use Closure;
use Filament\Actions;
use Filament\Forms;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use UnitEnum;

class ServiceResource extends BaseResource
{
    protected static ?string $model = Service::class;

    protected static ?string $module = 'services';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    /** `excerpt` limit: the field's maxLength and the "N / 500" counter below it read the same number. */
    private const EXCERPT_MAX_LENGTH = 500;

    /**
     * Every item the tenant sells lives in this ONE resource, whatever its type - rental products
     * included, for a pure rental tenant and for a mixed one alike (RentalResource is the list of
     * rental ORDERS/hires, not of products). What the resource is CALLED therefore follows the
     * tenant's `booking_type` through {@see Terminology}:
     *
     *  - item_rental -> "Produkty", grouped under "Wypożyczenia" (second entry),
     *  - time_slot   -> "Usługi", under "Treść" (first entry) - no tenant behaves the same,
     *  - both        -> "Oferta" / "Pozycja oferty", under "Treść": one word that is true for a
     *                   rental item and a time-slot service sitting in the same list.
     *
     * The same word is used for every label that names the item (form fields, the table's name column,
     * the "what is included" block) - see the `form.*` keys of `lang/{pl,en}/terminology.php`. A label
     * that is only shown for ONE type (time-slot price / duration, rental units) names that type.
     */
    public static function getModelLabel(): string
    {
        return Terminology::forCurrentTenant()->panelSingular();
    }

    public static function getPluralModelLabel(): string
    {
        return Terminology::forCurrentTenant()->panelPlural();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return Terminology::forCurrentTenant()->navigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        return Terminology::forCurrentTenant()->navigationSort();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Tabs::make('Formularz produktu')
                    ->persistTabInQueryString()
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Podstawowe')
                            ->schema([
                                // Sekcja 1: Podstawowe Informacje
                                Section::make('Podstawowe informacje')
                                    ->schema([
                                        Forms\Components\Select::make('service_type')
                                            ->label(Terminology::forCurrentTenant()->typeLabel())
                                            ->options(ServiceType::class)
                                            ->required()
                                            ->default(ServiceType::TimeSlot)
                                            ->live()
                                            ->disabled(fn (?Model $record): bool => $record !== null)
                                            ->dehydrated()
                                            ->helperText(Terminology::forCurrentTenant()->typeLockedHint())
                                            ->columnSpanFull(),

                                        Forms\Components\TextInput::make('name')
                                            ->label(Terminology::forCurrentTenant()->nameLabel())
                                            ->required()
                                            ->maxLength(255)
                                            ->live(onBlur: true)
                                            // Slug follows the name only on CREATE: on edit a typo fix in the
                                            // name must not silently change the public URL.
                                            ->afterStateUpdated(function (string $state, callable $set, ?Model $record) {
                                                if ($record === null) {
                                                    $set('slug', Str::slug($state));
                                                }
                                            })
                                            ->columnSpanFull(),

                                        Forms\Components\TextInput::make('slug')
                                            ->label('Slug (URL)')
                                            ->required()
                                            ->maxLength(255)
                                            ->unique(
                                                ignoreRecord: true,
                                                modifyRuleUsing: TenantScopedUniqueRule::forCurrentTenant(),
                                            )
                                            ->helperText(fn (?Model $record): string => $record === null
                                                ? 'Automatycznie generowany z nazwy'
                                                : 'Adres strony. Zmiana nazwy nie zmienia adresu — zmień go tutaj ręcznie, jeśli chcesz.'),

                                        Forms\Components\Select::make('icon')
                                            ->label(Terminology::forCurrentTenant()->iconLabel())
                                            ->options(fn () => self::getHeroiconOptions())
                                            ->afterStateHydrated(fn (Forms\Components\Select $component, mixed $state) => $component->state(Heroicons::repair($state, 's')))
                                            ->searchable()
                                            ->default('sparkles')
                                            ->helperText(Terminology::forCurrentTenant()->iconHint()),

                                        // MUST stay here (always visible): it dehydrates for EVERY type (a rental create writes the
                                        // default 60 - pinned by test_c3_known_gap_a_rental_create_writes_duration_minutes_60) and Filament
                                        // skips fields inside a hidden Tab/Section. The hours/minutes inputs on the time_slot-only
                                        // "Cena i czas trwania" tab write into it via $set('duration_minutes') (same state path).
                                        Forms\Components\Hidden::make('duration_minutes')
                                            ->default(60),

                                        Forms\Components\Toggle::make('is_active')
                                            ->label('Aktywna')
                                            ->default(true)
                                            ->required(),

                                        Forms\Components\TextInput::make('sort_order')
                                            ->label('Kolejność sortowania')
                                            ->required()
                                            ->numeric()
                                            ->default(0)
                                            ->helperText('Niższe wartości = wyżej na liście'),
                                    ])
                                    ->columns(2),

                                // Sekcja 2: Zdjęcie wyróżniające
                                Section::make('Zdjęcie wyróżniające')
                                    ->schema([
                                        Forms\Components\FileUpload::make('featured_image')
                                            ->label('Zdjęcie wyróżniające')
                                            ->disk('public')
                                            ->directory('services/featured')
                                            ->visibility('public')
                                            ->image()
                                            ->imageEditor()
                                            ->imageEditorAspectRatios(['16:9'])
                                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                            ->maxSize(6144)
                                            ->imageResizeMode('cover')
                                            ->imageResizeTargetWidth('1920')
                                            ->imageResizeTargetHeight('1080')
                                            ->imagePreviewHeight('200')
                                            ->extraAttributes(['class' => 'no-edit-icon'])
                                            ->helperText('Zalecany format: 16:9, max 6MB'),

                                        Forms\Components\ColorPicker::make('hero_overlay_color')
                                            ->label('Kolor nakładki hero')
                                            ->default('#000000'),

                                        Forms\Components\Select::make('hero_overlay_opacity')
                                            ->label('Przezroczystość nakładki')
                                            ->options([
                                                '10' => '10%',
                                                '20' => '20%',
                                                '30' => '30%',
                                                '40' => '40%',
                                                '50' => '50%',
                                                '60' => '60%',
                                                '70' => '70%',
                                                '80' => '80%',
                                                '85' => '85%',
                                                '90' => '90%',
                                                '95' => '95%',
                                            ])
                                            ->default('85')
                                            ->selectablePlaceholder(false),
                                    ]),
                            ]),

                        // time_slot only (the mirror of the rental tabs below): same condition as its one section, so a
                        // hidden tab is hidden like a hidden section - its fields are neither validated nor saved.
                        // A rental's `price` is not editable: the model copies `price_per_day` into it on every save
                        // (SyncsRentalPriceWithDailyRate). A time_slot's `price` is NOT NULL in the DB, so it is required
                        // here (stage B) - an emptied field is a validation error, not a QueryException.
                        Tab::make('Cena i czas trwania')
                            ->visible(fn (callable $get): bool => ! self::isRentalType($get('service_type')))
                            ->schema([
                                Section::make('Cena i czas trwania')
                                    ->schema([
                                        Forms\Components\TextInput::make('price')
                                            ->label('Cena')
                                            ->required(fn (callable $get): bool => ! self::isRentalType($get('service_type')))
                                            ->numeric()
                                            ->default(0.00)
                                            ->prefix('PLN')
                                            ->helperText('Podstawowa cena usługi')
                                            ->visible(fn (callable $get): bool => ! self::isRentalType($get('service_type'))),

                                        Forms\Components\TextInput::make('price_from')
                                            ->label('Cena "od" (opcjonalnie)')
                                            ->numeric()
                                            ->prefix('PLN')
                                            ->helperText('Jeśli cena jest zmienna, podaj cenę minimalną (np. od 150 PLN)')
                                            ->visible(fn (callable $get): bool => ! self::isRentalType($get('service_type'))),

                                        // Duration inputs (display-only, never dehydrated): they write the Hidden `duration_minutes`
                                        // that lives in "Podstawowe" (see the note there).
                                        Grid::make(3)
                                            ->schema([
                                                Forms\Components\TextInput::make('duration_days')
                                                    ->label('Dni')
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->maxValue(0)
                                                    ->default(0)
                                                    ->suffix('dni')
                                                    ->helperText('Usługi wielodniowe nie są obsługiwane')
                                                    ->disabled()
                                                    ->dehydrated(false),
                                                Forms\Components\TextInput::make('duration_hours')
                                                    ->label('Godziny')
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->maxValue(23)
                                                    ->suffix('godz')
                                                    ->live(onBlur: true)
                                                    ->afterStateHydrated(function ($state, $set, $get, $record) {
                                                        if ($record && $record->duration_minutes) {
                                                            $set('duration_hours', floor($record->duration_minutes / 60));
                                                        }
                                                    })
                                                    ->afterStateUpdated(function ($state, $set, $get) {
                                                        $hours = (int) ($state ?? 0);
                                                        $minutes = (int) ($get('duration_mins') ?? 0);
                                                        $set('duration_minutes', ($hours * 60) + $minutes);
                                                    })
                                                    ->dehydrated(false),
                                                Forms\Components\TextInput::make('duration_mins')
                                                    ->label('Minuty')
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->maxValue(59)
                                                    ->step(15)
                                                    ->suffix('min')
                                                    ->live(onBlur: true)
                                                    ->afterStateHydrated(function ($state, $set, $get, $record) {
                                                        if ($record && $record->duration_minutes) {
                                                            $set('duration_mins', $record->duration_minutes % 60);
                                                        }
                                                    })
                                                    ->afterStateUpdated(function ($state, $set, $get) {
                                                        $hours = (int) ($get('duration_hours') ?? 0);
                                                        $minutes = (int) ($state ?? 0);
                                                        $set('duration_minutes', ($hours * 60) + $minutes);
                                                    })
                                                    ->dehydrated(false),
                                            ])
                                            ->columnSpanFull()
                                            ->visible(fn (callable $get): bool => ! self::isRentalType($get('service_type'))),
                                    ])
                                    ->columns(2)
                                    ->visible(fn (callable $get): bool => ! self::isRentalType($get('service_type'))),
                            ]),

                        // Both sections are item_rental only: a tab with no visible section must not render empty.
                        Tab::make('Cena i magazyn')
                            ->visible(fn (callable $get): bool => self::isRentalType($get('service_type')))
                            ->schema([
                                // Sekcja: Cennik wypożyczenia (item_rental only)
                                Section::make('Cennik wypożyczenia')
                                    ->schema([
                                        // rule(), not minValue(): a native `min` attribute would make the browser block
                                        // the submit with its own message before the Polish one below is ever shown.
                                        // "Price on request" may keep 0: the field stays required, the storefront never
                                        // shows the price and the cart refuses to order the product.
                                        Forms\Components\TextInput::make('price_per_day')
                                            ->label('Cena za dzień')
                                            ->required()
                                            ->numeric()
                                            ->prefix('PLN')
                                            ->rule(fn (callable $get): string => 'min:'.($get('price_on_request') ? 0 : Service::MIN_RATE))
                                            ->validationMessages([
                                                'min' => fn (callable $get): string => $get('price_on_request')
                                                    ? 'Kwota nie może być ujemna.'
                                                    : 'Wpisz kwotę większą od zera.',
                                            ]),

                                        Forms\Components\TextInput::make('price_per_hour')
                                            ->label('Cena za godzinę')
                                            ->numeric()
                                            ->prefix('PLN')
                                            ->rule('min:0')
                                            ->validationMessages([
                                                'min' => 'Kwota nie może być ujemna.',
                                            ]),

                                        Forms\Components\TextInput::make('price_per_week')
                                            ->label('Cena za tydzień')
                                            ->numeric()
                                            ->prefix('PLN')
                                            ->rule('min:'.Service::MIN_RATE)
                                            ->validationMessages([
                                                'min' => 'Wpisz kwotę większą od zera albo zostaw pole puste.',
                                            ]),

                                        Forms\Components\TextInput::make('price_per_day_long')
                                            ->label('Cena po przekroczeniu progu')
                                            ->numeric()
                                            ->prefix('PLN')
                                            ->requiredWith('price_threshold_days')
                                            ->lte('price_per_day')
                                            ->rule('min:'.Service::MIN_RATE)
                                            ->validationMessages([
                                                'min' => 'Wpisz kwotę większą od zera albo wyczyść to pole razem z progiem dni.',
                                            ])
                                            ->helperText('Niższa stawka dzienna po przekroczeniu progu dni (wymagane razem z progiem)'),

                                        Forms\Components\TextInput::make('price_threshold_days')
                                            ->label('Próg dni')
                                            ->numeric()
                                            ->minValue(1)
                                            ->maxValue(365)
                                            ->suffix('dni')
                                            ->requiredWith('price_per_day_long')
                                            ->helperText('Po ilu dniach obowiązuje niższa stawka (wymagane razem z ceną)'),

                                        Forms\Components\TextInput::make('deposit_amount')
                                            ->label('Kaucja')
                                            ->numeric()
                                            ->prefix('PLN')
                                            ->rule('min:0')
                                            ->validationMessages([
                                                'min' => 'Kwota nie może być ujemna.',
                                            ]),

                                        Forms\Components\Toggle::make('price_on_request')
                                            ->label('Cena do potwierdzenia')
                                            ->helperText('Ukrywa cenę i wyświetla przycisk "Zapytaj o cenę" zamiast koszyka')
                                            ->default(false)
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(3)
                                    ->visible(fn (callable $get): bool => self::isRentalType($get('service_type'))),

                                // Sekcja: Magazyn (item_rental only)
                                Section::make('Magazyn i identyfikacja')
                                    ->schema([
                                        Forms\Components\TextInput::make('quantity_total')
                                            ->label('Ilość w magazynie')
                                            ->required(fn (?Model $record): bool => self::tenantEligibleForDirectQuantityField($record))
                                            ->numeric()
                                            ->minValue(1)
                                            ->default(1)
                                            // plan-wdrozenia.md Krok 2.5: stays editable — and the
                                            // ONLY writer of stock — for a tenant with exactly one
                                            // active location (afterCreate()/afterSave() on the
                                            // Create/Edit pages route the value into that location's
                                            // service_location_stocks row via
                                            // RouteQuantityFieldToPrimaryLocationStock). For any
                                            // other tenant shape — including THIS record having a
                                            // stock row orphaned outside the primary location
                                            // (code-reviewer BLOKER 1: happens when a tenant that
                                            // used to have two active locations deactivates one,
                                            // "looking" single-location again while the old split
                                            // still exists in the DB) — it is disabled AND
                                            // un-dehydrated (Filament's disabled() already implies
                                            // saved(false) — 4.11 and 4.17 — so the explicit
                                            // dehydrated() states the intent in the same condition
                                            // rather than relying on that implication), so a save can never silently overwrite a
                                            // deliberately per-location split with the stale
                                            // aggregate this field would otherwise submit, NOR let
                                            // quantity_total drift away from
                                            // SUM(service_location_stocks.quantity) when handle()
                                            // refuses to route it. Those tenants edit exclusively
                                            // through LocationStocksRelationManager below.
                                            ->disabled(fn (?Model $record): bool => ! self::tenantEligibleForDirectQuantityField($record))
                                            ->dehydrated(fn (?Model $record): bool => self::tenantEligibleForDirectQuantityField($record))
                                            ->helperText(fn (?Model $record): ?string => self::quantityFieldHelperText($record)),

                                        Forms\Components\Select::make('rental_category_id')
                                            ->label('Kategoria')
                                            ->relationship('category', 'name')
                                            ->searchable()
                                            ->preload()
                                            // Another organization's category would put ITS slug into this tenant's public address,
                                            // and Livewire state can be tampered with. Filament's own `in` check against the
                                            // (tenant-scoped) options already rejects such an id today; this rule pins the check to the
                                            // organization explicitly, independent of the ambient scope. No tenant -> -1 -> nothing is valid.
                                            ->rules([
                                                fn (): Exists => Rule::exists('rental_categories', 'id')
                                                    ->where('organization_id', TenantFeature::currentTenant()?->id ?? -1),
                                            ]),

                                        Forms\Components\TextInput::make('brand')
                                            ->label('Marka / producent')
                                            ->maxLength(255),
                                    ])
                                    ->columns(3)
                                    ->visible(fn (callable $get): bool => self::isRentalType($get('service_type'))),
                            ]),

                        // The only section is item_rental only (same condition as the section itself).
                        Tab::make('Specyfikacja')
                            ->visible(fn (callable $get): bool => self::isRentalType($get('service_type')))
                            ->schema([
                                // Sekcja: Specyfikacja techniczna (item_rental only)
                                Section::make('Specyfikacja techniczna')
                                    ->schema([
                                        Forms\Components\Repeater::make('metadata.specs')
                                            ->label('Parametry techniczne')
                                            ->schema([
                                                Forms\Components\TextInput::make('label')
                                                    ->label('Parametr')
                                                    ->placeholder('np. Moc')
                                                    ->maxLength(100),
                                                Forms\Components\TextInput::make('value')
                                                    ->label('Wartość')
                                                    ->placeholder('np. 800')
                                                    ->maxLength(100),
                                                Forms\Components\TextInput::make('unit')
                                                    ->label('Jednostka')
                                                    ->placeholder('np. W')
                                                    ->maxLength(20),
                                                // Stage C: a star per row = "show this parameter with a tick on the product tile".
                                                // Filament has no star-shaped control: a Toggle whose knob carries a star is the
                                                // closest native one. The key is stored ONLY when on (`highlight: true`): the toggle
                                                // submits `false` for every other row, and NormalizesSpecsShape (model, `saving`)
                                                // drops it, so an untouched product saves byte-identical. Live so that once four are
                                                // on the others disable; the counter in the section header is client-side.
                                                Forms\Components\Toggle::make('highlight')
                                                    ->label(fn (Get $get): string => filled($get('label'))
                                                        ? 'Pokaż „'.trim((string) $get('label')).'” na kafelku'
                                                        : 'Pokaż parametr na kafelku')
                                                    ->onIcon(Heroicon::Star)
                                                    ->offIcon(Heroicon::OutlinedStar)
                                                    ->onColor('warning')
                                                    ->live()
                                                    ->disabled(fn (Get $get): bool => ! $get('highlight')
                                                        // `../` = the container one level up = the repeater's own state (all rows)
                                                        && self::countHighlightedSpecs($get('../')) >= Service::TILE_POINTS_LIMIT),
                                            ])
                                            // Stage 3: one compact row per parameter. Column headings sit once above the rows;
                                            // below Filament's container breakpoint a row stacks and shows per-field labels.
                                            ->table([
                                                Forms\Components\Repeater\TableColumn::make('Parametr'),
                                                Forms\Components\Repeater\TableColumn::make('Wartość'),
                                                Forms\Components\Repeater\TableColumn::make('Jednostka')->width('9rem'),
                                                Forms\Components\Repeater\TableColumn::make('Na kafelku')->width('6rem')->alignment(Alignment::Center),
                                            ])
                                            ->compact()
                                            ->reorderable()
                                            ->addActionLabel('Dodaj parametr')
                                            ->columnSpanFull()
                                            ->defaultItems(0)
                                            ->helperText('Wyświetlane na stronie produktowej jako tabela specyfikacji')
                                            // A TableColumn has no tooltip, so the explanation sits on the repeater's own hint.
                                            ->hintIcon(Heroicon::InformationCircle, tooltip: 'Zaznaczone parametry (maks. '.Service::TILE_POINTS_LIMIT.') pokazują się na kafelku produktu: na liście wypożyczalni, w kategoriach i w blokach „Siatka treści”. Gdy nic nie zaznaczysz i nie dodasz punktów, kafelek pokaże pierwsze parametry z tabeli. Tabela na stronie produktu pokazuje zawsze wszystkie parametry.')
                                            // The ONLY server-side guard for the cap: the disabled toggles are UI.
                                            ->rules([
                                                fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                                    if (self::countHighlightedSpecs($value) > Service::TILE_POINTS_LIMIT) {
                                                        $fail('Na kafelku mogą być maks. '.Service::TILE_POINTS_LIMIT.' parametry. Odznacz jeden, żeby wybrać inny.');
                                                    }
                                                },
                                            ]),
                                    ])
                                    // Live counter, no round-trip: `$wire.$get()` reads the already-entangled state (same trick
                                    // as the "N / 500" counter under `excerpt`). `headerActions()` is itself an `afterHeader()`
                                    // (Section::setUp), so a bare `afterHeader()` would drop the template action: re-add it.
                                    ->afterHeader(fn (Section $component): array => [
                                        Text::make('\'Na kafelku: \' + Object.values($wire.$get(\'data.metadata.specs\') ?? {}).filter((row) => row?.highlight === true).length + \' z '.Service::TILE_POINTS_LIMIT.'\'')
                                            ->js()
                                            ->badge(),
                                        ...$component->getHeaderActions(),
                                    ])
                                    ->headerActions([
                                        Actions\Action::make('loadSpecTemplate')
                                            ->label('Wstaw z szablonu branżowego')
                                            ->icon('heroicon-o-clipboard-document-list')
                                            ->color('gray')
                                            ->action(function (callable $set) {
                                                $tenant = \App\Support\TenantFeature::currentTenant();
                                                $industry = $tenant?->industry;
                                                if (! $industry) {
                                                    return;
                                                }
                                                $template = $industry->defaultSpecDefinitions();
                                                $specs = array_map(fn ($def) => [
                                                    'label' => $def['label'],
                                                    'value' => '',
                                                    'unit' => $def['unit'],
                                                ], $template);
                                                $set('metadata.specs', $specs);
                                            })
                                            ->requiresConfirmation()
                                            ->modalHeading('Wstawić szablon specyfikacji?')
                                            ->modalDescription('Obecne parametry zostaną zastąpione szablonem branżowym. Uzupełnij wartości po wstawieniu.'),
                                    ])
                                    ->visible(fn (callable $get): bool => self::isRentalType($get('service_type'))),

                                // `features` for a rental: the tile fills its ✓ points from the starred rows above, then these.
                                // A time_slot keeps the same field in "Treść" as "Co zawiera usługa" (same column, same rules;
                                // only one of the two sections is visible at a time, so exactly one is dehydrated).
                                Section::make('Dodatkowe punkty na kafelku')
                                    ->description('Dla cech, które nie są parametrem, np. „Cicha praca”. Kafelek dobiera je po wyróżnionych parametrach, razem maks. '.Service::TILE_POINTS_LIMIT.'. Punkt, który powtarza parametr z tabeli („Nazwa: wartość” o tej samej nazwie), nie pokaże się — zamiast tego oznacz ten parametr gwiazdką.')
                                    ->schema([self::featuresRepeater('Dodatkowe punkty na kafelku')])
                                    ->visible(fn (callable $get): bool => self::isRentalType($get('service_type'))),
                            ]),

                        Tab::make('Treść')
                            ->schema([
                                // Krótki opis. As with `body` below, the heading names the field, so its label is hidden
                                // visually (kept for screen readers). The "N / 500" counter is client-side only: `$wire.$get()`
                                // reads the already-entangled state, so typing causes no server round-trip (Filament 4.17 has
                                // no built-in counter for a Textarea). JS length counts code points, like PHP's mb_strlen.
                                Section::make('Krótki opis')
                                    ->description('W Google, gdy nie ma meta opisu. Na kafelku produktu do wypożyczenia widać go, gdy nie ma parametrów ani dodatkowych punktów.')
                                    ->schema([
                                        Forms\Components\Textarea::make('excerpt')
                                            ->label('Krótki opis')
                                            ->hiddenLabel()
                                            ->maxLength(self::EXCERPT_MAX_LENGTH)
                                            ->rows(3)
                                            ->belowContent(
                                                Text::make('[...String($wire.$get(\'data.excerpt\') ?? \'\')].length + \' / '.self::EXCERPT_MAX_LENGTH.'\'')
                                                    ->js()
                                                    ->size(TextSize::Small),
                                            )
                                            ->columnSpanFull(),
                                    ]),

                                // Sekcja 3: Opis produktu. The heading already names the field, so its label is hidden
                                // visually (kept for screen readers) and the helper text - which said the same as the
                                // section description - is gone.
                                Section::make('Opis produktu')
                                    ->description('Główny tekst strony produktu. Obrazy i galerie dodajesz blokami poniżej.')
                                    ->schema([
                                        Forms\Components\RichEditor::make('body')
                                            ->label('Opis produktu')
                                            ->hiddenLabel()
                                            ->toolbarButtons([
                                                'bold', 'italic', 'underline',
                                                'link', 'bulletList', 'orderedList',
                                                'h2', 'h3', 'blockquote',
                                            ])
                                            ->columnSpanFull()
                                            ->extraInputAttributes(['style' => 'min-height: 30rem;']),
                                    ]),

                                // Sekcja 4: Zaawansowane bloki. NOT collapsed - inside a tab collapsing only hides content.
                                // The heading carries the block count, so it changes with the state: the key is therefore
                                // fixed (Section derives its default key from the heading).
                                Section::make(fn (callable $get): string => 'Zaawansowane bloki ('.self::countBlocks($get('content')).')')
                                    ->key('advanced-blocks-section', isInheritable: false)
                                    ->description('Wyświetlane pod opisem, w tej kolejności. Zapisują się razem z opisem.')
                                    ->schema([
                                        \App\Filament\Support\LinkWarning::component(),

                                        Forms\Components\Builder::make('content')
                                            ->label('Dodatkowe bloki')
                                            ->blocks(BuilderBlockSummary::apply([
                                                ...BuilderBlocks::allBlocks('services'),
                                                Forms\Components\Builder\Block::make('service_features')
                                                    ->label(Terminology::forCurrentTenant()->featuresBlockLabel())
                                                    ->icon('heroicon-o-check-badge')
                                                    ->schema([
                                                        Forms\Components\Placeholder::make('info')
                                                            ->content(Terminology::forCurrentTenant()->featuresBlockInfo()),

                                                        Forms\Components\TextInput::make('heading')
                                                            ->label('Nagłówek')
                                                            ->default(Terminology::forCurrentTenant()->featuresHeading()),

                                                        Forms\Components\Select::make('layout')
                                                            ->label('Układ')
                                                            ->options([
                                                                'simple' => 'Lista',
                                                                'grid' => 'Siatka 2 kolumny',
                                                            ])
                                                            ->default('simple'),
                                                    ]),
                                            ]))
                                            ->collapsible()
                                            ->collapsed()
                                            ->blockNumbers(false)
                                            ->reorderable()
                                            ->reorderableWithButtons()
                                            ->blockPickerColumns(['default' => 1, 'sm' => 2, 'lg' => 3])
                                            // The section heading shows the count: re-render the whole form after
                                            // add / delete / move, not just this Builder.
                                            ->partiallyRenderAfterActionsCalled(false)
                                            ->addActionLabel('Dodaj blok')
                                            ->columnSpanFull()
                                            ->helperText('Opcjonalne: dodaj galerie, wideo, przyciski CTA, hero sections i więcej'),
                                    ]),

                                // Moved from "Optymalizacja konwersji". Time slots only since stage C: a rental edits the same
                                // `features` column in "Specyfikacja" ("Dodatkowe punkty na kafelku"). The section description
                                // replaces the old helper text, so that is dropped and the label is hidden visually like `body`'s.
                                Section::make('Co zawiera usługa')
                                    ->description('Na kafelku produktu pokazują się po czasie trwania, razem z nim maks. '.Service::TILE_POINTS_LIMIT.' wiersze.')
                                    ->schema([self::featuresRepeater('Co zawiera usługa')])
                                    ->visible(fn (callable $get): bool => ! self::isRentalType($get('service_type'))),
                            ]),

                        Tab::make('SEO i konwersja')
                            ->schema([
                                // Sekcja 5: SEO i Publikacja (collapsed)
                                Section::make('SEO i publikacja')
                                    ->schema([
                                        Forms\Components\TextInput::make('meta_title')
                                            ->label('Meta tytuł')
                                            ->maxLength(60)
                                            ->helperText('Zalecane: do 60 znaków'),

                                        Forms\Components\Textarea::make('meta_description')
                                            ->label('Meta opis')
                                            ->rows(3)
                                            ->maxLength(160)
                                            ->helperText('Zalecane: do 160 znaków'),

                                        Forms\Components\TextInput::make('area_served')
                                            ->label('Obszar obsługi (Local SEO)')
                                            ->maxLength(255)
                                            ->helperText('Miasto/region; zostaw puste, aby użyć miast Twoich oddziałów'),

                                        Forms\Components\DateTimePicker::make('published_at')
                                            ->label('Data publikacji')
                                            ->default(now())
                                            ->helperText('Pozostaw puste dla wersji roboczej'),
                                    ])
                                    ->columns(2)
                                    ->collapsed(),

                                // Sekcja 6: Wyróżnienie na liście. Oceny i liczniki rezerwacji nie są
                                // wpisywane ręcznie (kolumny zostają w bazie, formularz ich nie dotyka).
                                Section::make('Wyróżnienie na liście')
                                    ->description('Ręczny wybór sprzedawcy: plakietka na kafelku produktu')
                                    ->schema([
                                        Forms\Components\Toggle::make('is_popular')
                                            ->label('Polecane')
                                            ->helperText('Pokaż plakietkę „Polecane" na kafelku i pozwól wybrać produkt w sekcjach „tylko polecane"')
                                            ->default(false),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // The "Podgląd" action's address contains the category slug (Service::publicUrl()).
            ->modifyQueryUsing(fn ($query) => $query->with('category'))
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(Terminology::forCurrentTenant()->nameLabel())
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('service_type')
                    ->label('Typ')
                    ->badge()
                    ->formatStateUsing(fn (ServiceType $state): string => $state->label())
                    ->color(fn (ServiceType $state): string => match ($state) {
                        ServiceType::TimeSlot => 'info',
                        ServiceType::ItemRental => 'warning',
                    }),

                Tables\Columns\TextColumn::make('slug')
                    ->label('Slug')
                    ->searchable()
                    ->badge()
                    ->color('gray')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('formatted_duration')
                    ->label('Czas trwania')
                    ->sortable(query: function ($query, $direction) {
                        return $query->orderBy('duration_minutes', $direction);
                    })
                    ->formatStateUsing(fn ($state, Service $record) => $record->service_type === ServiceType::ItemRental ? '—' : $state)
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('price')
                    ->label('Cena')
                    ->money('PLN')
                    ->sortable(),

                Tables\Columns\TextColumn::make('published_at')
                    ->label('Status')
                    ->badge()
                    ->dateTime('Y-m-d H:i')
                    ->color(fn ($state) => $state && $state->isPast() ? 'success' : 'warning')
                    ->formatStateUsing(fn ($state) => $state
                            ? ($state->isPast() ? 'Opublikowano' : 'Zaplanowano')
                            : 'Wersja robocza'
                    )
                    ->sortable(),

                Tables\Columns\IconColumn::make('is_active')
                    ->label('Aktywna')
                    ->boolean(),

                Tables\Columns\TextColumn::make('sort_order')
                    ->label('Kolejność')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Utworzono')
                    ->dateTime('Y-m-d H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Ostatnia aktualizacja')
                    ->dateTime('Y-m-d H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('service_type')
                    ->label('Typ')
                    ->options(ServiceType::class),

                Tables\Filters\Filter::make('published')
                    ->label('Opublikowane')
                    ->query(fn ($query) => $query->published()),

                Tables\Filters\Filter::make('draft')
                    ->label('Wersje robocze')
                    ->query(fn ($query) => $query->draft()),

                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Aktywne')
                    ->boolean(),
            ])
            ->recordActions([
                Actions\Action::make('preview')
                    ->label('Podgląd')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Service $record) => $record->publicUrl())
                    ->openUrlInNewTab()
                    ->visible(fn (Service $record) => $record->service_type === ServiceType::ItemRental
                        ? $record->is_active
                        : ($record->published_at && $record->published_at->isPast())),
                Actions\EditAction::make()
                    ->label('Edytuj'),
                Actions\DeleteAction::make()
                    ->label('Usuń'),
            ])
            ->toolbarActions([
                Actions\BulkActionGroup::make([
                    Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('sort_order', 'asc');
    }

    public static function getRelations(): array
    {
        return [
            LocationStocksRelationManager::class,
            UnitsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListServices::route('/'),
            'create' => Pages\CreateService::route('/create'),
            'edit' => Pages\EditService::route('/{record}/edit'),
        ];
    }

    /**
     * Check if service_type is ItemRental (handles both enum and string from $get()).
     */
    /**
     * Thin delegate to
     * App\Actions\Inventory\RouteQuantityFieldToPrimaryLocationStock::eligibleForDirectRouting()
     * — THAT method is the single source of truth shared with handle(),
     * both MUST agree on the same tenant/service shape, or the field could
     * stay enabled while the action silently refuses to route its value (or
     * vice versa).
     */
    private static function tenantEligibleForDirectQuantityField(?Model $record): bool
    {
        return RouteQuantityFieldToPrimaryLocationStock::eligibleForDirectRouting(
            TenantFeature::currentTenant()?->id,
            $record instanceof Service ? $record : null,
        );
    }

    /**
     * ClickUp 123k99cvc53/123k99cvc54: null when the field is directly
     * editable (nothing to explain); otherwise tells the admin WHY it is
     * disabled and where the number actually lives now — three distinct
     * causes, each pointing somewhere different, so a single generic
     * message would be actively wrong for at least one of them (pointing to
     * "Stany magazynowe" when the org has zero locations sends the admin to
     * a tab that can only ever say "Ta organizacja nie ma jeszcze żadnego
     * aktywnego oddziału" — LocationStocksRelationManager's own
     * emptyStateDescription).
     */
    private static function quantityFieldHelperText(?Model $record): ?string
    {
        if (self::tenantEligibleForDirectQuantityField($record)) {
            return null;
        }

        $organizationId = TenantFeature::currentTenant()?->id;

        if (RouteQuantityFieldToPrimaryLocationStock::activeLocationCount($organizationId) === 0) {
            return 'Brak aktywnego oddziału — dodaj oddział w sekcji "Lokalizacje", zanim ustawisz ilość w magazynie.';
        }

        if ($record instanceof Service && $record->exists && $record->serviceUnits()->exists()) {
            return 'Ten produkt ma zarejestrowane egzemplarze — ustaw ilość w zakładce "Egzemplarze" poniżej.';
        }

        return 'Więcej niż jeden aktywny oddział, albo istnieje stan magazynowy na innym oddziale — ustaw ilości w zakładce "Stany magazynowe" poniżej.';
    }

    /** Number of blocks in the `content` Builder state, for the "Zaawansowane bloki (N)" heading. */
    private static function countBlocks(mixed $state): int
    {
        return is_array($state) ? count($state) : 0;
    }

    /** How many rows of the `metadata.specs` repeater state are starred (`highlight` on). */
    private static function countHighlightedSpecs(mixed $rows): int
    {
        if (! is_array($rows)) {
            return 0;
        }

        return count(array_filter(
            $rows,
            fn (mixed $row): bool => is_array($row) && filter_var($row['highlight'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ));
    }

    /**
     * The `features` repeater. Built here because it exists twice in the form - "Specyfikacja" for a rental,
     * "Treść" for a time slot - with the same rules; the heading above it names the field, so its own label
     * is hidden visually (kept for screen readers).
     */
    private static function featuresRepeater(string $label): Forms\Components\Repeater
    {
        return Forms\Components\Repeater::make('features')
            ->label($label)
            ->hiddenLabel()
            // Both copies hydrate (hidden components included) from the SAME `data.features`. A Repeater's own hook
            // wraps every stored string into an item row, so the second copy would wrap the first one's rows again
            // - `[['feature' => ['feature' => 'x']]]` - and an untouched save would write rows instead of strings.
            // Stored `features` holds strings (a list, or a dict with gaps like {"0":"a","2":"b"}); item rows are arrays.
            // So the state is already hydrated only when it is non-empty and EVERY value is an array - not "is not a list".
            ->afterStateHydrated(static function (Forms\Components\Repeater $component): void {
                $state = $component->getRawState();

                if (is_array($state) && $state !== [] && collect($state)->every(fn (mixed $value): bool => is_array($value))) {
                    return;
                }

                $component->hydrateItems();
            })
            ->simple(
                Forms\Components\TextInput::make('feature')
                    ->label('Cecha')
                    ->required()
                    ->maxLength(100)
            )
            ->minItems(0)
            ->maxItems(Service::TILE_POINTS_LIMIT)
            ->columnSpanFull()
            ->defaultItems(0);
    }

    private static function isRentalType(mixed $value): bool
    {
        if ($value instanceof ServiceType) {
            return $value === ServiceType::ItemRental;
        }

        return $value === ServiceType::ItemRental->value;
    }

    /**
     * Restrict access to admins and super-admins only.
     */
    public static function canViewAny(): bool
    {
        return auth()->user()?->hasAnyRole(['admin', 'super-admin']) ?? false;
    }
}
