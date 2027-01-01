<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\Exceptions\BranchClosedException;
use Illuminate\Support\Facades\DB;

/**
 * A closed branch receives nothing: no unit, no stock, no rental. Call it inside the transaction
 * that writes; ServiceUnit, ServiceLocationStock and Rental do so in save(). A write that changes
 * stock without putting anything into a branch takes only the product lock, lockProduct().
 *
 * The foreign key does not keep this rule. A write that waits for CloseBranch's lock on the branch
 * passes the key check as soon as the closing commits. The shared lock here reads the committed
 * closed_at, and makes a closing that starts meanwhile wait for the write and count it.
 *
 * Lock order: product, then branch, then stock row (.claude/rules/rental-availability.md).
 */
final class ClosedBranchGuard
{
    public static function lockProduct(int|string|null $serviceId): void
    {
        DB::table('services')->where('id', $serviceId)->lockForUpdate()->value('id');
    }

    public static function lockOpenBranch(int|string|null $serviceId, int|string|null $locationId): void
    {
        if ($locationId === null || $locationId === '') {
            return;
        }

        self::lockProduct($serviceId);

        $closedAt = DB::table('locations')->where('id', $locationId)->sharedLock()->value('closed_at');

        if ($closedAt !== null) {
            throw new BranchClosedException;
        }
    }
}
