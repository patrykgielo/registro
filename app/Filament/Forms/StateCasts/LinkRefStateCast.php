<?php

declare(strict_types=1);

namespace App\Filament\Forms\StateCasts;

use App\Support\Cms\LinkRef;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;

/**
 * Lets a Select (whose value is the string `type:id`) sit on a column that stores `{type, id}` JSON.
 *
 * Filament's own Select cast (`OptionStateCast`) turns every non-scalar stored value into `null` on
 * hydration - an array pointer would silently vanish on the first open of the form and be erased on
 * the first save (the "component shape must match the stored shape" rule, `filament-resources.md`).
 * Hydration (`set`): `{type, id}` -> `type:id`. Dehydration (`get`) leaves the string alone; the
 * array is built by the field's `dehydrateStateUsing`, after validation has seen the string.
 */
final class LinkRefStateCast implements StateCast
{
    public function get(mixed $state): mixed
    {
        return is_string($state) && $state !== '' ? $state : null;
    }

    public function set(mixed $state): mixed
    {
        if (is_array($state)) {
            return LinkRef::fromMixed($state)?->key();
        }

        return LinkRef::fromKey($state)?->key();
    }
}
