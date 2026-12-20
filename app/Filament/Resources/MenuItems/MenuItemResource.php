<?php

declare(strict_types=1);

namespace App\Filament\Resources\MenuItems;

use App\Enums\MenuLocation;
use App\Filament\Forms\Components\LinkPicker;
use App\Filament\Resources\BaseResource;
use App\Filament\Resources\MenuItems\Pages\CreateMenuItem;
use App\Filament\Resources\MenuItems\Pages\EditMenuItem;
use App\Filament\Resources\MenuItems\Pages\ListMenuItems;
use App\Models\MenuItem;
use App\Support\Cms\LinkResolver;
use App\Support\Cms\LinkTargetSearch;
use App\Support\TenantFeature;
use BackedEnum;
use Filament\Actions;
use Filament\Forms;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Menu entries that are not CMS pages (offer phase 2, 2.2): the catalogue, a category, a product, an
 * external address. Pages flagged "Pokaż w menu" keep appearing as before; both sources are merged on one
 * number scale (the list header shows the result).
 */
class MenuItemResource extends BaseResource
{
    protected static ?string $model = MenuItem::class;

    protected static ?string $module = 'website';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBars3;

    protected static string|UnitEnum|null $navigationGroup = 'content';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'Pozycja menu';

    protected static ?string $pluralModelLabel = 'Menu';

    protected static ?string $navigationLabel = 'Menu';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Co ma się pokazać w menu')
                    ->description('Napis, który zobaczą klienci, i miejsce, do którego prowadzi.')
                    ->schema([
                        Forms\Components\TextInput::make('label')
                            ->label('Tekst w menu')
                            ->helperText('Krótko, np. „Wypożyczalnia” albo „Blog”.')
                            ->required()
                            ->maxLength(100),

                        LinkPicker::make(
                            'url',
                            'Dokąd prowadzi',
                            required: true,
                            helperText: 'Albo wpisz własny adres: https://… (inna witryna), ścieżkę (/kontakt), mailto: lub tel:.',
                        ),
                    ])
                    ->columns(1),

                Section::make('Gdzie i w jakiej kolejności')
                    ->description('Pozycja pojawi się w wybranych miejscach strony, gdy jest aktywna.')
                    ->schema([
                        Forms\Components\Select::make('location')
                            ->label('Gdzie pokazać')
                            ->options(static::locationOptions())
                            ->default(MenuLocation::HEADER->value)
                            ->selectablePlaceholder(false)
                            ->required(),

                        Forms\Components\TextInput::make('sort')
                            ->label('Kolejność')
                            ->numeric()
                            ->integer()
                            ->default(0)
                            ->minValue(0)
                            ->maxValue(999)
                            ->required()
                            ->helperText('Mniejsza liczba = wyżej w menu. Strony z opcją „Pokaż w menu” i pozycje z tej listy dzielą jedną skalę — „Tak wygląda menu” na liście pokazuje ich układ.'),

                        Forms\Components\Toggle::make('is_active')
                            ->label('Aktywna')
                            ->default(true)
                            ->helperText('Wyłączona pozycja zostaje na liście, ale nie pojawia się w menu.'),
                    ])
                    ->columns(1),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('label')
                    ->label('Tekst w menu')
                    ->weight('medium')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('type')
                    ->label('Rodzaj celu')
                    ->state(fn (MenuItem $record): string => static::targetType($record))
                    ->badge()
                    ->color('gray'),

                Tables\Columns\TextColumn::make('target')
                    ->label('Cel')
                    ->state(fn (MenuItem $record): string => static::targetState($record))
                    ->wrap()
                    ->color(fn (MenuItem $record): string => static::targetReason($record) === null ? 'gray' : 'danger')
                    ->icon(fn (MenuItem $record): ?string => static::targetReason($record) === null ? null : 'heroicon-m-exclamation-triangle'),

                Tables\Columns\TextColumn::make('location')
                    ->label('Gdzie')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (MenuLocation $state): string => static::locationOptions()[$state->value] ?? $state->label()),

                Tables\Columns\TextColumn::make('sort')
                    ->label('Kolejność')
                    ->sortable()
                    ->alignCenter(),

                Tables\Columns\IconColumn::make('is_active')
                    ->label('Aktywna')
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('location')
                    ->label('Gdzie')
                    ->options(static::locationOptions()),

                Tables\Filters\Filter::make('unreachable')
                    ->label('Z niedostępnym celem')
                    ->query(function (Builder $query): Builder {
                        $ids = MenuItem::query()->get()
                            ->filter(fn (MenuItem $item): bool => static::targetReason($item) !== null)
                            ->modelKeys();

                        return $query->whereIn('menu_items.id', $ids);
                    }),
            ])
            ->recordActions([
                Actions\EditAction::make()->label('Edytuj'),
                Actions\DeleteAction::make()->label('Usuń'),
            ])
            ->toolbarActions([
                Actions\BulkActionGroup::make([
                    Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateIcon(Heroicon::OutlinedBars3)
            ->emptyStateHeading('Brak własnych pozycji menu')
            ->emptyStateDescription('Strony z opcją „Pokaż w menu” są w menu bez tego. Dodaj tu katalog, kategorię, produkt albo adres zewnętrzny.')
            ->defaultSort('sort');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMenuItems::route('/'),
            'create' => CreateMenuItem::route('/create'),
            'edit' => EditMenuItem::route('/{record}/edit'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->hasAnyRole(['admin', 'super-admin']) ?? false;
    }

    /**
     * Where an entry shows, in the words of the menu preview (the shared enum says "Header"/"Footer").
     *
     * @return array<string, string>
     */
    public static function locationOptions(): array
    {
        return [
            MenuLocation::HEADER->value => 'Nagłówek (góra strony)',
            MenuLocation::FOOTER->value => 'Stopka (dół strony)',
            MenuLocation::BOTH->value => 'Nagłówek i stopka',
        ];
    }

    /**
     * The kind of target as a short word for the list badge; no query - it reads the pointer only.
     */
    private static function targetType(MenuItem $item): string
    {
        $pointer = $item->pointer();

        if ($pointer === null || ! $pointer->isKnown()) {
            return 'Własny adres';
        }

        return Str::ucfirst(LinkTargetSearch::typeName($pointer->type));
    }

    /**
     * Why the entry does not show up on the website, or null when it does. The same classification the
     * public menu uses (LinkResolver), so the list and the site cannot disagree.
     */
    public static function targetReason(MenuItem $item): ?string
    {
        $organization = TenantFeature::currentTenant();
        $pointer = $item->pointer();

        if ($pointer !== null && $pointer->isKnown()) {
            if ($organization === null) {
                return 'brak kontekstu firmy';
            }

            $resolution = app(LinkResolver::class)->resolve($pointer, $organization);

            return $resolution->isOk() ? null : ($resolution->reason ?? 'cel jest niedostępny');
        }

        $href = app(LinkResolver::class)->hrefFor($item->url, $item->url_ref, $organization);

        return $href === null || $href === '#' ? 'brak poprawnego adresu' : null;
    }

    private static function targetState(MenuItem $item): string
    {
        $reason = static::targetReason($item);

        if ($reason !== null) {
            return 'Niedostępny: '.$reason;
        }

        $organization = TenantFeature::currentTenant();
        $pointer = $item->pointer();

        if ($pointer !== null && $pointer->isKnown() && $organization !== null) {
            return (string) app(LinkResolver::class)->resolve($pointer, $organization)->path;
        }

        return (string) $item->url;
    }
}
