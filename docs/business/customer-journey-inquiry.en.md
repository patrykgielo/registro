# Customer Journey — Inquiry (price_on_request)

**For customers:** some products don't have a fixed public price — instead of
a "Buy" button, customers see "Ask for a price" and submit a short form. The
business owner is notified by email and follows up manually; there's no
automated quote or payment in this path.

Applies to any `Service` with `price_on_request = true`. This flag can only
be set on `ServiceType::ItemRental` services —
`HasRentalBehavior::bootHasRentalBehavior()` forces `price_on_request = false`
on create/update for any service where `service_type !== ItemRental`.

## Flow

```mermaid
flowchart TD
    A["Product page\n/wypozyczalnia/{category}/{product} or /uslugi/{slug}"] --> B{price_on_request?}
    B -- No --> C["Normal flow — see\nCustomer Journey: Rental"]
    B -- Yes --> D["Price hidden, calendar hidden\n'Zapytaj o cenę' button shown"]
    D --> E["Click → Alpine.js modal opens"]
    E --> F["Modal fields:\nname (required), email (required),\nphone (optional), message (optional)"]
    F --> G["POST /uslugi/{slug}/zapytaj\nthrottle: 5 req/min"]
    G --> H["ServiceInquiryController::store()\nvalidates + resolves recipient"]
    H --> I["InquiryNotification\nShouldQueue + ShouldBeUnique"]
    I --> J["Recipient: checkout.inquiry_email setting\n(fallback: email.from_address)"]
    J --> K["Modal shows:\n'Dziękujemy! Skontaktujemy się z Tobą wkrótce.'"]
```

Route name: `service.inquiry`. Controller: `ServiceInquiryController::store`.
`InquiryNotification` is `ShouldQueue + ShouldBeUnique` (dedup by service +
notifiable), queue `emails`, standard `mail` channel (not the tenant's
`EmailService` channel used elsewhere).

In the catalogue, the product tile shows "Price on request" ("Cena na zapytanie")
instead of a price for any inquiry-only item.

Such a product cannot be ordered through the cart. If the owner turns on "Cena do
potwierdzenia" (price to be confirmed), or deactivates the product, while a customer already
has it in the cart, the cart marks that item as one to remove before ordering. The same
request, with the product's name, appears when the customer tries to place the order. The
other items stay. The "Cena za dzień" (price per day) field is required in the panel with
this option too; 0 is fine, because the customer never sees that amount.

**No follow-up automation exists.** There is no confirmation email to the
customer, no CRM ticket, no SLA tracking — the tenant owner receives one
email and handles the rest manually outside the system.

## Key files

`app/Http/Controllers/ServiceInquiryController.php`, `app/Notifications/InquiryNotification.php`,
`app/Models/Service.php` (`HasRentalBehavior` trait).
