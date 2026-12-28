<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InquiryStatus;
use App\Support\Inquiries\InquiryEmailCopies;
use App\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A question a customer sent from the storefront.
 *
 * Deliberately not Auditable: the audit log would keep a second copy of the customer's data that
 * outlives the retention period (inquiries:prune).
 */
class Inquiry extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    /**
     * Only what the customer types. Ownership, status and staff fields are set by name.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'message',
        'date_from',
        'date_to',
    ];

    protected function casts(): array
    {
        return [
            'status' => InquiryStatus::class,
            'date_from' => 'date',
            'date_to' => 'date',
            'first_status_change_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** Covers single deletes (the panel). Bulk query deletes call InquiryEmailCopies themselves. */
    protected static function booted(): void
    {
        static::deleted(fn (Inquiry $inquiry) => app(InquiryEmailCopies::class)->delete([$inquiry->id]));
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function firstStatusChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'first_status_changed_by');
    }

    public function changeStatus(InquiryStatus $status, User $by): bool
    {
        if ($this->status === $status) {
            return false;
        }

        if ($this->first_status_change_at === null) {
            $this->first_status_change_at = now();
            $this->first_status_changed_by = $by->id;
        }

        $this->status = $status;
        $this->closed_at = $status === InquiryStatus::Closed ? now() : null;

        return $this->save();
    }

    /** "01.02.2027 – 05.02.2027", a single date, or null when the customer gave none. */
    public function datesLabel(): ?string
    {
        $dates = array_filter([
            $this->date_from?->format('d.m.Y'),
            $this->date_to?->format('d.m.Y'),
        ]);

        return $dates === [] ? null : implode(' – ', array_unique($dates));
    }
}
