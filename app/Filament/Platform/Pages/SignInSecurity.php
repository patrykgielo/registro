<?php

declare(strict_types=1);

namespace App\Filament\Platform\Pages;

use App\Support\Auth\PlatformAppAuthentication;
use Filament\Pages\Page;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

/**
 * New recovery codes and a new phone, from the user menu.
 *
 * Not Filament's own profile page: that one edits a `name` column this schema does not have.
 * RequireSecondFactor keeps it behind the code, which matters here: Filament lets the password
 * alone generate new recovery codes.
 */
class SignInSecurity extends Page
{
    protected static ?string $slug = 'logowanie';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole('super-admin') ?? false;
    }

    public function getTitle(): string|Htmlable
    {
        return __('platform.sign_in_security.title');
    }

    public function content(Schema $schema): Schema
    {
        $provider = PlatformAppAuthentication::make();

        return $schema->components([
            Section::make(__('platform.sign_in_security.phone_heading'))
                ->description(__('platform.sign_in_security.phone_description'))
                ->schema([
                    Group::make($provider->getManagementSchemaComponents())
                        ->statePath($provider->getId()),
                ]),
        ]);
    }
}
