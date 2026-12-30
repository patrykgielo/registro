<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inquiries\Pages;

use App\Enums\InquiryStatus;
use App\Filament\Pages\SystemSettings;
use App\Filament\Resources\Inquiries\InquiryResource;
use App\Support\Inquiries\InquiryRecipient;
use App\Support\TenantFeature;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class ListInquiries extends ListRecords
{
    protected static string $resource = InquiryResource::class;

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Callout::make('Powiadomienia o zapytaniach nie są wysyłane')
                ->description('Nie ustawiono adresu e-mail, na który mają przychodzić. Zapytania zapisują się tutaj.')
                ->warning()
                ->visible(fn (): bool => $this->recipientIsMissing())
                ->actions([
                    Action::make('setRecipient')
                        ->label('Ustaw adres')
                        ->url(fn (): string => SystemSettings::getUrl(['tab' => 'checkout']))
                        ->visible(fn (): bool => SystemSettings::canAccess()),
                ]),
            $this->getTabsContentComponent(),
            EmbeddedTable::make(),
        ]);
    }

    public function getTabs(): array
    {
        $counts = InquiryResource::getEloquentQuery()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->toBase()
            ->pluck('aggregate', 'status');

        $tab = fn (InquiryStatus $status): Tab => Tab::make($status->label())
            ->modifyQueryUsing(fn (Builder $query) => $query->where('status', $status->value));

        return [
            'all' => Tab::make('Wszystkie'),
            'new' => $tab(InquiryStatus::New)->badge((int) ($counts['new'] ?? 0)),
            'in_progress' => $tab(InquiryStatus::InProgress)->badge((int) ($counts['in_progress'] ?? 0)),
            'closed' => $tab(InquiryStatus::Closed),
        ];
    }

    private function recipientIsMissing(): bool
    {
        $tenant = TenantFeature::currentTenant();

        return $tenant !== null && app(InquiryRecipient::class)->for($tenant) === null;
    }
}
