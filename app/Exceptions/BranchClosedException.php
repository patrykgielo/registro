<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Something tried to enter a closed branch, or to switch it on again.
 * The message is shown to the panel user.
 */
class BranchClosedException extends RuntimeException
{
    public function __construct(string $message = 'Ten oddział jest zamknięty. Wybierz inny albo otwórz go ponownie.')
    {
        parent::__construct($message);
    }
}
