<?php

declare(strict_types=1);

namespace App\Enums;

/** The two sides of an order: who acts on a step, and who reads about it. */
enum OrderParty: string
{
    case Customer = 'customer';
    case Company = 'company';
}
