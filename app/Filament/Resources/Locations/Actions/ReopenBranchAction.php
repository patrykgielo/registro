<?php

declare(strict_types=1);

namespace App\Filament\Resources\Locations\Actions;

use App\Actions\Inventory\CloseBranch;
use App\Models\Location;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;

/**
 * "Otwórz ponownie": the same question and the same answer on the list, the edit page and the
 * closing page.
 */
final class ReopenBranchAction
{
    public static function make(): Action
    {
        return Action::make('reopen')
            ->label('Otwórz ponownie')
            ->icon('heroicon-o-lock-open')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(fn (Location $record): string => "Otworzyć ponownie: {$record->name}?")
            ->modalDescription('Oddział wróci na listę wyłączony i pusty. Aby przyjmował zamówienia, włącz „Aktywna” i dodaj sprzęt.')
            ->visible(fn (Location $record): bool => $record->isClosed())
            ->action(function (Location $record): void {
                $reopened = app(CloseBranch::class)->reopen(Filament::auth()->user(), $record);
                $record->refresh();

                if (! $reopened) {
                    return;
                }

                Notification::make()
                    ->success()
                    ->title("Oddział {$record->name} otwarty ponownie")
                    ->body('Jest wyłączony i pusty. Aby przyjmował zamówienia, włącz „Aktywna” w edycji oddziału i dodaj sprzęt.')
                    ->send();
            });
    }
}
