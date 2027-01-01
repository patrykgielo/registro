<?php

declare(strict_types=1);

namespace App\Filament\Resources\Locations\Tables;

use App\Filament\Resources\Locations\Actions\ReopenBranchAction;
use App\Filament\Resources\Locations\LocationResource;
use App\Models\Location;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LocationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('photo')
                    ->label('')
                    ->circular()
                    ->defaultImageUrl(url('/images/placeholder.jpg'))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('name')
                    ->label('Nazwa')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->description(fn (Location $record): ?string => $record->closed_at === null
                        ? null
                        : 'Zamknięty '.$record->closed_at->translatedFormat('j F Y')),

                TextColumn::make('city')
                    ->label('Miasto')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('phone')
                    ->label('Telefon')
                    ->toggleable(),

                IconColumn::make('primary_slot')
                    ->label('Główna')
                    ->getStateUsing(fn (Location $record): bool => (int) $record->primary_slot === 1)
                    ->boolean()
                    ->trueIcon('heroicon-s-star')
                    ->falseIcon('heroicon-o-star')
                    ->trueColor('warning')
                    ->falseColor('gray'),

                IconColumn::make('is_active')
                    ->label('Aktywna')
                    ->boolean()
                    ->sortable(),

                TextColumn::make('sort_order')
                    ->label('Kolejność')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label('Utworzono')
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('sort_order')
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Aktywne')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Tylko aktywne')
                    ->falseLabel('Tylko nieaktywne'),

                TernaryFilter::make('closed')
                    ->label('Zamknięte')
                    ->placeholder('Ukryte')
                    ->trueLabel('Tylko zamknięte')
                    ->falseLabel('Razem z otwartymi')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('closed_at'),
                        false: fn (Builder $query): Builder => $query,
                        blank: fn (Builder $query): Builder => $query->whereNull('closed_at'),
                    ),
            ])
            ->recordActions([
                Action::make('promoteToPrimary')
                    ->label('Ustaw jako główną')
                    ->icon('heroicon-o-star')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (Location $record): bool => (int) $record->primary_slot !== 1 && ! $record->isClosed())
                    ->action(function (Location $record): void {
                        Location::promoteToPrimary($record);

                        Notification::make()
                            ->title('Lokalizacja ustawiona jako główna')
                            ->success()
                            ->send();
                    }),

                EditAction::make(),

                Action::make('closeBranch')
                    ->label('Zamknij oddział')
                    ->icon('heroicon-o-lock-closed')
                    ->color('danger')
                    ->url(fn (Location $record): string => LocationResource::getUrl('close', ['record' => $record]))
                    ->visible(fn (Location $record): bool => ! $record->isClosed()),

                ReopenBranchAction::make(),
            ]);
    }
}
