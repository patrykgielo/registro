<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\Inventory\ClosedBranchGuard;
use App\Enums\ServiceUnitStatus;
use App\Traits\Auditable;
use App\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * The egzemplarz (physical unit) of an item_rental Service — Faza 3,
 * app/docs/features/lokalizacje/model-danych.md. WHERE it lives and whether
 * it is fit for use, never occupancy in a date window (that stays in
 * order_items/rentals — kontrakt-dostepnosci.md Zasada 5). Saving this model
 * (create/update/delete) triggers App\Observers\ServiceUnitObserver, which
 * keeps the Faza 2 anchor (ServiceLocationStock::quantity) and, through it,
 * Service::quantity_total in sync — see that observer's docblock for the
 * full mechanism.
 */
class ServiceUnit extends Model
{
    use Auditable, BelongsToOrganization, HasFactory;

    /**
     * organization_id/service_id never change after creation (same
     * convention as ServiceLocationStock) — enforced below in booted(),
     * mirroring Order's immutable-field guard (.claude/rules/models.md,
     * "Order — Auditable + Immutable Fields"). location_id is deliberately
     * NOT guarded: transferring a unit to another location is a legal
     * operation (Faza 7), unlike re-pointing it at a different service,
     * which would silently overstate the OLD service's quantity_total (the
     * anchor's COUNT would still include a unit that no longer belongs to
     * it) — a real oversell risk, not just a bookkeeping nit. status and
     * identifier/inventory_number are typically assigned later (krok 3.6) —
     * all worth an audit trail.
     */
    protected $auditInclude = [
        'location_id',
        'status',
        'identifier',
        'inventory_number',
        'acquired_at',
        'notes',
    ];

    protected $fillable = [
        'organization_id',
        'service_id',
        'location_id',
        'identifier',
        'inventory_number',
        'status',
        'acquired_at',
        'notes',
    ];

    protected $casts = [
        'status' => ServiceUnitStatus::class,
        'acquired_at' => 'date',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $unit): void {
            foreach (['organization_id', 'service_id'] as $field) {
                if ($unit->isDirty($field)) {
                    throw new \LogicException(
                        "Field '{$field}' is immutable on ServiceUnit and cannot be changed after creation."
                    );
                }
            }
        });
    }

    private const INSERT_CHUNK = 500;

    /**
     * A write that changes stock (a new unit, a moved one, any change of status) runs with the
     * product locked first. Only a write that puts equipment into a branch (new, moved, no longer
     * retired) also needs that branch to be open.
     *
     * Moving and recalculating the stock of both branches is the same transaction. The panel opens
     * none of its own (ADR-016), and a moved unit whose stock is not recalculated yet makes its old
     * branch look like one with a typed quantity (ServiceUnitObserver).
     */
    public function save(array $options = []): bool
    {
        $entersBranch = ! $this->exists
            || $this->isDirty('location_id')
            || ($this->isDirty('status') && $this->status !== ServiceUnitStatus::Retired);

        if (! $entersBranch && ! $this->isDirty('status')) {
            return parent::save($options);
        }

        return DB::transaction(function () use ($entersBranch, $options): bool {
            ClosedBranchGuard::lockProduct($this->service_id);

            if ($this->exists) {
                $this->rereadBranch();
            }

            if ($entersBranch) {
                ClosedBranchGuard::lockOpenBranch($this->service_id, $this->location_id);
            }

            return parent::save($options);
        });
    }

    /**
     * The model may have been loaded before we waited for the product, and the unit moved since.
     * The observer recalculates the branches it reads from here, so they must be today's.
     *
     * @return bool false when the unit no longer exists
     */
    private function rereadBranch(): bool
    {
        $current = DB::table('service_units')->where('id', $this->getKey())->lockForUpdate()->value('location_id');

        if ($current === null) {
            return false;
        }

        if (! $this->isDirty('location_id')) {
            $this->attributes['location_id'] = $current;
        }

        $this->original['location_id'] = $current;

        return true;
    }

    /**
     * Unnumbered available units, standing for a typed quantity. A raw insert, so no observer runs;
     * in chunks, because the quantity field has no upper limit and one statement may bind at most
     * 65535 values on MySQL. The caller holds the product lock and recalculates the stock.
     */
    public static function insertUnnumbered(int $organizationId, int $serviceId, int $locationId, int $count): void
    {
        $now = now();

        $unit = [
            'organization_id' => $organizationId,
            'service_id' => $serviceId,
            'location_id' => $locationId,
            'identifier' => null,
            'inventory_number' => null,
            'status' => ServiceUnitStatus::Available->value,
            'acquired_at' => null,
            'notes' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        for ($left = $count; $left > 0; $left -= self::INSERT_CHUNK) {
            DB::table('service_units')->insert(array_fill(0, min($left, self::INSERT_CHUNK), $unit));
        }
    }

    /**
     * One transaction with the recalculation, and the product locked first, for the reasons given
     * in save(). The unit may have been moved while we waited: the branch it stands in now is the
     * one that loses it, not one set on the model and never saved. It may also be gone already, and
     * then there is nothing to recalculate: the branch may carry a typed quantity by now.
     */
    public function delete(): ?bool
    {
        return DB::transaction(function (): ?bool {
            ClosedBranchGuard::lockProduct($this->service_id);

            if ($this->exists) {
                if (! $this->rereadBranch()) {
                    return false;
                }

                $this->attributes['location_id'] = $this->original['location_id'];
            }

            return parent::delete();
        });
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Used by the Faza 3 krok 3.6/3.7 handover/return Select options
     * (App\Filament\Resources\OrderResource\Support\ServiceUnitAssignmentForms)
     * — `identifier` is the tenant's own mark and the thing staff actually
     * recognise on the equipment, `inventory_number` is the fallback for a
     * unit nobody has labelled yet, and "Egzemplarz #ID" only appears for a
     * unit with neither (both are nullable — model-danych.md).
     */
    public function getDisplayLabelAttribute(): string
    {
        return $this->identifier ?? $this->inventory_number ?? "Egzemplarz #{$this->id}";
    }
}
