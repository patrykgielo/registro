<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Cart;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The end of a cart: `retention.carts_days` days after the customer last used it (`carts.updated_at`).
 */
class DeleteExpiredCarts extends Command
{
    protected $signature = 'carts:delete-expired';

    protected $description = 'Delete carts the customer has not used for 7 days';

    public function handle(): int
    {
        $cutoff = now()->subDays((int) config('retention.carts_days'));
        $deleted = 0;

        Cart::active()
            ->where('updated_at', '<', $cutoff)
            ->select('id')
            ->chunkById(100, function ($carts) use ($cutoff, &$deleted): void {
                foreach ($carts as $cart) {
                    // By key and with the condition repeated: the customer may have used the cart since it was read,
                    // and one DELETE over the whole table would lock every cart in it under MySQL.
                    $deleted += Cart::active()
                        ->whereKey($cart->id)
                        ->where('updated_at', '<', $cutoff)
                        ->delete();
                }
            });

        if ($deleted > 0) {
            Log::info('Deleted expired carts', ['count' => $deleted, 'cutoff' => $cutoff->toDateTimeString()]);
        }

        $this->info("Deleted {$deleted} expired carts.");

        return self::SUCCESS;
    }
}
