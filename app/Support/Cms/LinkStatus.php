<?php

declare(strict_types=1);

namespace App\Support\Cms;

enum LinkStatus: string
{
    /** The target exists for this tenant and is publicly reachable. */
    case Ok = 'ok';

    /** The target exists for this tenant but its public route would answer 404 (unpublished, inactive, expired...). */
    case Hidden = 'hidden';

    /** No such target for this tenant (deleted, or it belongs to another tenant, or the id is bogus). */
    case Missing = 'missing';
}
