<?php

declare(strict_types=1);

namespace App\Support\Storefront;

/** The one way a tile prints an amount. */
final class Money
{
    /** Polish number style with non-breaking spaces; grosze only when they are not zero. */
    public static function format(float $amount): string
    {
        $number = number_format($amount, 2, ',', "\u{00A0}");

        if (str_ends_with($number, ',00')) {
            $number = substr($number, 0, -3);
        }

        return $number."\u{00A0}".__('common.currency');
    }
}
