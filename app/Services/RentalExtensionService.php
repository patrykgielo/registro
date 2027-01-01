<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ExtensionRequestStatus;
use App\Exceptions\RentalUnavailableException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemExtensionRequest;
use App\Models\Service;
use App\Models\User;
use App\Notifications\RentalExtensionApprovedNotification;
use App\Notifications\RentalExtensionRejectedNotification;
use App\Notifications\RentalExtensionRequestedNotification;
use App\Support\TenantFeature;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RentalExtensionService
{
    private const EXTENDABLE_STATUSES = ['paid', 'confirmed', 'in_progress'];

    public function __construct(
        protected RentalAvailabilityService $availabilityService
    ) {}

    /**
     * Check if a customer can request an extension for this item.
     */
    public function canRequestExtension(Order $order, OrderItem $item): bool
    {
        if (! in_array($order->status, self::EXTENDABLE_STATUSES, true)) {
            return false;
        }

        if ($item->end_date === null) {
            return false;
        }

        // Block if a pending request already exists for this item
        if ($item->extensionRequests()->pending()->exists()) {
            return false;
        }

        return true;
    }

    /**
     * Check available quantity for the extension window (end_date+1 → requestedEndDate).
     * The current item naturally does NOT overlap this window (end_date < end_date+1).
     *
     * $forUpdate = true makes the underlying rentals/order_items count queries
     * locking reads (see RentalAvailabilityService::getAvailableQuantity()'s
     * docblock for why this — not just locking the Service row — is what
     * actually closes the race). Callers on write paths (requestExtension(),
     * approve()) MUST pass true AND already hold a Service::lockForUpdate()
     * lock on the same row before calling this.
     *
     * $locationId (Faza 4 krok 4.5, kontrakt-dostepnosci.md — "the ninth call
     * site, the one that gets skipped") was, until this change, the one
     * getAvailableQuantity() caller with no location parameter of its own —
     * an extension could silently claim a unit from a DIFFERENT location than
     * the one the original item was booked against. Both callers below pass
     * $item->location_id: the item being extended already carries its own
     * assignment (set at checkout time by CartService::convertToOrder()), so
     * there is nothing else to resolve it from — same "read it off the row"
     * pattern as CartService::updateQuantity().
     */
    public function checkAvailabilityForExtension(OrderItem $item, Carbon $requestedEndDate, bool $forUpdate = false, ?int $locationId = null): int
    {
        $service = $item->service;

        if ($service === null) {
            return 0;
        }

        $extensionStart = $item->end_date->copy()->addDay();
        $requestedEndDate = $this->calendarDay($requestedEndDate);

        return $this->availabilityService->getAvailableQuantity($service, $extensionStart, $requestedEndDate, forUpdate: $forUpdate, locationId: $locationId);
    }

    /**
     * Days added by moving the item's end date to the given one. The only place that counts them, so
     * the availability check and the stored request cannot disagree.
     */
    public function additionalDays(OrderItem $item, Carbon $requestedEndDate): int
    {
        return (int) $item->end_date->diffInDays($this->calendarDay($requestedEndDate));
    }

    /**
     * The day as written, at midnight in the application time zone. Converting an offset value to the
     * application time zone instead would move it to another day or leave a fraction of one.
     */
    private function calendarDay(Carbon $date): Carbon
    {
        return Carbon::parse($date->toDateString());
    }

    /**
     * Calculate the additional cost for the extension period.
     */
    public function calculateAdditionalAmount(OrderItem $item, int $additionalDays): float
    {
        $service = $item->service;

        if ($service === null) {
            return 0.0;
        }

        $pricing = $this->availabilityService->calculatePricing($service, $additionalDays, $item->quantity);

        return (float) $pricing['total'];
    }

    /**
     * Submit an extension request for a given order item.
     *
     * @throws RentalUnavailableException
     */
    public function requestExtension(
        OrderItem $item,
        User $user,
        Carbon $requestedEndDate,
        ?string $notes
    ): OrderItemExtensionRequest {
        $requestedEndDate = $this->calendarDay($requestedEndDate);

        return DB::transaction(function () use ($item, $user, $requestedEndDate, $notes) {
            // Lock item row to prevent concurrent submissions (eager-load order to avoid lazy load inside lock)
            $item = OrderItem::with('order')->where('id', $item->id)->lockForUpdate()->first();

            if ($item->extensionRequests()->pending()->exists()) {
                throw new RentalUnavailableException('Istnieje już oczekujący wniosek o przedłużenie dla tej pozycji.');
            }

            // Lock the Service row too — concurrent requestExtension()/approve() calls for
            // the same service queue here, matching RentalAvailabilityService::createHold().
            $service = Service::lockForUpdate()->findOrFail($item->service_id);

            $available = $this->checkAvailabilityForExtension($item, $requestedEndDate, forUpdate: true, locationId: $item->location_id);

            if ($available < $item->quantity) {
                throw new RentalUnavailableException('Wybrany sprzęt nie jest dostępny w podanym terminie.');
            }

            $additionalDays = $this->additionalDays($item, $requestedEndDate);
            $additionalAmount = $this->calculateAdditionalAmount($item, $additionalDays);

            $request = OrderItemExtensionRequest::create([
                'organization_id' => $item->order->organization_id,
                'order_id' => $item->order_id,
                'order_item_id' => $item->id,
                'requested_by_user_id' => $user->id,
                'status' => ExtensionRequestStatus::Pending,
                'original_end_date' => $item->end_date,
                'requested_end_date' => $requestedEndDate,
                'additional_days' => $additionalDays,
                'additional_amount' => $additionalAmount,
                'customer_notes' => $notes,
            ]);

            // Notify tenant admin
            $tenant = TenantFeature::currentTenant();
            if ($tenant && $tenant->owner_id) {
                $owner = User::find($tenant->owner_id);
                if ($owner) {
                    $owner->notify(new RentalExtensionRequestedNotification($request));
                }
            }

            return $request;
        });
    }

    /**
     * Approve an extension request, updating the order item and totals.
     *
     * @throws RentalUnavailableException
     */
    public function approve(OrderItemExtensionRequest $extensionRequest, User $admin): void
    {
        DB::transaction(function () use ($extensionRequest, $admin) {
            $tenant = TenantFeature::currentTenant();
            if ($tenant !== null && $tenant->id !== $extensionRequest->organization_id) {
                abort(403);
            }

            // Lock order: OrderItem BEFORE OrderItemExtensionRequest, matching
            // requestExtension()'s convention above. order_item_id is read off the
            // still-unlocked $extensionRequest parameter first — it never changes
            // after creation, so this is safe without a lock.
            //
            // Why this order matters: the old order (request → item) deadlocks when
            // two admins concurrently approve two DIFFERENT pending requests for the
            // SAME OrderItem. TxA locks request-A, TxB locks request-B (different rows,
            // both succeed), then TxA locks the item (succeeds) while TxB blocks waiting
            // on that same item lock. TxA then reaches the auto-reject-competing-requests
            // query below, which tries to lock request-B — but TxB already holds that row
            // while blocked on the item lock TxA holds. Circular wait → deadlock. Locking
            // the item first serialises both approve() calls on the item lock before
            // either can touch a request row, closing the cycle.
            $item = OrderItem::where('id', $extensionRequest->order_item_id)->lockForUpdate()->first();

            $extensionRequest = OrderItemExtensionRequest::where('id', $extensionRequest->id)->lockForUpdate()->first();

            if ($extensionRequest->status !== ExtensionRequestStatus::Pending) {
                throw new \RuntimeException('Wniosek nie jest już oczekujący.');
            }

            // Lock the Service row too — matches RentalAvailabilityService::createHold()'s
            // pattern and requestExtension() above. Without this, the forUpdate: true count
            // queries below still close the race on their own (see getAvailableQuantity()'s
            // docblock), but locking the Service row here also serialises this approve()
            // against a concurrent requestExtension()/approve() for the SAME service.
            Service::lockForUpdate()->findOrFail($item->service_id);

            // Re-validate availability (state may have changed)
            $available = $this->checkAvailabilityForExtension($item, $extensionRequest->requested_end_date, forUpdate: true, locationId: $item->location_id);

            if ($available < $item->quantity) {
                throw new RentalUnavailableException('Sprzęt nie jest już dostępny w podanym terminie. Wniosek nie może zostać zatwierdzony.');
            }

            // Update item
            $item->update([
                'end_date' => $extensionRequest->requested_end_date,
                'rental_days' => $item->rental_days + $extensionRequest->additional_days,
                'total_price' => $item->total_price + $extensionRequest->additional_amount,
            ]);

            // Update order totals — total_amount/subtotal are normally immutable on Order;
            // this is the sanctioned escape hatch (see Order::applyFinancialAdjustment()).
            // Re-fetch with a row lock (matches Przelewy24Service::handleWebhook()'s pattern)
            // instead of reusing the lazy-loaded $extensionRequest->order: without this, two
            // approve() calls for different items on the same order can both read the same
            // starting subtotal/total_amount and the second save silently overwrites the
            // first's increment (lost update).
            $order = Order::where('id', $extensionRequest->order_id)->lockForUpdate()->first();
            $order->applyFinancialAdjustment(
                ['subtotal' => (float) $extensionRequest->additional_amount, 'total_amount' => (float) $extensionRequest->additional_amount],
                'rental_extension_approved'
            );

            // Mark as approved
            $extensionRequest->update([
                'status' => ExtensionRequestStatus::Approved,
                'approved_by_user_id' => $admin->id,
                'approved_at' => now(),
            ]);

            // Auto-reject any other pending requests for the same item
            OrderItemExtensionRequest::where('order_item_id', $item->id)
                ->where('id', '!=', $extensionRequest->id)
                ->pending()
                ->update([
                    'status' => ExtensionRequestStatus::Rejected,
                    'rejection_reason' => 'Automatycznie odrzucone — zatwierdzone inne przedłużenie.',
                ]);

            // Notify customer
            $customer = $extensionRequest->requestedBy;
            if ($customer) {
                $customer->notify(new RentalExtensionApprovedNotification($extensionRequest));
            }
        });
    }

    /**
     * Closes the open requests of an order that has just been cancelled. The customer gets the
     * message about the order, not a second one about the extension.
     */
    public function closeForCancelledOrder(Order $order): void
    {
        OrderItemExtensionRequest::withoutGlobalScope('organization')
            ->where('order_id', $order->id)
            ->pending()
            ->update([
                'status' => ExtensionRequestStatus::Rejected,
                'rejection_reason' => 'Automatycznie odrzucone — zamówienie anulowane.',
            ]);
    }

    /**
     * Reject an extension request.
     */
    public function reject(OrderItemExtensionRequest $extensionRequest, User $admin, string $reason): void
    {
        DB::transaction(function () use ($extensionRequest, $admin, $reason) {
            $tenant = TenantFeature::currentTenant();
            if ($tenant !== null && $tenant->id !== $extensionRequest->organization_id) {
                abort(403);
            }

            $extensionRequest = OrderItemExtensionRequest::where('id', $extensionRequest->id)->lockForUpdate()->first();

            if ($extensionRequest->status !== ExtensionRequestStatus::Pending) {
                throw new \RuntimeException('Wniosek nie jest już oczekujący.');
            }

            $extensionRequest->update([
                'status' => ExtensionRequestStatus::Rejected,
                'approved_by_user_id' => $admin->id,
                'rejection_reason' => $reason,
            ]);

            // Notify customer
            $customer = $extensionRequest->requestedBy;
            if ($customer) {
                $customer->notify(new RentalExtensionRejectedNotification($extensionRequest));
            }
        });
    }
}
