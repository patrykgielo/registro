# Purchase Process (funnel view)

**For customers:** this is the complete path from landing on the site to
receiving a paid, confirmed order — homepage → catalogue → product page →
cart → checkout → Przelewy24 payment → confirmation email. This page is the
"sales funnel" view; for the deeper technical detail on B2C/B2B field
validation see [Customer Journey — Rental](customer-journey-rental.md), and
for cancellation see [Cancellation](customer-journey-cancellation.md).

Applies to `ServiceType::ItemRental` services only. `ServiceType::TimeSlot`
services go through the [booking wizard](customer-journey-booking.md) instead
and never touch cart/checkout/Order.

The entire purchase path sits behind authentication — see
[Guest vs Authenticated](guest-vs-authenticated.md).

## The funnel, step by step

| # | Route | Guard | Description |
|---|-------|-------|-------------|
| 1 | `GET /wypozyczalnia` (on a mixed business also `GET /uslugi`, which lists both kinds of item) | none | Catalogue (`RentalController`/`ServiceController`) |
| 2 | `GET /wypozyczalnia/{category}/{product}` (a product without a category: `GET /wypozyczalnia/produkt/{product}`) | none | Product page — availability calendar, "Add to cart" |
| 3 | `POST /koszyk/dodaj` (`cart.add`) | auth + tenant | Adds item + date range to cart |
| 4 | `GET /koszyk` (`cart.show`) | auth + tenant | Cart review; availability, dates and prices are checked each time it is opened |
| 5 | `GET /koszyk/zamowienie` (`checkout.show`) | auth + tenant | Single-page checkout form; it opens when every line can be ordered. First load stamps `checkout_started_at`, fires `checkout.started` analytics event, pre-fills from user profile |
| 6 | `POST /koszyk/zamowienie` (`checkout.submit`) | auth + tenant, throttle 6/min | `SubmitCheckoutRequest` validates → `CartService::convertToOrder()` (DB transaction, `lockForUpdate` on cart) → registers P24 transaction → fires `checkout.submitted` → redirects to P24 |
| 7 | P24 gateway | external | Customer completes payment on Przelewy24's page |
| 8 | `GET /koszyk/powrot` (`checkout.return`) | auth + tenant | Return page — looks up order by `p24_session_id`; shows success/pending/cancelled/not-found; **no payment action taken here** |
| 9 | `POST /webhooks/przelewy24` (async, server-to-server) | none (excluded from CSRF+auth) | Verifies P24 signature, calls `verify()`, creates `Payment`, transitions order to `paid`, fires `OrderPaid` |
| 10 | `GET /moje-zamowienia/{order}` (`orders.show`) | auth + tenant, ownership enforced | Order detail page |

## How long the cart waits

The cart waits for the customer for **7 days after it was last used**. The time starts again when the customer adds a
product, changes a quantity, removes a line or goes to the checkout. The cart belongs to the account, so after logging out
and in again, also on another device, the customer finds the same products, dates and quantities. After 7 days without
use the cart is emptied.

The cart does not reserve equipment. Only a placed order does.

## What the customer sees on returning to the cart

| What changed | What the customer sees | What the customer does |
|---|---|---|
| The equipment is no longer available for these dates | A message on that line | Removes the line |
| Fewer pieces are available than chosen | The number of available pieces | Reduces the quantity or removes the line |
| The dates have already started | A message on that line | Removes the line and adds the product with new dates |
| The product can no longer be ordered | A message on that line | Removes the line |
| The company changed the price | The current price and the previous amount | Nothing, the current price applies |

While the cart holds a line that cannot be ordered, the way to the checkout is closed. The other lines stay as they are.
Availability is checked once more at the moment the order is placed: if someone else has ordered the equipment in the
meantime, the customer returns to the cart and sees which line it concerns.

The amount is checked in the same way. If it changed while the customer was filling in the form, the order is not placed
yet. The customer returns to the form with the data still filled in, sees the new amount and decides whether to order.

## Full funnel diagram

```mermaid
flowchart LR
    CAT["/wypozyczalnia\nCatalogue"] --> SVC["Product page"]
    SVC --> AUTH{Logged in?}
    AUTH -- No --> LOGIN["Login / Register"]
    LOGIN --> SVC
    AUTH -- Yes --> ADD["Add to cart\nPOST cart.add"]
    ADD --> AVAIL{Available in stock?}
    AVAIL -- No --> ERR_AV["Error: not available\nredirect back"]
    ERR_AV --> SVC
    AVAIL -- OK --> CART_VIEW

    subgraph KOSZYK ["GET /koszyk — Cart"]
        CART_VIEW["Item list, prices, dates"]
        CART_UPD["Change quantity\n(re-check availability)"]
        CART_DEL["Remove item"]
        CART_VIEW --> CART_UPD & CART_DEL
        CART_UPD & CART_DEL --> CART_VIEW
    end

    CART_VIEW -- "Place order" --> CO_EMPTY{Cart empty?}
    CO_EMPTY -- Yes --> CART_VIEW
    CO_EMPTY -- No --> CO_LINES{Can every line\nbe ordered?}
    CO_LINES -- "No: marked lines" --> CART_VIEW
    CO_LINES -- Yes --> CHECKOUT_PAGE

    subgraph FORMULARZ ["GET /koszyk/zamowienie — Single-page checkout (Alpine.js)"]
        CHECKOUT_PAGE["Checkout form\nPre-filled from user profile"]
        CTYPE{Customer type toggle}
        B2C["Natural person (B2C)\nName, PESEL, address\nOptional: invoice + NIP"]
        B2B["Business (B2B)\nCompany name, NIP, REGON, KRS\nSignatory + optional pickup person"]
        CONSENTS["Required consents:\nTerms, RODO, withdrawal-right exclusion\nAll timestamps + IP recorded on order"]
        CHECKOUT_PAGE --> CTYPE
        CTYPE -- natural_person --> B2C
        CTYPE -- business --> B2B
        B2C & B2B --> CONSENTS
    end

    CONSENTS --> SUBMIT["POST /koszyk/zamowienie\nthrottle: 6/min"]
    SUBMIT --> VAL{SubmitCheckoutRequest valid?}
    VAL -- No --> CHECKOUT_PAGE
    VAL -- Yes --> CART_ACT{Cart still active?}
    CART_ACT -- No --> ERR_CART["Generic error, redirect back"]
    ERR_CART --> CHECKOUT_PAGE
    CART_ACT -- Yes --> CONVERT["CartService::convertToOrder()\nDB transaction, lockForUpdate\ncart status → converted"]
    CONVERT --> ORDER_CREATED["Order: pending_payment\nexpires_at = now + 20 min"]
    ORDER_CREATED --> P24_REG["Przelewy24Service::registerTransaction()"]
    P24_REG --> P24_OK{Registered OK?}
    P24_OK -- No --> ERR_P24["Error, redirect back"]
    ERR_P24 --> CHECKOUT_PAGE
    P24_OK -- Yes --> P24_GW["Redirect to Przelewy24 gateway"]

    P24_GW --> RETURN["GET /koszyk/powrot\n?sessionId=ORDER-{id}-{ts}"]
    RETURN --> RET_STATUS{Order status?}
    RET_STATUS -- "paid / confirmed" --> SUCCESS["Payment successful"]
    RET_STATUS -- pending_payment --> PENDING["Awaiting webhook\nauto-refresh every 5s"]
    RET_STATUS -- cancelled --> CANCEL_SCREEN["Order cancelled"]
    PENDING -.->|auto-refresh| RETURN
    SUCCESS --> ORDER_DETAIL["GET /moje-zamowienia/{order}"]

    subgraph WEBHOOK ["POST /webhooks/przelewy24 — async, no-auth, no-csrf"]
        WH_SIG{Signature valid?}
        WH_FIND["Find order by p24_session_id"]
        WH_IDEM{"order.status == paid?"}
        WH_SKIP["Idempotency skip\n(duplicate webhook)"]
        WH_VER["transactions()->verify()"]
        WH_PAY["Payment(status=success)\norder.status → paid, paid_at stamped"]
        WH_EVENT["event(new OrderPaid(order))"]
        WH_NC["OrderPaidNotification → customer"]
        WH_NA["OrderPaidNotification → admin"]

        WH_SIG -- Yes --> WH_FIND
        WH_FIND --> WH_IDEM
        WH_IDEM -- Yes --> WH_SKIP
        WH_IDEM -- No --> WH_VER
        WH_VER --> WH_PAY
        WH_PAY --> WH_EVENT
        WH_EVENT --> WH_NC & WH_NA
    end

    WH_PAY -.->|order.status = paid, DB| RET_STATUS
```

## Order status machine (corrected)

The order status diagrams in the source documents this page was synthesised
from (`checkout-order-flow.md`, `payment-flow.md`) were missing two real
transitions confirmed present in `app/StateMachines/OrderStatusStateMachine.php`.
Both are corrected here:

1. **`in_progress → cancelled`** (exceptional — forced offboarding of a
   closing tenant). Not exposed by the standard Filament "Anuluj" button
   (visible only for `pending_payment`/`paid`/`confirmed`), but a legal
   transition at the state-machine level, reachable via `OrderService::cancel()`
   called directly.
2. **`cancelled → paid`** (reconciliation only, guarded). A genuine P24
   success webhook can arrive after `orders:cleanup-expired` already
   cancelled the order (slow bank/BLIK confirmation racing the TTL cron).
   `validatorForTransition()` requires an existing `Payment(status=success)`
   row before allowing this transition — enforced regardless of caller, not
   just by convention.

```mermaid
stateDiagram-v2
    direction LR

    state "Awaiting payment" as pending_payment
    state "Paid" as paid
    state "Confirmed" as confirmed
    state "In progress" as in_progress
    state "Completed" as completed
    state "Refunded" as refunded
    state "Cancelled" as cancelled

    [*] --> pending_payment : CartService::convertToOrder() [customer]

    pending_payment --> paid : Webhook P24 verify() OK [system]
    pending_payment --> confirmed : Admin confirms (payment at pickup) [admin]
    pending_payment --> cancelled : Customer cancel / Admin cancel / Deadline passed [system]

    paid --> confirmed : Admin confirms in Filament [admin]
    paid --> cancelled : Admin cancels [admin]

    confirmed --> in_progress : Scheduled job — start_date reached [system]
    confirmed --> cancelled : Admin cancels [admin]

    in_progress --> completed : Admin — after item return [admin]
    in_progress --> cancelled : Forced offboarding (exceptional) [admin/system]

    completed --> refunded : Refund request [admin]

    cancelled --> paid : Reconciliation ONLY — requires verified\nPayment row, enforced by validatorForTransition() [system]
    cancelled --> [*]
    refunded --> [*]

    note right of pending_payment
        expires_at = now() + 20 min,
        at pickup until the confirmation deadline
        Blocks availability only while
        expires_at > now()
    end note

    note right of paid
        paid_at stamped
        Event: OrderPaid
        → OrderPaidNotification (customer, admin)
        Blocks availability indefinitely
    end note

    note right of cancelled
        cancelled_at stamped
        Event: OrderCancelled
        → OrderCancelledNotification (customer)
        Releases availability
    end note
```

## Payment at pickup

The customer does not go to the payment gateway. Checkout already shows the date and time by which the rental company has
to confirm. Once the order is placed, the final deadline is in the email and on the order page.

| When the customer orders | Until when the company confirms |
|---|---|
| By 18:00 on the day before pickup | up to 48 hours from the order (the company can set another time), but no later than 20:00 on the day before pickup |
| Later, or on the pickup day | until the branch closes on the pickup day; until 18:00 when the branch has no hours entered or is closed that day |

The company always has at least 2 hours. When an order has different dates, the earliest one counts.

- **The company confirms:** the customer gets an email, the order does not expire and the equipment waits for pickup. The customer pays at pickup.
- **No confirmation in time:** the order is cancelled automatically and the customer gets an email.

## The steps in every email

Every email about an order starts with a box: one sentence says what happens now, and the list below it shows the whole
way. ✓ marks a finished step, → the current one. The box is in the email to the customer and to the rental company, also
when the company has its own email content.

Example, the email to the customer right after an order with payment at pickup:

> **Waiting for the rental company to confirm**<br>
> You will get an answer by email no later than 4 January at 13:01. You do not need to do anything for now.
>
> ✓ Order placed, 2 January<br>
> **→ The rental company confirms the order, by 4 January, 13:01**<br>
> 3\. The equipment is ready for pickup on 7 January. Please bring the exact amount: 1 500,00 zł for the rental plus a deposit of 8 000,00 zł.<br>
> 4\. Return the equipment on 9 January by 16:00

With online payment there is one more step, the payment, after the order is placed, and for the pickup the customer
prepares the deposit only.

- **Form of address:** the Polish emails about an order are polite and impersonal, so the same text suits a person and a company. Content changed by the company stays as it was written, so it is worth keeping the same form there.
- **The amount at pickup** covers only what is still to be paid. Once a payment or the deposit is recorded, it leaves the email.
- **The return hour** is the closing time of the branch on the return day. To show it to the customer, enter the opening hours of the branch. When the branch is closed that day or the items have different return dates, the email gives the dates only.
- **After a cancellation** the email shows the steps that took place and what the order was cancelled before. When the customer already has the equipment, the email reminds them of the return and its date.

Emails to the customer go to the address given
in the order, even when it differs from the address of the account. When many orders within an hour go to an address other
than the one of the account, the checkout asks for the address of the account or to wait an hour.

## Notifications triggered

All queued (`ShouldQueue`) on the `emails` queue.

| Trigger | Notification | Recipients |
|---------|--------------|-----------|
| `OrderAcceptedOffline` event (payment at pickup) | `OrderAcceptedOfflineNotification` | Customer + organisation owner; both see the confirmation deadline |
| `OrderPaid` event | `OrderPaidNotification` | Customer + organisation owner (both `ShouldBeUnique`, 5 min window); not the owner when the order is already confirmed |
| `OrderConfirmed` event | `OrderConfirmedNotification` | Customer |
| `OrderCancelled` event | `OrderCancelledNotification` | Customer |
| `OrderCancelled` event (customer or system cancelled) | `AdminOrderCancelledNotification` | Company owner |

## DEV mode

`FakePaymentController` (`POST /dev/fake-pay`, non-production only) bypasses
the real P24 flow entirely — auto-builds checkout data from the authenticated
user's profile and transitions the order directly to `paid` without firing
`OrderPaid` (no notifications sent in dev).

## Key files

`app/Http/Controllers/CartController.php`, `app/Http/Controllers/CheckoutController.php`,
`app/Http/Controllers/WebhookController.php`, `app/Services/Cart/CartService.php`,
`app/Services/Payment/Przelewy24Service.php`, `app/StateMachines/OrderStatusStateMachine.php`,
`app/Http/Requests/Checkout/SubmitCheckoutRequest.php`.
