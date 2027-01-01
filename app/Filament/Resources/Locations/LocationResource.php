<?php

declare(strict_types=1);

namespace App\Filament\Resources\Locations;

use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Locations\Pages\CloseLocation;
use App\Filament\Resources\Locations\Pages\CreateLocation;
use App\Filament\Resources\Locations\Pages\EditLocation;
use App\Filament\Resources\Locations\Pages\ListLocations;
use App\Filament\Resources\Locations\Schemas\LocationForm;
use App\Filament\Resources\Locations\Tables\LocationsTable;
use App\Models\Location;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Faza 1, krok 1.3 (app/docs/features/lokalizacje/plan-wdrozenia.md). Deliberately
 * has NO `$module` — unlike ServiceAreaResource, the location entity is never
 * behind a feature flag (every tenant has a physical address; see
 * tryb-jednooddzialowy.md). Only `multi_location_stock` (Faza 2+) is gated.
 */
class LocationResource extends BaseResource
{
    protected static ?string $model = Location::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationLabel = 'Lokalizacje';

    protected static ?string $modelLabel = 'lokalizacja';

    protected static ?string $pluralModelLabel = 'lokalizacje';

    protected static string|UnitEnum|null $navigationGroup = 'settings';

    protected static ?int $navigationSort = 35;

    public static function form(Schema $schema): Schema
    {
        return LocationForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LocationsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLocations::route('/'),
            'create' => CreateLocation::route('/create'),
            'edit' => EditLocation::route('/{record}/edit'),
            'close' => CloseLocation::route('/{record}/close'),
        ];
    }

    /**
     * BaseResource::canViewAny() is deny-by-default — a Resource with no
     * override disappears even for super-admin (ServiceAreaResource hit this
     * exact trap, see its own canViewAny() docblock). Same admin/super-admin
     * gate as its `settings` group sibling.
     */
    public static function canViewAny(): bool
    {
        return auth()->user()?->hasAnyRole(['admin', 'super-admin']) ?? false;
    }

    /** No delete anywhere in the panel: a branch is closed (CloseLocation), so history keeps it. */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * A friendly Filament halt in front of the model-layer
     * LocationCannotBeDeactivatedException. Called from
     * EditLocation::handleRecordUpdate() only — a brand new Location being
     * CREATED inactive is deliberately NOT guarded (see
     * App\Observers\LocationObserver::creating()'s own note on why that was
     * tried and reverted: a not-yet-existing row cannot strand an existing
     * customer cart). A normal form Save has no Action to halt, so the
     * caller
     * `throw new \Filament\Support\Exceptions\Halt` itself after this
     * returns true (same pattern EditRental::handleRecordUpdate() already
     * uses for its own availability guard — see that file).
     *
     * $wouldBeActive is the SUBMITTED form value, not $record->is_active
     * (the pre-edit DB value) — using the latter would never catch a genuine
     * deactivation attempt.
     */
    public static function guardDeactivation(Location $record, bool $wouldBeActive): bool
    {
        if ($wouldBeActive || ! $record->isOnlyActiveLocationForOrganization()) {
            return false;
        }

        Notification::make()
            ->title('Nie można dezaktywować ostatniej aktywnej lokalizacji')
            ->body('Każdy tenant musi mieć co najmniej jedną aktywną lokalizację, inaczej klienci z '.
                'istniejącym koszykiem nie będą mogli dokończyć zamówienia. Aby czasowo zamknąć całą '.
                'działalność, użyj statusu organizacji (Platform), nie dezaktywacji ostatniej lokalizacji.')
            ->danger()
            ->send();

        return true;
    }
}
