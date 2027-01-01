<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Exceptions\BranchClosedException;
use Filament\Notifications\Notification;
use Throwable;

/**
 * For panel components that write units, stock or rentals: a branch closed meanwhile is shown as
 * a message, not as an error page. The refusal itself is ClosedBranchGuard's.
 */
trait RefusesClosedBranch
{
    public function exceptionRefusesClosedBranch(Throwable $e, callable $stopPropagation): void
    {
        if (! $e instanceof BranchClosedException) {
            return;
        }

        Notification::make()->danger()->title($e->getMessage())->send();

        $stopPropagation();
    }
}
