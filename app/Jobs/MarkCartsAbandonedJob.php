<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Cart;
use App\Services\Analytics\AnalyticsEventDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Statistics only: counts a break of 30 minutes in using a cart, once per break. The cart itself stays as it is and
 * waits for the customer (owner decision, 2026-12-31); its end is `carts:delete-expired`.
 *
 * `abandoned_at` = when the last break was counted. A later use moves `updated_at` past it, so the next break counts.
 */
class MarkCartsAbandonedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(AnalyticsEventDispatcher $dispatcher): void
    {
        $cutoff = now()->subMinutes(30);

        $this->uncountedBreaks($cutoff)
            // Sum of units, not row count — see CheckoutController::show()'s
            // 'checkout.started' for why this field must mean the same thing across the
            // whole checkout funnel (checkout.started / cart.abandoned / order.completed).
            ->withSum('items', 'quantity')
            ->chunkById(100, function ($carts) use ($dispatcher, $cutoff): void {
                foreach ($carts as $cart) {
                    // One conditional UPDATE, not $cart->update(): the batch was read earlier, and since then the
                    // customer may have used this cart or turned it into an order. toBase(), because an Eloquent
                    // update also writes `updated_at`, and that would restart the cart's 7 days.
                    $counted = $this->uncountedBreaks($cutoff)
                        ->whereKey($cart->id)
                        ->toBase()
                        ->update(['abandoned_at' => now()]);

                    if ($counted === 0) {
                        continue;
                    }

                    $dispatcher->trackForCart($cart, 'cart.abandoned', [
                        'cart_id' => $cart->id,
                        // (int) cast: MySQL's PDO driver returns SUM() over an
                        // integer column as a numeric STRING (DECIMAL result
                        // type), unlike SQLite — left uncast, item_count would
                        // json_encode as a JSON string ("3") instead of a
                        // number (3) in analytics_events.properties.
                        'item_count' => (int) ($cart->items_sum_quantity ?? 0),
                        'checkout_started' => $cart->checkout_started_at !== null,
                        'last_step' => $cart->last_checkout_step,
                    ]);
                }
            });
    }

    /** @return Builder<Cart> */
    private function uncountedBreaks(Carbon $cutoff): Builder
    {
        return Cart::active()
            ->where('updated_at', '<', $cutoff)
            // <= : used again within the second in which the previous break was counted.
            ->where(fn (Builder $query) => $query
                ->whereNull('abandoned_at')
                ->orWhereColumn('abandoned_at', '<=', 'updated_at'));
    }
}
