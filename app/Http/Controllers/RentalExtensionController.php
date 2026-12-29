<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\RentalUnavailableException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\RentalExtensionService;
use App\Support\Settings\SettingsManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class RentalExtensionController extends Controller
{
    public function __construct(
        protected RentalExtensionService $extensionService,
        protected SettingsManager $settings
    ) {}

    public function checkAvailability(Request $request, Order $order, OrderItem $orderItem): JsonResponse
    {
        abort_unless($this->settings->isRentalExtensionEnabled(), 404);

        $org = $request->attributes->get('tenant');
        abort_unless($org !== null, 404);
        abort_unless($order->user_id === auth()->id() && $order->organization_id === $org->id, 403);
        abort_unless($orderItem->order_id === $order->id, 403);
        abort_unless(in_array($order->status, ['paid', 'confirmed', 'in_progress'], true), 422);

        $request->validate([
            'new_end_date' => $this->newEndDateRules($orderItem),
        ]);

        $requestedEndDate = Carbon::parse($request->input('new_end_date'))->startOfDay();

        $additionalDays = $this->extensionService->additionalDays($orderItem, $requestedEndDate);
        // Faza 4 krok 4.5 follow-up (kontrakt-dostepnosci.md) — this endpoint was the
        // THIRD caller of checkAvailabilityForExtension(), missed when the other two
        // (RentalExtensionService::requestExtension()/approve()) were wired. Without
        // locationId: here it silently fell back to the null/global branch — a false
        // "can_extend: false" whenever the GLOBAL pool was exhausted in some OTHER
        // location while the item's own location still had a free unit, with nothing
        // to debug (no exception, no log). Same "read it off the row" source as the
        // other two callers.
        $available = $this->extensionService->checkAvailabilityForExtension($orderItem, $requestedEndDate, locationId: $orderItem->location_id);
        $canExtend = $available >= $orderItem->quantity
            && $this->extensionService->canRequestExtension($order, $orderItem);

        $estimatedAmount = $canExtend
            ? $this->extensionService->calculateAdditionalAmount($orderItem, $additionalDays)
            : 0.0;

        return response()->json([
            'available' => $available,
            'additional_days' => $additionalDays,
            'estimated_amount' => $estimatedAmount,
            'can_extend' => $canExtend,
        ]);
    }

    public function store(Request $request, Order $order, OrderItem $orderItem): RedirectResponse
    {
        abort_unless($this->settings->isRentalExtensionEnabled(), 404);

        $org = $request->attributes->get('tenant');
        abort_unless($org !== null, 404);
        abort_unless($order->user_id === auth()->id() && $order->organization_id === $org->id, 403);
        abort_unless($orderItem->order_id === $order->id, 403);
        abort_unless(in_array($order->status, ['paid', 'confirmed', 'in_progress'], true), 422);

        $validated = $request->validate([
            'new_end_date' => $this->newEndDateRules($orderItem),
            'customer_notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->extensionService->requestExtension(
                $orderItem,
                auth()->user(),
                Carbon::parse($validated['new_end_date'])->startOfDay(),
                $validated['customer_notes'] ?? null
            );

            return redirect()
                ->route('orders.show', $order)
                ->with('success', __('Wniosek o przedłużenie został złożony. Poczekaj na potwierdzenie od wypożyczalni.'));
        } catch (RentalUnavailableException $e) {
            return back()->withErrors(['new_end_date' => $e->getMessage()]);
        }
    }

    /**
     * A plain calendar day: a time of day or a time zone offset would change the number of days charged.
     *
     * @return list<string>
     */
    private function newEndDateRules(OrderItem $orderItem): array
    {
        return [
            'bail',
            'required',
            'date_format:Y-m-d',
            'after:'.$orderItem->end_date->toDateString(),
            'before:'.now()->addYears(2)->toDateString(),
        ];
    }
}
