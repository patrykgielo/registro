<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The amount the customer confirmed is not what the cart costs now, so no order is created.
 */
class CartTotalChangedException extends RuntimeException
{
    public static function make(): self
    {
        return new self('The cart total differs from the amount the customer confirmed.');
    }
}
