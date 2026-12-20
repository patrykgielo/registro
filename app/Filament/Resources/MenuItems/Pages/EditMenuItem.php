<?php

declare(strict_types=1);

namespace App\Filament\Resources\MenuItems\Pages;

use App\Filament\Resources\MenuItems\MenuItemResource;
use App\Filament\Traits\StaysOnPageAfterSave;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditMenuItem extends EditRecord
{
    use StaysOnPageAfterSave;

    protected static string $resource = MenuItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->label('Usuń'),
        ];
    }

    /**
     * The pointer field is left out of the saved data when it is empty (that is what keeps an untouched
     * block unchanged inside a Builder, which rewrites its whole JSON). Here it is a COLUMN: an omitted key
     * would keep the old pointer, which wins over the new address at render time. Empty means NULL.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['url_ref'] ??= null;

        return $data;
    }
}
