<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inquiries;

use App\Enums\InquiryStatus;
use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Inquiries\Pages\ListInquiries;
use App\Filament\Resources\Inquiries\Pages\ViewInquiry;
use App\Filament\Resources\Inquiries\Tables\InquiriesTable;
use App\Models\Inquiry;
use App\Support\TenantFeature;
use BackedEnum;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Inquiries come from the storefront only: no create or edit form. Status and the internal note
 * change on the view page.
 */
class InquiryResource extends BaseResource
{
    protected static ?string $model = Inquiry::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $navigationLabel = 'Zapytania';

    protected static ?string $modelLabel = 'zapytanie';

    protected static ?string $pluralModelLabel = 'zapytania';

    protected static string|UnitEnum|null $navigationGroup = 'rentals';

    protected static ?int $navigationSort = 6;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGloballySearchableAttributes(): array
    {
        return [];
    }

    /**
     * "Price on request" products are made in the services resource too, so a company without the
     * rentals module can receive inquiries: either module shows them.
     */
    public static function shouldRegisterNavigation(): bool
    {
        $tenant = TenantFeature::currentTenant();

        return $tenant === null || $tenant->hasModule('rentals') || $tenant->hasModule('services');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('organization_id', TenantFeature::currentTenant()?->id ?? 0);
    }

    public static function table(Table $table): Table
    {
        return InquiriesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInquiries::route('/'),
            'view' => ViewInquiry::route('/{record}'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canViewAny() || TenantFeature::currentTenant() === null) {
            return null;
        }

        $count = static::getEloquentQuery()->where('status', InquiryStatus::New->value)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('inquiries.manage') ?? false;
    }

    public static function canView(Model $record): bool
    {
        return static::canManage($record);
    }

    public static function canDelete(Model $record): bool
    {
        return static::canManage($record);
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canReplicate(Model $record): bool
    {
        return false;
    }

    public static function canRestore(Model $record): bool
    {
        return false;
    }

    public static function canRestoreAny(): bool
    {
        return false;
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    public static function canForceDeleteAny(): bool
    {
        return false;
    }

    public static function canReorder(): bool
    {
        return false;
    }

    private static function canManage(Model $record): bool
    {
        return static::canViewAny()
            && $record->getAttribute('organization_id') === TenantFeature::currentTenant()?->id;
    }
}
