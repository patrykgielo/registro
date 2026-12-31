<?php

declare(strict_types=1);

namespace App\Support\Cart;

use App\Enums\CartLineProblemReason;
use App\Models\CartItem;

/**
 * One cart line that cannot be ordered as it is, with the reason.
 */
final readonly class CartLineProblem
{
    /**
     * @param  CartItem  $item  with its `service` loaded
     * @param  int  $requested  Unavailable only: pieces this line and the earlier lines of the cart need together
     * @param  int  $available  Unavailable only: pieces free on these dates
     */
    public function __construct(
        public CartLineProblemReason $reason,
        public CartItem $item,
        public int $requested = 0,
        public int $available = 0,
    ) {}

    /** What the customer reads next to the line in the cart. */
    public function message(): string
    {
        return match ($this->reason) {
            CartLineProblemReason::NotOrderable => __('Tej pozycji nie można teraz zamówić. Usuń ją z koszyka, aby złożyć zamówienie.'),
            CartLineProblemReason::DatesPassed => __('cart.line.dates_passed'),
            CartLineProblemReason::PriceOutdated => __('Cena tej pozycji jest nieaktualna. Usuń ją z koszyka i dodaj ponownie.'),
            CartLineProblemReason::Unavailable => $this->piecesLeft() > 0
                ? __('cart.line.fewer_left', ['available' => $this->piecesLeft()])
                : __('cart.line.unavailable'),
        };
    }

    /** What is left for this line after the earlier lines of the same cart. */
    private function piecesLeft(): int
    {
        return max(0, $this->available - ($this->requested - $this->item->quantity));
    }
}
