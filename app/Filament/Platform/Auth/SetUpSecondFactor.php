<?php

declare(strict_types=1);

namespace App\Filament\Platform\Auth;

use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Filament's set-up page under the name the rest of the panel uses.
 */
class SetUpSecondFactor extends SetUpRequiredMultiFactorAuthentication
{
    #[Unexposed]
    public function getTitle(): string|Htmlable
    {
        return __('platform.set_up.heading');
    }

    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        return __('platform.set_up.heading');
    }

    #[Unexposed]
    public function getSubheading(): string|Htmlable|null
    {
        return __('platform.set_up.subheading');
    }
}
