<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\CartItemOwnershipException;
use App\Exceptions\PickupLocationRequiredException;
use App\Exceptions\RentalUnavailableException;
use App\Http\Requests\Cart\AddToCartRequest;
use App\Models\CartItem;
use App\Models\Service;
use App\Services\Cart\CartService;
use App\Support\Cart\CartPriceChanges;
use App\Support\LocationContext;
use App\Support\TenantFeature;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CartController extends Controller
{
    public function __construct(protected CartService $cart) {}

    /**
     * Display the current user's cart.
     */
    public function show(Request $request, LocationContext $locations): View
    {
        $org = TenantFeature::currentTenant();

        abort_unless($org !== null, 404);

        $cart = $this->cart->getOrCreateCart($org, auth()->user());

        CartPriceChanges::remember($this->cart->refreshPrices($cart));
        $priceChanges = CartPriceChanges::toShow($cart);
        $closedBranch = $this->cart->closedBranch($cart);
        $lineProblems = $this->cart->lineProblems($cart);
        $branchChoices = $closedBranch === null ? collect() : $locations->activeLocations();
        $depositTotal = $this->cart->depositTotal($cart->items);

        return view('cart.show', compact('branchChoices', 'cart', 'closedBranch', 'depositTotal', 'lineProblems', 'priceChanges'));
    }

    /**
     * Add a rental service item to the cart.
     */
    public function add(AddToCartRequest $request): RedirectResponse
    {
        $org = TenantFeature::currentTenant();

        abort_unless($org !== null, 404);

        $service = Service::findOrFail($request->service_id);
        $cart = $this->cart->getOrCreateCart($org, auth()->user(), recordActivity: true);

        try {
            $this->cart->addItem(
                $cart,
                $service,
                Carbon::parse($request->start_date),
                Carbon::parse($request->end_date),
                (int) $request->quantity
            );
        } catch (RentalUnavailableException $e) {
            // Dedicated 'availability' error bag — kept OUT of the default bag
            // ($errors->any()/$errors->all()) on purpose. This is normal business
            // reality (equipment already booked), not a failed submission, so it
            // must not render inside the generic "Wystąpiły błędy" panel — see
            // resources/views/layouts/app.blade.php and app/docs/features/cart-order-system.md.
            // A hidden product's page answers 404, so "back" would swallow the message.
            $redirect = $e->concernsHiddenProduct() ? redirect()->route('cart.show') : redirect()->back();

            return $redirect->withErrors($e->messages(), 'availability');
        } catch (PickupLocationRequiredException) {
            return redirect()->route('cart.show')->with('info', __('cart.branch_closed.not_added'));
        }

        return redirect()->back()->with('success', __('flash.cart.added'));
    }

    /**
     * Remove an item from the cart.
     */
    public function remove(Request $request, CartItem $item): RedirectResponse
    {
        $org = TenantFeature::currentTenant();

        abort_unless($org !== null, 404);

        $cart = $this->cart->getOrCreateCart($org, auth()->user(), recordActivity: true);

        try {
            $this->cart->removeItem($cart, $item);
        } catch (CartItemOwnershipException) {
            abort(403);
        }

        return redirect()->route('cart.show');
    }

    /**
     * Update the quantity of a cart item.
     */
    public function updateQuantity(Request $request, CartItem $item): RedirectResponse
    {
        $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:'.AddToCartRequest::MAX_QUANTITY],
        ]);

        $org = TenantFeature::currentTenant();

        abort_unless($org !== null, 404);

        $cart = $this->cart->getOrCreateCart($org, auth()->user(), recordActivity: true);

        // updateQuantity() also stores the current price; asked first, so that a change of it does not go unsaid.
        CartPriceChanges::remember($this->cart->refreshPrices($cart));

        try {
            $this->cart->updateQuantity($cart, $item, (int) $request->quantity);
        } catch (CartItemOwnershipException) {
            abort(403);
        } catch (RentalUnavailableException $e) {
            // See add() above — same dedicated 'availability' bag, same reasoning.
            return redirect()->back()->withErrors($e->messages(), 'availability');
        } catch (PickupLocationRequiredException) {
            return redirect()->route('cart.show')->with('info', __('cart.branch_closed.not_increased'));
        }

        return redirect()->route('cart.show');
    }
}
