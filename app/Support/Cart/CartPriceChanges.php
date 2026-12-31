<?php

declare(strict_types=1);

namespace App\Support\Cart;

use App\Models\Cart;
use App\Models\CartItem;

/**
 * Tells the customer about prices replaced by CartService::refreshPrices(). The stored price is already the current
 * one by then, so the old amount stays in the session until the order is placed: the cart and the checkout both show it,
 * also after a reload or after another line was changed.
 *
 * Amounts are kept per piece: the customer may change the quantity in between.
 */
final class CartPriceChanges
{
    private const SESSION_KEY = 'cart_price_changes';

    /**
     * The older amount wins: it is the one the customer saw first.
     *
     * @param  array<int, float>  $previousPerPiece  by cart line id
     */
    public static function remember(array $previousPerPiece): void
    {
        if ($previousPerPiece !== []) {
            session([self::SESSION_KEY => session(self::SESSION_KEY, []) + $previousPerPiece]);
        }
    }

    /**
     * The previous total of each line whose price differs from the remembered one, for its present quantity.
     *
     * @return array<int, float> by cart line id
     */
    public static function toShow(Cart $cart): array
    {
        $previous = session(self::SESSION_KEY, []);

        return $cart->items
            ->filter(fn (CartItem $item): bool => isset($previous[$item->id]))
            ->mapWithKeys(fn (CartItem $item): array => [$item->id => round($previous[$item->id] * $item->quantity, 2)])
            ->reject(fn (float $total, int $id): bool => $total === round((float) $cart->items->find($id)->total_price, 2))
            ->all();
    }

    public static function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }
}
