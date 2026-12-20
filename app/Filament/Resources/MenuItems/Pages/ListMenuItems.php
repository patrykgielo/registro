<?php

declare(strict_types=1);

namespace App\Filament\Resources\MenuItems\Pages;

use App\Enums\MenuLocation;
use App\Filament\Resources\MenuItems\MenuItemResource;
use App\Services\NavigationService;
use App\Support\TenantFeature;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

class ListMenuItems extends ListRecords
{
    protected static string $resource = MenuItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Nowa pozycja menu'),
        ];
    }

    /**
     * "How the menu looks": the SAME merge the public site uses, so the owner sees pages and menu items
     * interleaved - and what was left out and why - before opening the website.
     */
    public function getSubheading(): string|Htmlable|null
    {
        $tenant = TenantFeature::currentTenant();

        if ($tenant === null) {
            return null;
        }

        $navigation = app(NavigationService::class);

        $menus = [
            'Nagłówek' => $navigation->compose(MenuLocation::HEADER->value, $tenant),
            'Stopka' => $navigation->compose(MenuLocation::FOOTER->value, $tenant),
        ];

        return new HtmlString(view('filament.menu.preview', ['menus' => $menus])->render());
    }
}
