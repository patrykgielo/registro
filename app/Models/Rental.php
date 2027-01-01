<?php

namespace App\Models;

use App\Actions\Inventory\ClosedBranchGuard;
use App\Enums\RentalStatus;
use App\Events\RentalCancelled;
use App\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Rental extends Model
{
    use BelongsToOrganization, HasFactory;

    protected $fillable = [
        'organization_id',
        'service_id',
        'location_id',
        'customer_id',
        'quantity',
        'start_date',
        'end_date',
        'pricing_unit',
        'unit_price_at_booking',
        'total_price',
        'deposit_amount',
        'status',
        'notes',
        'cancellation_reason',
        'held_until',
        // Contact info snapshot
        'first_name',
        'last_name',
        'email',
        'phone',
        // Invoice data
        'invoice_requested',
        'invoice_company_name',
        'invoice_nip',
        'invoice_street',
        'invoice_street_number',
        'invoice_postal_code',
        'invoice_city',
        // Status timestamps are NOT fillable — set automatically in booted()
        // via status transition detection. See: static::updating() below.
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'quantity' => 'integer',
        'unit_price_at_booking' => 'decimal:2',
        'total_price' => 'decimal:2',
        'deposit_amount' => 'decimal:2',
        'invoice_requested' => 'boolean',
        'confirmed_at' => 'datetime',
        'picked_up_at' => 'datetime',
        'returned_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'held_until' => 'datetime',
        'status' => RentalStatus::class,
    ];

    protected static function booted(): void
    {
        static::updating(function (Rental $rental) {
            if ($rental->isDirty('status')) {
                match ($rental->status) {
                    RentalStatus::Confirmed => $rental->confirmed_at = now(),
                    RentalStatus::Active => $rental->picked_up_at = now(),
                    RentalStatus::Returned => $rental->returned_at = now(),
                    RentalStatus::Cancelled => $rental->cancelled_at = now(),
                    default => null,
                };
            }
        });

        static::updated(function (Rental $rental) {
            if ($rental->wasChanged('status') && $rental->status === RentalStatus::Cancelled) {
                event(new RentalCancelled($rental, $rental->cancellation_reason ?? ''));
            }
        });
    }

    /** A rental entering a branch needs the branch to be open. */
    public function save(array $options = [])
    {
        if (! $this->entersBranch()) {
            return parent::save($options);
        }

        return DB::transaction(function () use ($options) {
            ClosedBranchGuard::lockOpenBranch($this->service_id, $this->location_id);

            return parent::save($options);
        });
    }

    /**
     * New, moved to another branch, or a finished or cancelled one brought back to life. Editing
     * the rest of an old rental of a closed branch stays possible.
     */
    private function entersBranch(): bool
    {
        if ($this->location_id === null) {
            return false;
        }

        if (! $this->exists || $this->isDirty('location_id')) {
            return true;
        }

        return $this->isDirty('status')
            && $this->status->blocksAvailability()
            && ! $this->getOriginal('status')?->blocksAvailability();
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * Faza 4 krok 4.8 (plan-wdrozenia.md) — nullable, and stays nullable
     * forever (kontrakt-dostepnosci.md). ALREADY read by
     * RentalAvailabilityService::getAvailableQuantity() whenever a $locationId
     * is passed — no call site passes one yet (Faza 4.4+ wires the nine of
     * them). What is left to do is start passing it, NOT to wire the read.
     *
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    // Scopes
    public function scopeStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    public function scopePending($query)
    {
        return $query->where('status', RentalStatus::Pending);
    }

    public function scopeConfirmed($query)
    {
        return $query->where('status', RentalStatus::Confirmed);
    }

    public function scopeActive($query)
    {
        return $query->where('status', RentalStatus::Active);
    }

    public function scopeReturned($query)
    {
        return $query->where('status', RentalStatus::Returned);
    }

    public function scopeCancelled($query)
    {
        return $query->where('status', RentalStatus::Cancelled);
    }

    public function scopeHeld($query)
    {
        return $query->where('status', RentalStatus::Held);
    }

    public function scopeExpired($query)
    {
        return $query->where('status', RentalStatus::Expired);
    }

    public function scopeUpcoming($query)
    {
        return $query->whereIn('status', [RentalStatus::Pending, RentalStatus::Confirmed])
            ->where('start_date', '>=', now()->toDateString())
            ->orderBy('start_date');
    }

    public function scopeOverdue($query)
    {
        return $query->where('status', RentalStatus::Active)
            ->where('end_date', '<', now()->toDateString());
    }

    // Accessors
    public function getDurationDaysAttribute(): int
    {
        return (int) $this->start_date->diffInDays($this->end_date) + 1;
    }

    public function getIsOverdueAttribute(): bool
    {
        return $this->status === RentalStatus::Active && $this->end_date->isPast();
    }

    public function getCustomerNameAttribute(): string
    {
        if ($this->first_name || $this->last_name) {
            return trim("{$this->first_name} {$this->last_name}");
        }

        return $this->customer?->name ?? '';
    }
}
