# Customer Journey — Choosing a Branch

> **Status: IMPLEMENTED** (as of 2026-12-29).
> A branch has an address, opening hours, a photo and a gallery, it is visible on the website, and the customer picks it in the
> contact bar or the header. Availability, cart and pickup refer to the selected branch.
> Technical detail: [`app/docs/features/lokalizacje/`](../../app/docs/features/lokalizacje/README.md).

**For customers:** if your business has several branches, the customer picks one once — the way
you pick a store — and from then on the catalogue, availability and pickup all refer to that
location. If you have a single site, the customer sees no chooser at all and everything looks
exactly as it does today.

The choice appears by itself when the company has at least two active branches. Extends the
[rental journey](customer-journey-rental.en.md); it does not replace it.

## Governing rule

**One order = one pickup branch.** A customer needing equipment from two sites places two orders.
This is enforced by the schema (`carts.location_id`), not by code discipline — it cannot be broken
by accident.

## Full path

```mermaid
flowchart TD
    START(["Customer lands on the site"])
    START --> CTX{Company has > 1 active branch?}

    CTX -- No --> AUTO["Primary branch set automatically\nSwitcher is NOT rendered"]
    AUTO --> CAT

    CTX -- Yes --> DEFAULT["The bar shows the primary branch,\nthe customer picks their own\nSwitcher visible in the bar above the header"]
    DEFAULT --> CAT["/wypozyczalnia\nCatalogue"]

    CAT --> CARD["Equipment card\nAvailable at your branch: N units"]
    CARD --> AVAIL{Available here?}

    AVAIL -- No --> ELSEWHERE["Also available in: Gdansk (2 units)\nlink switches branch"]
    ELSEWHERE --> SWITCH

    AVAIL -- Yes --> PRODUCT["/wypozyczalnia/{category}/{product}\nAvailability calendar for THIS branch"]
    PRODUCT --> DATES["Pick a date range"]
    DATES --> CART["Add to cart"]

    SWITCH["Switch branch"] --> CARTFULL{Cart non-empty?}
    CARTFULL -- No --> CAT
    CARTFULL -- Yes --> CONFIRM["Prompt: items belong to another branch.\nRecalculate the cart?"]
    CONFIRM --> CAT

    CART --> CHECKOUT["Checkout\nPickup address = selected branch"]
    CHECKOUT --> REVALIDATE{Still free\nat this branch?}
    REVALIDATE -- No --> TAKEN["Someone was faster —\nmessage, back to cart"]
    REVALIDATE -- Yes --> ORDER["Order placed\nHandover protocol carries the branch address"]
```

## What the customer sees on the website

Branches appear on the website as **cards in an "Oddziały" (branches) section** on any CMS page.
Each card shows:

| Element | Source |
|---|---|
| Branch name | "Name" field |
| Short code as a badge next to the name | "Code" field (e.g. `MMZ`) |
| Address | street, building, postcode, city |
| Short description | "Description" field, truncated to 120 characters |
| "Open until 17:00" or "Closed · tomorrow from 7:00" | the branch's hours |
| Opening hours, plus holidays and other exceptions of the next three weeks (three at most) | "Opening hours" |
| Premises photo | "Premises photo" field |
| A strip of up to 4 gallery thumbnails with a "+N" counter | "Gallery" field |
| Phone and e-mail, both clickable | "Phone", "E-mail" fields |
| "Wyznacz trasę" (get directions, opens Google navigation) | the point on the map, or the address without one. After changing the address, move the point on the map too |
| "Twój oddział" (your branch) badge | the branch the customer chose, when the company has several |

A company with one branch gets one wide card, and with two, two side by side. A branch has no page of its own: everything about
it fits on the card.

### Opening hours reach Google

Hours entered for a branch are published not only as text on the card but in a format search
engines read (schema.org `LocalBusiness`), together with the address, phone and coordinates.
This is what Google builds a business panel from in search results and on maps.

Hours set with the day switches always reach it, together with public holidays and other days from the exceptions list. The note is shown to customers, not to the search engine.

### Opening hours and special days

The same hours produce "Open until 17:00" and the whole week in the [contact bar](oferta-na-stronie.md#contact-bar).
Each day of the week has its own switch and hours on the branch. Public holidays are added with one button; time off and short
days go into the "Inne godziny w wybrane dni" (other hours on selected days) list.

These hours also decide until when you confirm an order [paid at pickup](purchase-process.md#payment-at-pickup) for today, or
one placed after 18:00 for tomorrow: until the branch closes, or until 18:00 when no hours are entered or the branch is closed that day. New hours apply to new orders; the deadlines of orders
already placed stay.

### Which branches the page shows

In the settings of the "Oddziały" section choose one of the options:

- **"Wszystkie aktywne"** (all active, the default in a new section): a new branch appears on the page by itself, in the order of the
  locations list.
- **"Wybrane ręcznie"** (picked by hand): only the listed branches appear. Add a new branch to the list yourself. Sections added
  earlier work this way too, until you switch them to "Wszystkie aktywne".

A branch with "Aktywna" (active) unticked leaves the page in both cases and comes back when you tick it again. Customers
whose cart is to be picked up there choose another branch in the cart. Orders placed earlier stay as they are.

Add photos to all branches or to none: the cards then have equal heights.

---

## What the customer sees when renting

| Step | What the customer sees |
|---|---|
| Landing | The bar shows the primary branch. Until the customer picks one, the catalogue counts equipment from all branches and checkout asks for a choice. Switcher in the [contact bar](oferta-na-stronie.md#contact-bar) above the header (only when branches > 1); in the header when the bar is off |
| Catalogue | Card shows availability **at the selected branch**, not the sum across all |
| Product page | Calendar and counter refer to the selected branch, plus "Also available in: Gdansk (2 units)" |
| Cart | Carries one pickup branch; switching with a non-empty cart is an **explicit prompt**, not an error |
| Cart, when the company switches its branch off | A message that this branch is not taking orders right now, and a list of the others to choose from. After choosing one, the customer sees what is available there, confirms and goes to checkout |
| Checkout | Pickup address = branch address; validation rejects a branch outside the company |
| After purchase | Handover protocol and e-mails carry the branch address |

## Quantity: one unit per reservation

A **deliberate decision, not a technical limit**. The calendar exists so the customer picks a date
range every time; needing two units, they repeat the flow.

"2 units available" tells the customer **whether it is worth trying**, it is not a promise. The
decision is made when the order is placed — adding to the cart reserves nothing, so while the
customer deliberates someone may get ahead of them. **First to pay gets the equipment.**

## Returns

Equipment always goes back to **the branch that issued it**. The customer does not choose a return
point; the return address equals the pickup address and appears on the protocol.

## Deliberately out of scope

| Item | Why |
|---|---|
| Distance in kilometres ("Gdansk — 34 km") | The system does not know an anonymous visitor's position. Needs a separate decision (browser geolocation or a postcode field) |
| Returning to a different branch | Product owner's decision — keeps settlements and protocols simple |
| One order spanning two branches | One order = one handover protocol, one deposit, one pickup |
| Quantity selector | See above — the calendar is the repeatable-choice mechanism |
