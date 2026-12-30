<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Cart;
use App\Services\Analytics\AnalyticsEventDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class MarkCartsAbandonedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(AnalyticsEventDispatcher $dispatcher): void
    {
        $cutoff = now()->subMinutes(30);

        Cart::active()
            // Sum of units, not row count — see CheckoutController::show()'s
            // 'checkout.started' for why this field must mean the same thing across the
            // whole checkout funnel (checkout.started / cart.abandoned / order.completed).
            ->withSum('items', 'quantity')
            ->where('updated_at', '<', $cutoff)
            ->chunkById(100, function ($carts) use ($dispatcher, $cutoff): void {
                foreach ($carts as $cart) {
                    // One conditional UPDATE, not $cart->update(): the batch was read earlier, and since then the
                    // customer may have used this cart or turned it into an order. `active_slot` is set by hand
                    // because a query-builder update skips the model's saving hook.
                    $marked = Cart::active()
                        ->whereKey($cart->id)
                        ->where('updated_at', '<', $cutoff)
                        ->update(['status' => 'abandoned', 'active_slot' => null, 'abandoned_at' => now()]);

                    if ($marked === 0) {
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
}
