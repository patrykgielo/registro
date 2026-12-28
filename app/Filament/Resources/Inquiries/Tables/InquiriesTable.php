<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inquiries\Tables;

use App\Enums\InquiryStatus;
use App\Filament\Resources\Inquiries\InquiryResource;
use App\Models\Inquiry;
use Carbon\CarbonInterface;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class InquiriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (InquiryStatus $state): string => $state->label())
                    ->color(fn (InquiryStatus $state): string => $state->color()),

                TextColumn::make('name')
                    ->label('Klient')
                    ->description(fn (Inquiry $record): string => $record->email)
                    ->searchable(['name', 'email']),

                TextColumn::make('service_name')
                    ->label('Sprzęt')
                    ->placeholder('Nie wskazano')
                    ->searchable(),

                TextColumn::make('dates')
                    ->label('Termin')
                    ->state(fn (Inquiry $record): ?string => $record->datesLabel())
                    ->placeholder('—'),

                TextColumn::make('created_at')
                    ->label('Wpłynęło')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),

                TextColumn::make('waiting')
                    ->label('Czeka')
                    ->state(fn (Inquiry $record): string => $record->status === InquiryStatus::Closed
                        ? 'zamknięte'
                        : $record->created_at->locale('pl')->diffForHumans(['syntax' => CarbonInterface::DIFF_ABSOLUTE]))
                    ->color(fn (Inquiry $record): ?string => self::isOverdue($record) ? 'danger' : null)
                    ->weight(fn (Inquiry $record): ?string => self::isOverdue($record) ? 'bold' : null),
            ])
            ->filters([
                SelectFilter::make('service_id')
                    ->label('Sprzęt')
                    ->options(fn (): array => InquiryResource::getEloquentQuery()
                        ->whereNotNull('service_id')
                        ->distinct()
                        ->pluck('service_name', 'service_id')
                        ->all()),
            ])
            ->recordActions([
                ViewAction::make()->label('Otwórz'),
            ])
            ->toolbarActions([])
            ->emptyStateHeading('Brak zapytań')
            ->emptyStateDescription('Zapytania wysłane przez klientów ze strony produktu pojawią się tutaj.')
            ->emptyStateIcon('heroicon-o-chat-bubble-left-right');
    }

    private static function isOverdue(Inquiry $record): bool
    {
        return $record->status !== InquiryStatus::Closed && $record->created_at->lt(now()->subDay());
    }
}
