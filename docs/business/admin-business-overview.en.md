# Admin Business Overview

**For business owners/staff:** this page is a day-to-day operational guide —
not a Filament architecture doc. It covers the actions an admin or staff
member actually clicks: confirming an order, marking an item picked up,
approving/cancelling an appointment, handling a security deposit, and
managing customer refunds. For the underlying technical detail of each
model's status machine, see [Development → Status Machines](../architecture/status-machines.md).

## Panels

Two Filament panels exist. `/platform` is super-admin only and manages
cross-tenant concerns (organizations, access-fee records, platform-wide
statistics). It opens on the platform's main address, with a password and
a code from the phone. `/admin` is the per-tenant panel where day-to-day business
operations happen — access scoped to the authenticated organization.

Which resources an admin/staff user sees in `/admin` depends on the tenant's
**modules** (`Organization::hasModule($key)` — invisible in nav + 403 on
routes if the module is off for that tenant):

| Module | Resources gated | Default on for |
|--------|-----------------|-----------------|
| `rentals` | Orders, Rentals | Equipment-rental industry; `booking_type: item_rental` or `both` |
| `bookings` | Appointments | Auto-detailing, general-services; `booking_type: time_slot` or `both` |
| `customers` | Customers | Explicit override or industry default |
| `services` | Services | All industries |
| *(none — core)* | Dashboard, System Settings, Maintenance Settings | Always visible |

`Statistics` and `AnalyticsOverview` bypass module gating entirely and rely
only on role checks (admin + super-admin).

## Order processing (the `rentals` module)

This is the core "approve and fulfil a rental" workflow. `OrderResource` at
`/admin`: orders **cannot** be created manually (`canCreate: false` — they
only originate from public checkout) or deleted, and cannot be edited once
terminal (`completed`, `cancelled`, `refunded`).

| Business action | Available when order status is | Result | Customer notified? |
|---|---|---|---|
| Confirm order | `paid`, or `pending_payment` with payment at pickup, before the confirmation deadline | → `confirmed` | Yes — `OrderConfirmedNotification` |
| Record payment (payment at pickup) | `pending_payment` (before the confirmation deadline) or `confirmed`, with no payment recorded yet | → `paid`; an order already confirmed stays `confirmed` | Yes — `OrderPaidNotification` |
| Mark in progress | `confirmed` | → `in_progress` | No |
| Mark completed (item returned) | `in_progress` | → `completed` | No |
| Cancel order | `pending_payment`, `paid`, or `confirmed` | → `cancelled` (requires a reason; a message to the customer can be written separately) | Yes — `OrderCancelledNotification` |
| Process refund | `completed` | → `refunded` (terminal) | No automated notification; manual admin process, no P24 refund API call |

The Filament cancel button intentionally does **not** show for `in_progress`
— that state's cancellation path is reserved for exceptional
forced-offboarding scenarios (e.g. closing a tenant account) and is invoked
programmatically via `OrderService::cancel()` rather than through the
standard row action. See [Cancellation](customer-journey-cancellation.md) for
the full breakdown of who can cancel from where.

### An order paid at pickup

1. Once the order is placed, the equipment is held for the customer and the company gets an email with the confirmation
   deadline. You have 48 hours (set it in System settings, Checkout tab), but no later than 20:00 on the day before pickup.
   The exception: confirm an order for today, or one placed after 18:00 for tomorrow, before the branch closes on the pickup
   day. Enter the opening hours of the branch; without them, or when the branch is closed that day, that deadline is 18:00.
   You always have at least 2 hours.
2. Click "Potwierdź" (confirm). The order no longer expires, the equipment waits for the customer, and the customer gets an
   email. The deadline is also shown on the order list, under the status. Without a confirmation the order is cancelled
   automatically and the equipment goes back on offer. If the branch is closed on the pickup day, the confirmation window
   says so: agree with the customer how they will collect the equipment.
3. When the customer comes, click "Odnotuj wpłatę" (record payment).
4. The "Wydano klientowi" (handed over) button appears once the payment is recorded.

If the customer pays before the order is confirmed, record the payment right away: that stops the expiry too.

### Finding orders on the list

Click the filter icon above the order list, choose the values and apply them.

| Filter | What it shows |
|---|---|
| Oddział (branch) | orders picked up at the chosen branch or with an item standing there, including a switched-off branch |
| Status | orders in one or several chosen statuses, e.g. "Opłacone" (paid) and "Sprzęt u klienta" (equipment with the customer) |
| Od, Do (from, to) | orders placed in the given period |
| Status kaucji (deposit status) | orders with the chosen deposit state |

The branch filter and column appear once the company has at least two branches. The column adds "(zamknięty)" (closed),
"(wyłączony)" (switched off) or "(usunięty)" (deleted) to the name, and shows a dash for an order without a branch. "Oddział odbioru" (pickup
branch) at the top of the order page is described the same way; with one branch left it appears only when the order's own
branch was deleted. The chosen filters are part of the page address, so a
view can be bookmarked.

### Corrected order state diagram (business view)

```mermaid
flowchart TD
    START([Public checkout]) --> PP[pending_payment]

    PP -->|P24 webhook| PAID[paid]
    PP -->|Admin: Anuluj / not confirmed in time| CANCELLED[cancelled]
    PP -->|Admin: Potwierdź\n(payment at pickup)| CONF[confirmed]

    PAID -->|Admin: Potwierdź| CONF
    PAID -->|Admin: Anuluj| CANCELLED

    CONF -->|Admin: Oznacz w toku| IP[in_progress]
    CONF -->|Admin: Anuluj| CANCELLED

    IP -->|Admin: Zakończ| COMP[completed]
    IP -.->|Forced offboarding — exceptional,\nnot exposed in standard UI| CANCELLED
    COMP -.->|manual| REF[refunded]

    CANCELLED -.->|Reconciliation ONLY — requires existing\nPayment(status=success) row| PAID

    subgraph DEPOSIT ["Deposit track — active from 'paid' onward"]
        direction LR
        DP[pending] -->|collect_deposit| DC[collected]
        DC -->|return_deposit| DR[returned]
        DC -->|"forfeit_deposit (requires reason)"| DF[forfeited]
    end

    PAID -.->|deposit lifecycle starts| DP

    PAID -.->|fires OrderPaid event| NP["OrderPaidNotification\nCustomer + Org Owner"]
    CONF -.->|fires OrderConfirmed event| NC["OrderConfirmedNotification\nCustomer"]
    CANCELLED -.->|fires OrderCancelled event| NK["OrderCancelledNotification\nCustomer"]

    style PP fill:#64748b,color:#fff
    style PAID fill:#2563eb,color:#fff
    style CONF fill:#7c3aed,color:#fff
    style IP fill:#d97706,color:#fff
    style COMP fill:#16a34a,color:#fff
    style CANCELLED fill:#dc2626,color:#fff
    style REF fill:#ea580c,color:#fff
```

This corrects the two transitions the original admin-panel diagram was
missing (confirmed against `app/StateMachines/OrderStatusStateMachine.php`):
the dotted `in_progress → cancelled` forced-offboarding path, and the dotted
`cancelled → paid` reconciliation path (guarded — only allowed when a
verified `Payment` record already exists).

## Deposit (kaucja) management

Kept off the invoice total deliberately — it's a returnable security deposit,
never charged through Przelewy24, collected physically at pickup.

| Business action | Requires | Result |
|---|---|---|
| "Pobrano kaucję" | `deposit_status = pending` | → `collected`, timestamp recorded |
| "Zwrócono kaucję" | `deposit_status = collected` | → `returned`, timestamp recorded |
| "Kaucja przepadła" | `deposit_status = collected` | → `forfeited` (irreversible) |
| Partial return | `deposit_status = collected` | → `partial_return` |

## Appointment processing (the `bookings` module)

`AppointmentResource`: admin/staff can view; only admin can edit status.
Inline customer creation is supported directly from the appointment form.

| Business action | Effect | Customer notified? |
|---|---|---|
| Confirm appointment | `pending → confirmed` | SMS only (`APPOINTMENT_CONFIRMED`) — **no email exists for this transition** |
| Cancel appointment | any active status → `cancelled`, no policy restriction for admin | Email + SMS (`AppointmentCancelledNotification`) |
| Mark completed | any active status → `completed`, sets `completed_at` | No |
| Reschedule (change date/time field) | fires `AppointmentRescheduled` | Email + SMS |

`mutateFormDataBeforeSave` validates on every save: if the staff member
lacks the `staff` role, or if the new date/time/staff conflicts with an
existing booking, the save is blocked with a persistent danger notification
(`$this->halt()`) — the form stays open with the invalid data visible so the
admin can correct it.

## Rental processing (the `rentals` module, physical item lifecycle)

`RentalResource`: admin/super-admin only.

| Business action | Available when | Result |
|---|---|---|
| Confirm | `Held` or `Pending` | → `Confirmed` |
| Mark picked up | `Confirmed` | → `Active` |
| Mark returned | `Active` | → `Returned` |
| Cancel | not already `Returned`/`Cancelled`/`Expired` | Requires a reason → `Cancelled` |

Narrow the rental list with the filters "Oddział" (branch, from two branches up), "Status" (several at once) and
"Przedmiot" (item). The "Oddział" column shows a dash when the rental has no branch or the branch was deleted.

All rental state changes are bare `$record->update()` calls — **no events
fire and no customer notifications are sent for any rental admin action.**
Deposit handling for these rows happens through the linked `Order` (see
above), not the `Rental` record itself.

## Branches (Locations)

**Settings → Locations.** Describes the company's physical sites — address, hours, contact
details and photos — and shows them to customers on the website.

Each branch has its own stock, and customers choose a branch in the [contact bar](oferta-na-stronie.md#contact-bar).

### What you fill in, and what the customer sees

| Field in the panel | Where it shows up |
|---|---|
| Name | card heading on the website |
| Code (e.g. `MMZ`) | badge next to the name |
| Street, building, postcode, city | address line on the card |
| Description | paragraph on the card, truncated to 120 characters |
| Opening hours, other hours on selected days | list on the card, "Open until…" and the whole week in the [contact bar](oferta-na-stronie.md#contact-bar) |
| Phone, e-mail | clickable links on the card |
| Premises photo | card header image |
| Gallery | strip of up to 4 thumbnails with a "+N" counter |
| Map location | "Wyznacz trasę" (get directions) button |

A branch has **no page of its own** — it exists only as a card in a grid on a CMS page.

### Three things to remember

**1. Choose which branches the page shows.** In the "Oddziały" section set "Wszystkie aktywne" (all active) and a new branch appears
by itself. With "Wybrane ręcznie" (picked by hand) add it to the list. Sections added earlier are set to "Wybrane ręcznie".

**2. To hide a branch, untick "Aktywna" (active).** It leaves the page and the branch list, and its data stays in the panel.

**3. The first branch automatically becomes the primary one**, and the last active one cannot be
closed — a company always has at least one site.

### How to close a branch

When the company stops working at a site, you close the branch. Its name stays on past orders and rentals,
and you move its equipment to other branches or withdraw it.

1. Under **Settings → Locations** click **Zamknij oddział** (close branch) in the branch's row. The same
   button is at the very bottom of the branch's edit page.
2. Click **Wstrzymaj nowe zamówienia** (stop new orders). Customers can no longer pick this branch, and
   accepted orders carry on. For the primary branch, first make another one primary ("Ustaw jako główną"
   on the list).
3. Finish the unfinished orders and rentals. The page shows how many there are and opens the ready lists.
4. For every product choose the branch it should go to, or **Wycofaj z firmy** (withdraw from the company),
   and click **Zatwierdź** (confirm). **Przenieś wszystko** (move everything) sends all equipment to one
   place, after you confirm. A move takes effect at once. Units in maintenance or in transit keep their status and numbers.
   Withdrawn equipment leaves the stock, and the units stay in the history.
5. Click **Zamknij oddział** and confirm. You return to the location list.

A closed branch disappears from the website, from the branch choice in equipment and rentals, and from the
location list (the "Zamknięte" filter shows it). Old orders and rentals show it with "(zamknięty)".

To undo the closing, click **Otwórz ponownie** (reopen). The branch comes back switched off and empty: switch
it on in its edit form ("Aktywna") and move the equipment back in the product's "Egzemplarze" (units) or
"Stany magazynowe" (stock levels) tab.

### The company address currently lives in two places

The address shown at checkout, on protocols and in e-mails comes from **Settings** (company
contact details), not from the branch entity — even though a branch has its own address.
Changing the address under Locations will **not** change the address on documents.

## Customer management (the `customers` module)

`CustomerResource`: a user appears in this list only if they have at least
one appointment, rental, or order under the current tenant. Admin can edit
name/contact/limits (`max_vehicles`, `max_addresses`, 1–10 each) but the
`customer` role itself is locked — there's no UI path to promote a customer
to staff/admin from this screen.

## Notification summary (who gets emailed on which admin action)

| Admin action | Recipient | Notification |
|---|---|---|
| Order → confirmed | Customer | `OrderConfirmedNotification` |
| Order → cancelled | Customer | `OrderCancelledNotification` |
| Order → cancelled by the customer or the system | Company owner | `AdminOrderCancelledNotification` |
| Order → in_progress / completed / any deposit action | Nobody | — |
| Appointment → confirmed | Customer | SMS only |
| Appointment → cancelled | Customer | Email + SMS |
| Appointment reschedule | Customer | Email + SMS |
| Any rental status change | Nobody | — |

## Statistics & analytics (read-only, admin-facing)

`Statistics` (`/admin/statystyki`) — revenue/count breakdown across
orders/appointments/rentals, top services by revenue, CSV/PDF export.
`AnalyticsOverview` (`/admin/analityka`) — funnel conversion, cart
abandonment, traffic sources, session quality. Both bypass module gating and
are read-only except for the two export actions on `Statistics`.

## Company account: maintenance mode, closure request, staff schedule

**Maintenance mode** (System settings -> Maintenance mode). The company administrator switches it on and off
alone. During maintenance customers see the maintenance page while the administrator **still opens the panel** and
can switch it off at any moment; staff see a maintenance notice instead of the panel. To look at the customer site
yourself during maintenance (except in "Pre-launch" mode), use the access token shown when you switch it on.

**Account closure request** (Settings -> "Konto" tab). The request is e-mailed to the Registro platform operator and
closes nothing automatically; the operator will get in touch. If the address that receives requests is not set,
the system says plainly that the request was **not submitted** (nothing is saved) and you should contact the platform
operator. Until closing has started you can take the request back with "Wycofaj wniosek" (the operator is told), and file a new one at any time. If the request cannot be passed to the operator, the system says so and does not save it.

**Staff schedule** (Staff -> Schedules, Schedule exceptions, Vacations). A staff member sees and edits only their
own entries: their working hours, exceptions and vacations. They cannot see or change a colleague's entries.
The administrator sees and manages everyone's schedules.

## Key files

`app/Filament/Resources/OrderResource.php`, `app/Filament/Resources/AppointmentResource.php`,
`app/Filament/Resources/RentalResource.php`, `app/Filament/Resources/CustomerResource.php`,
`app/Services/Order/OrderService.php`, `app/Support/BaseResource.php` (module gating).
