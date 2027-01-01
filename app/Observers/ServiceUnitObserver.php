<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\ServiceUnitStatus;
use App\Models\Service;
use App\Models\ServiceUnit;
use Illuminate\Support\Facades\DB;

/**
 * Faza 3 krok 3.2 (app/docs/features/lokalizacje/model-danych.md,
 * kontrakt-dostepnosci.md) — keeps the Faza 2 anchor in sync with the
 * physical egzemplarze that back it:
 *
 *     service_location_stocks.quantity
 *         = COUNT(service_units WHERE service_id = S AND location_id = L
 *                                 AND status = 'available')
 *
 * Fires on every create/update/delete of a ServiceUnit and recalculates
 * WITHIN THE SAME TRANSACTION as the triggering write (DB::transaction()
 * either starts one or, if the caller is already inside one, becomes a
 * savepoint — either way the anchor update commits or rolls back atomically
 * with the unit change that caused it).
 *
 * On update, BOTH the unit's old and new (service_id, location_id) pair are
 * recalculated when either `location_id` or `status` changed — a transfer
 * or a status flip can move a unit OUT of one anchor's count and INTO
 * another's (or simply out of/into the 'available' set at the same
 * location). Recalculating only the new pair would leave the old location's
 * anchor permanently overstated by one unit it no longer has.
 *
 * A quantity somebody TYPED for a branch without units is turned into
 * unnumbered units before the COUNT above may overwrite it: in created() for
 * the first unit added there, in updating() for the first unit moved there.
 * "Typed" is recognised by a quantity without units, so that state must never
 * be visible for any other reason: ServiceUnit::save() (for a move) and
 * ServiceUnit::delete() put the write and its recalculation in one
 * transaction.
 *
 * Deliberately mirrors Service::recalculateQuantityTotal()'s own SUM-based
 * "recompute the whole thing", not an incremental +1/-1 — the established
 * pattern in this codebase for anchor mirrors, and immune to drift from a
 * missed edge case (bulk status change, direct DB::table() write bypassing
 * this observer, etc. always self-heals on the next unit save that touches
 * that pair).
 *
 * A move and a deletion lock the product row themselves, before the stock
 * rows (ClickUp 123k99d4uyw). The `insertOrIgnore` below is safe there: any
 * other recalculation of this product takes a shared lock on the product row
 * (foreign key check) before it touches a stock row, so it waits for us first.
 *
 * WARNING for anyone touching a unit's `status`/`location_id` from inside a
 * LONGER transaction that holds `Service::lockForUpdate()` (rental-availability.md,
 * kontrakt-dostepnosci.md Zasada 4): DON'T. `updated()` below re-triggers
 * `insertOrIgnore` on `service_location_stocks` whenever either field
 * changes — the exact S-lock-under-lockForUpdate deadlock generator Zasada 4
 * keeps materialization out of the lock path to avoid. Today this never
 * happens by construction: Invariant A ("egzemplarz wypożyczony pozostaje
 * available") means issue/return never change status or location_id, so
 * this observer never fires on the availability hot path at all — only on
 * created() and on a genuine transfer/status-flip from the panel. If a future step (e.g. issuing/returning from
 * the panel) ever needs to flip status/location_id inside a lock-held
 * transaction, materialize the anchor FIRST via
 * App\Actions\Inventory\SyncServiceLocationStock::forService(), before
 * entering the lock — do not rely on this observer to do it safely mid-lock.
 *
 * Since closing a branch exists, ServiceUnit::save() itself takes that product
 * lock for every write that changes stock: a new unit, a move, any change of
 * status, retiring included (ClosedBranchGuard). MoveBranchEquipment moves many
 * units under it. That is safe only because the
 * product lock comes FIRST, before any stock row: another writer of the same
 * product waits there before it can hold anything we need.
 *
 * `is_active` on service_location_stocks is DELIBERATELY left untouched by
 * this observer. It is an operator toggle for "does this location stock
 * this product AT ALL" and is not read by any logic today
 * (model-danych.md's own "Zaimplementowane w Fazie 2" section says so
 * explicitly). A branch whose units are ALL temporarily in `maintenance`
 * would have quantity=0 through this observer already — which correctly
 * communicates "zero available right now" — without also claiming the
 * location doesn't carry the product at all. Conflating "temporarily empty"
 * with "not stocked here" would be a real behavioural change for whatever
 * future code eventually reads is_active (out of this phase's scope), not a
 * neutral no-op — so it is left alone, on purpose.
 */
class ServiceUnitObserver
{
    public function created(ServiceUnit $unit): void
    {
        DB::transaction(function () use ($unit) {
            $this->materializePlaceholdersForFirstUnit($unit);
            $this->recalculateAnchor($unit->organization_id, $unit->service_id, $unit->location_id);
        });
    }

    public function updating(ServiceUnit $unit): void
    {
        if (! $unit->isDirty('location_id')) {
            return;
        }

        DB::transaction(function () use ($unit) {
            $this->materializeTypedQuantityBeforeMove($unit);
        });
    }

    /**
     * Locks the product before the unit disappears, for the reasons given in
     * materializeTypedQuantityBeforeMove().
     */
    public function deleting(ServiceUnit $unit): void
    {
        $this->lockService($unit);
    }

    public function updated(ServiceUnit $unit): void
    {
        if (! $unit->wasChanged('location_id') && ! $unit->wasChanged('status')) {
            return;
        }

        DB::transaction(function () use ($unit) {
            $this->recalculateAnchor($unit->organization_id, $unit->service_id, $unit->location_id);

            $originalLocationId = (int) $unit->getOriginal('location_id');

            if ($unit->wasChanged('location_id') && $originalLocationId !== (int) $unit->location_id) {
                $this->recalculateAnchor($unit->organization_id, $unit->service_id, $originalLocationId);
            }
        });
    }

    public function deleted(ServiceUnit $unit): void
    {
        DB::transaction(function () use ($unit) {
            $this->recalculateAnchor($unit->organization_id, $unit->service_id, $unit->location_id);
        });
    }

    /**
     * ClickUp 123k99cvc54: an admin who typed "5" into ServiceResource's
     * "Ilość w magazynie" field (routed by RouteQuantityFieldToPrimaryLocationStock
     * into service_location_stocks.quantity, with NO ServiceUnit rows behind
     * it) and later adds their first physical egzemplarz was silently
     * losing 4 of those 5 the moment recalculateAnchor()'s COUNT() ran —
     * the anchor dropped straight to 1 (the single unit just created),
     * clobbering a number that came from a completely different writer.
     *
     * Fires ONLY for the genuinely first-ever ServiceUnit of a (service,
     * location) pair (checked by TOTAL count, any status — this is about
     * "was this pair ever unit-tracked before", not "was it ever
     * available") — and ONLY when a service_location_stocks row already
     * existed for that pair with a quantity higher than what the unit(s)
     * created so far account for. Backfills the difference as UNNUMBERED
     * placeholder units (identifier/inventory_number both null — Faza 3's
     * own product decision that a unit number is optional, model-danych.md)
     * so the available count comes out exactly where it was before this
     * unit existed, regardless of whether the triggering unit itself is
     * Available (counts toward the total already) or was created directly
     * in maintenance/retired (does not — the full previous quantity is
     * then backfilled as placeholders, none of which is this one).
     *
     * No stock row at all (a service that has never been routed through the
     * single-quantity field, or a location that has never carried this
     * service) means there is nothing to preserve — recalculateAnchor()
     * below materializes a fresh 0 row and counts up from there, unchanged
     * from before this fix.
     *
     * The product is already locked by ServiceUnit::save() (ClosedBranchGuard),
     * so the insertOrIgnore below cannot meet another one of this product (see
     * the class docblock).
     *
     * **Concurrency (code review 2026-09-19, ClickUp 123k99cvc54 follow-up):**
     * everything below the anchor-row `lockForUpdate()` is a locking read on
     * purpose. Two units created near-simultaneously for the SAME (service,
     * location) pair could otherwise BOTH see `totalUnitsAtPair === 1` and
     * BOTH independently backfill the full previous quantity — inflating the
     * unit count (and, transiently, the anchor) well beyond what should
     * exist. Locking the anchor row FIRST serializes the two transactions on
     * that row; the second one blocks until the first commits. Per
     * rental-availability.md Zasada 3 ("REPEATABLE READ nie resetuje
     * snapshotu dla zwykłych odczytów — dopiero blokujące zapytania
     * zliczające zamykają wyścig"), simply WAITING on an unrelated lock does
     * NOT refresh a plain SELECT's snapshot — the total-units COUNT below is
     * therefore ALSO `lockForUpdate()`, not just the anchor row read, so the
     * second transaction (once unblocked) counts the FIRST transaction's now
     * -committed unit and correctly sees `totalUnitsAtPair > 1`, bailing out
     * without a second backfill round. The anchor row is guaranteed to exist
     * before the lock is taken (`insertOrIgnore`, itself outside any lock —
     * same Zasada 4 discipline as recalculateAnchor()'s own) — `SELECT ...
     * FOR UPDATE` on a row that does not exist yet takes no lock at all,
     * which would leave this exact race open for a pair whose anchor has
     * never been touched before.
     *
     * Since ServiceUnit::save() locks the product first, two units of one
     * product no longer reach this point together. The locking reads below stay
     * as a second line, for a unit written without that method.
     *
     * **Lock order against a customer's order** (the cart locks `services`
     * first, then the stock row): creating follows it through the lock above,
     * moving and deleting through lockService(). ServiceUnitMoveRaceTest
     * measures them next to a checkout.
     */
    private function materializePlaceholdersForFirstUnit(ServiceUnit $unit): void
    {
        DB::table('service_location_stocks')->insertOrIgnore([[
            'organization_id' => $unit->organization_id,
            'service_id' => $unit->service_id,
            'location_id' => $unit->location_id,
            'quantity' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]]);

        $lockedRow = DB::table('service_location_stocks')
            ->where('organization_id', $unit->organization_id)
            ->where('service_id', $unit->service_id)
            ->where('location_id', $unit->location_id)
            ->lockForUpdate()
            ->first();

        $totalUnitsAtPair = ServiceUnit::withoutGlobalScope('organization')
            ->where('service_id', $unit->service_id)
            ->where('location_id', $unit->location_id)
            ->lockForUpdate()
            ->count();

        if ($totalUnitsAtPair !== 1) {
            // Not the first unit ever registered for this pair — either an
            // earlier unit already reconciled the anchor with reality, or a
            // concurrent transaction (see docblock above) already claimed
            // "first" and has since committed.
            return;
        }

        $previousQuantity = (int) ($lockedRow->quantity ?? 0);

        if ($previousQuantity <= 0) {
            return;
        }

        // $unit->status can be null here despite the column's NOT NULL
        // DEFAULT 'available' (create_service_units_table.php): Eloquent's
        // create() only merges the attributes it was GIVEN plus the new
        // primary key — it never round-trips the DB's own default back into
        // the in-memory model unless something explicitly refreshes it. A
        // caller that omits 'status' entirely (relying on the column
        // default, same as ServiceUnitObserverTest's own fixtures) would
        // otherwise crash here. Falls back to what the DB default actually
        // means, not an arbitrary guess.
        $status = $unit->status ?? ServiceUnitStatus::Available;
        $accountedFor = $status->countsTowardStock() ? 1 : 0;
        $missing = $previousQuantity - $accountedFor;

        if ($missing <= 0) {
            return;
        }

        ServiceUnit::insertUnnumbered($unit->organization_id, $unit->service_id, $unit->location_id, $missing);
    }

    /**
     * ClickUp 123k99d4uyw: the same loss as above, reached by MOVING a unit
     * into a branch that carries a typed quantity and no units. `updated()`
     * then counts only the moved unit and overwrites the typed number.
     *
     * A moved unit arrives from another branch, so it comes on top of the
     * typed quantity (5 typed + 2 moved = 7). A created unit is one of the
     * typed ones (5 stays 5). Hence the FULL quantity is backfilled here.
     *
     * Concurrency (tests/Concurrency/ServiceUnitMoveRaceTest.php, MySQL). The
     * product row is locked before the unit is written, and
     * ServiceUnit::save() holds it until the recalculation in `updated()` is
     * committed. Moves and deletions of one product therefore run one after
     * another:
     *
     * - of two units moved in together, one backfills and the other then finds
     *   units there;
     * - while the last unit is leaving a branch, that branch has no units and
     *   still its old quantity. A unit moved in at that moment would take that
     *   number for a typed one and add a unit that does not exist.
     *
     * The product FIRST, the stock rows after it: the cart's order
     * (kontrakt-dostepnosci.md, "Po dodaniu kotwicy"). In the opposite order
     * the database cancels a customer's order that meets the move.
     *
     * No `insertOrIgnore` of the stock row here: no row means nobody typed a
     * quantity.
     *
     * LIMIT (ClickUp 123k99d4uyd): recalculateAnchor() counts with a plain
     * SELECT. A caller that opens its own transaction and reads anything in it
     * BEFORE moving the unit works on an older snapshot and may store a count
     * that misses a concurrent change. MoveBranchEquipment moves many units in one
     * transaction safely only because its first statement locks the product.
     */
    private function materializeTypedQuantityBeforeMove(ServiceUnit $unit): void
    {
        $this->lockService($unit);

        $typedQuantity = (int) DB::table('service_location_stocks')
            ->where('organization_id', $unit->organization_id)
            ->where('service_id', $unit->service_id)
            ->where('location_id', $unit->location_id)
            ->lockForUpdate()
            ->value('quantity');

        if ($typedQuantity <= 0) {
            return;
        }

        $unitsAtTarget = ServiceUnit::withoutGlobalScope('organization')
            ->where('service_id', $unit->service_id)
            ->where('location_id', $unit->location_id)
            ->lockForUpdate()
            ->count();

        if ($unitsAtTarget > 0) {
            // The quantity is already a count of units, not a typed number.
            return;
        }

        ServiceUnit::insertUnnumbered($unit->organization_id, $unit->service_id, $unit->location_id, $typedQuantity);
    }

    private function lockService(ServiceUnit $unit): void
    {
        DB::table('services')->where('id', $unit->service_id)->lockForUpdate()->value('id');
    }

    private function recalculateAnchor(int $organizationId, int $serviceId, int $locationId): void
    {
        // Materialize the anchor row if it does not exist yet (e.g. a unit
        // created for a location the "Stany magazynowe" tab has never been
        // opened for). insertOrIgnore, not an upsert-with-count, so a
        // concurrent SyncServiceLocationStock materialization never races
        // this UPDATE below into an inconsistent quantity — kontrakt-
        // dostepnosci.md Zasada 4 keeps materialization out of any lock
        // path; this observer never takes one either.
        DB::table('service_location_stocks')->insertOrIgnore([[
            'organization_id' => $organizationId,
            'service_id' => $serviceId,
            'location_id' => $locationId,
            'quantity' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]]);

        $count = ServiceUnit::withoutGlobalScope('organization')
            ->where('service_id', $serviceId)
            ->where('location_id', $locationId)
            ->where('status', ServiceUnitStatus::Available->value)
            ->count();

        DB::table('service_location_stocks')
            ->where('service_id', $serviceId)
            ->where('location_id', $locationId)
            ->update(['quantity' => $count, 'updated_at' => now()]);

        Service::withoutGlobalScope('organization')->find($serviceId)?->recalculateQuantityTotal();
    }
}
