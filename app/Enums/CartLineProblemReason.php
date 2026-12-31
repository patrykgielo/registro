<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a cart line cannot be ordered. Any of them keeps the checkout closed (CartService::lineProblems()). */
enum CartLineProblemReason
{
    case NotOrderable;
    case DatesPassed;
    case PriceOutdated;
    case Unavailable;
}
