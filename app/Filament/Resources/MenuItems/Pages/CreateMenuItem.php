<?php

declare(strict_types=1);

namespace App\Filament\Resources\MenuItems\Pages;

use App\Filament\Resources\MenuItems\MenuItemResource;
use App\Filament\Traits\CreatesAndRedirectsToEdit;
use Filament\Resources\Pages\CreateRecord;

class CreateMenuItem extends CreateRecord
{
    use CreatesAndRedirectsToEdit;

    protected static string $resource = MenuItemResource::class;

    /**
     * Explicit NULL for an empty pointer, same as on edit (see EditMenuItem::mutateFormDataBeforeSave()).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['url_ref'] ??= null;

        return $data;
    }
}
