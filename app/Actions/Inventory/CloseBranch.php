<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\Exceptions\BranchClosingException;
use App\Models\Location;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The branch itself: pause new orders, close, open again. The equipment is MoveBranchEquipment's.
 *
 * Closed = closed_at set and switched off. The row stays, so history keeps its name.
 */
final class CloseBranch
{
    /**
     * Only an admin of the branch's own company (or the platform's super-admin).
     */
    public static function authorize(User $actor, Location $branch): void
    {
        $allowed = $actor->hasRole('super-admin')
            || ($actor->hasRole('admin') && $actor->organizations()->whereKey($branch->organization_id)->exists());

        if (! $allowed) {
            throw new AuthorizationException;
        }
    }

    /**
     * Why this branch cannot be closed at all until something else changes, or null.
     */
    public static function structuralBlocker(Location $branch): ?string
    {
        if (! self::hasOtherOpenBranch($branch)) {
            return 'To jedyny oddział firmy, więc nie można go zamknąć.';
        }

        if ($branch->isPrimary()) {
            return 'Oddziału głównego nie zamkniesz, dopóki nie wybierzesz innego głównego.';
        }

        if ($branch->is_active && $branch->isOnlyActiveLocationForOrganization()) {
            return 'To jedyny aktywny oddział. Ostatniego aktywnego nie zamkniesz. Najpierw włącz albo dodaj inny.';
        }

        return null;
    }

    public static function hasOtherOpenBranch(Location $branch): bool
    {
        return Location::withoutGlobalScope('organization')
            ->where('organization_id', $branch->organization_id)
            ->whereKeyNot($branch->getKey())
            ->whereNull('closed_at')
            ->exists();
    }

    /**
     * What has to hold before equipment is decided about and before the branch closes.
     */
    public static function assertReadyForDecisions(Location $branch): void
    {
        if ($branch->isClosed()) {
            throw new BranchClosingException('Ten oddział jest już zamknięty.');
        }

        if ($branch->isPrimary()) {
            throw new BranchClosingException((string) self::structuralBlocker($branch));
        }

        if ($branch->is_active) {
            throw new BranchClosingException('Najpierw wstrzymaj nowe zamówienia w tym oddziale.');
        }

        $matters = BranchOpenMatters::of($branch);

        if ($matters->any()) {
            throw new BranchClosingException($matters->describe().'.');
        }
    }

    public function pause(User $actor, Location $branch): void
    {
        self::authorize($actor, $branch);

        $current = $this->query($branch)->firstOrFail();

        if ($current->isClosed() || ! $current->is_active) {
            return;
        }

        if (($blocker = self::structuralBlocker($current)) !== null) {
            throw new BranchClosingException($blocker);
        }

        $current->update(['is_active' => false]);
    }

    /**
     * @return bool false when the branch was closed already
     */
    public function close(User $actor, Location $branch): bool
    {
        self::authorize($actor, $branch);

        return DB::transaction(function () use ($branch): bool {
            // The first statement of the transaction. A plain read before it would fix an older
            // snapshot, and the counting below would miss what committed while we waited. Nothing
            // else is locked here: whoever writes into the branch holds the product first.
            $locked = $this->query($branch)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                return false;
            }

            self::assertReadyForDecisions($locked);

            $left = BranchEquipment::of($locked)->count();

            if ($left > 0) {
                throw new BranchClosingException("Oddział nie jest pusty. Sprzęt do decyzji: {$left}.");
            }

            $locked->forceFill(['closed_at' => now()])->save();

            return true;
        });
    }

    /**
     * The branch comes back switched off and empty.
     *
     * @return bool false when the branch was not closed
     */
    public function reopen(User $actor, Location $branch): bool
    {
        self::authorize($actor, $branch);

        return DB::transaction(function () use ($branch): bool {
            $locked = $this->query($branch)->lockForUpdate()->firstOrFail();

            if (! $locked->isClosed()) {
                return false;
            }

            $locked->forceFill(['closed_at' => null])->save();

            return true;
        });
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Location> */
    private function query(Location $branch): \Illuminate\Database\Eloquent\Builder
    {
        return Location::withoutGlobalScope('organization')
            ->where('organization_id', $branch->organization_id)
            ->whereKey($branch->getKey());
    }
}
