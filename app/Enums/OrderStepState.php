<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderStepState: string
{
    case Done = 'done';
    case Now = 'now';
    case Later = 'later';
    /** The order was cancelled on this step. */
    case Stopped = 'stopped';
    /** Never reached, because the order was cancelled earlier. */
    case Dropped = 'dropped';
}
