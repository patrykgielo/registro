<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Backstops the "every tenant keeps at least one location, and exactly one
 * primary" invariant (app/docs/features/lokalizacje/tryb-jednooddzialowy.md)
 * at the model layer — see App\Observers\LocationObserver::deleting().
 *
 * The panel offers no delete (a branch is closed instead), so this is for
 * code: tinker, a console command, a seeder.
 */
class LocationCannotBeDeletedException extends RuntimeException {}
