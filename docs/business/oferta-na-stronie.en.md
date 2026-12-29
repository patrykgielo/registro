# Offer on the website — products, content and promotions

> **Status: phases 0–5 AVAILABLE on the test environment (UAT) since 2026-12-27, phases 6–8 PLANNED.** This page describes how a business owner will build a site
> that sells the offer: product sections assembled from rules, links picked from a list, category
> tiles, trust, recommendations and priced promotions. Each section carries its own status.
> Technical plan and delivery order: [`app/docs/features/oferta-na-stronie/`](../../app/docs/features/oferta-na-stronie/README.md).

**For owners:** the homepage should sell on its own. Instead of hand-picking products every week,
you set a rule — "new arrivals from the last month", "garden equipment up to PLN 150 a day",
"everything in the spring promotion" — and the section refreshes itself when you add products,
end a promotion or customers start renting something more often.

## How you build the homepage today

You assemble the homepage in the admin panel: **Pages → homepage → sections** ([how to add a section](page-sections.en.md)). Available sections
include the main banner (Baner główny), company strengths (Atuty firmy, "How it works"), lists of products, branches
and posts, and a banner with buttons (Baner z przyciskami). In "Wybrane produkty" you pick specific products from a list.
You choose how tiles look in the **"Styl kafelków"** (tile style) and **"Kolorystyka kafelków"** (tile
colours) fields — see section 5.

In "Manual" mode, after adding a new product add it to the grid if it should appear on the
homepage. "Automatic" mode (below) takes that step off your hands.

In buttons (Baner główny, Ramka z przyciskiem, Baner z przyciskami) you enter a path within the site, e.g. `/wypozyczalnia`, or a
full external address. A path works the same on the test and production site. On product cards you
highlight chosen items with the **"Featured"** ("Polecane") toggle on the product
(SEO and conversion → Highlight on the list).

## 1. Algorithmic sections — products chosen by a rule

> **Status: BUILT (Phase 1)** — available on the test environment (UAT).

In a product section (content type: Products) you choose **Selection → "Automatic — by criteria"** and set:

| Rule | Example | Where the data comes from |
|---|---|---|
| Categories | Garden, Compactors | category set on the product |
| Price range | PLN 50–150 / day | daily rate (rental) or "from" price (service) |
| New only | added in the last 30 days | the product's creation date |
| On promotion only | products assigned to a running promotion | the promotion's product list |
| Featured only | your "Featured" pick on the product | a toggle on the product |
| Available only | stock above zero | branch stock levels |
| Order | newest, cheapest, most expensive, most rented, your own order | as above + orders from the last 90 days |
| Number of products | 4, 8, 12 | — |

**Data hints.** Right under "Selection" the panel shows how many products match the rule and
how many will reach the page — the result stays visible at the top while you scroll the block's
settings, so every filter switch shows its effect at once. Each hint sits under the field it is about
(e.g. under "Only featured") and says plainly what is missing for the section to fill up — e.g. "No product was added in the last 30 days", "No running
promotion has products assigned — assign products in Promotions", "No orders in the last 90 days —
'most rented' will use your own order". A section that matches nothing is not shown on the site —
customers never see an empty frame.

**Promotions get a product list.** In **Promotions** you assign the products the promotion covers.
From then on the "On promotion only" rule shows them while the promotion runs — after the end date
they drop out of the section by themselves. Discounts and struck-through prices come in Phase 8.

## 2. Links picked from a list and the menu as a tree

> **Status: BUILT (Phase 2)** — available on the test environment (UAT).

**Button links.** In buttons (Baner główny, Ramka z przyciskiem, Baner z przyciskami) and in the "See all" link the field
**"Where the button leads"** ("Dokąd prowadzi przycisk") works as a search: you start typing a
name — "Wyp…", "Zagęsz…" — and the list suggests pages, the catalogue, categories, products and
promotions, each with a short description (e.g. "5 products", "PLN 80 / day"). After a pick the
field shows where the button leads, e.g. "Category: Oil heaters", with **"Change"** and **"Open on
the site"** buttons. When that category's or product's name or address changes, the button follows
it. For an outside site, a phone number or an e-mail address choose the list's last option:
**"Use your own address"** ("Użyj własnego adresu").

If the chosen page, product or promotion is switched off or deleted, the button disappears from the
site and the field shows an orange message with the reason and a "Pick another target" button — a
customer never lands on an empty page.

**The site menu.** In **Content → Menu** ("Treść → Menu") you arrange the menu the way customers
will see it:

- At the top, a **"This is what customers see"** preview looks like your site's header or footer
  and refreshes with every change, before you save.
- Two tabs, **Header** and **Footer** — each with its own tree of items.
- You add an item in the **"Add to menu"** panel: search in "Find on the site" and click "Add", or
  use the shortcuts (catalogue, page, **"Own link"**, **"Heading without a link"**). The label fills
  itself in; change it under "Edit", where you can also move the item between header and footer.
- Change the order by dragging an item or with the **up / down** arrows. **"Make it a submenu of
  the previous item"** tucks it under the previous one (two levels at most): in the header it
  becomes a dropdown, in the footer a titled column.
- Changes reach the site only after **"Save menu"**; until then you see "You have unsaved
  changes", and "Discard" restores the saved state.
- An item whose target is switched off or deleted is highlighted with the reason (e.g. "promotion
  ended") and stays hidden from customers until you fix it.
- The rental catalogue is suggested to businesses with rentals, the services catalogue to
  businesses with appointment booking.

The **"Show in menu"** switch on a page works together with the tree: on adds the page to the end
of the menu, off removes it; removing the item in the menu editor turns the switch off.

**Privacy policy and terms in the footer.** These two links sit at the very bottom of every shop page and are set
separately from the menu:

1. Add a page with the document text (**Content → Pages**, "Treść → Strony") and publish it.
2. Open **System settings → CMS → "Dokumenty prawne w stopce"** and pick the privacy policy page and the terms page.
3. Save the settings.

Customers see a link when its page is picked and published. Clearing the field removes the link from the footer.

## 3. Wording that fits the business

> **Status: BUILT (Phase 3)** — available on the test environment (UAT).

A rental business sees **"Products"** wherever the offer is mentioned, a service business sees
**"Services"**, and a business running both sees a name covering both. This applies to the panel,
the content-type choice in blocks and what the customer sees: breadcrumbs and product page
addresses.

A rental product page has an address that follows the catalogue:
`/wypozyczalnia/category-name/product-name` (a product without a category:
`/wypozyczalnia/produkt/product-name`). Services booked for a time slot stay at
`/uslugi/service-name`. Moving a product to another category changes its address — menu
items and buttons that point to a product picked from the list update themselves; a link
typed by hand has to be corrected or replaced with a pick from the list.

## 4. Categories as the shop window

> **Status: category page (Phase 4A) and rental page with category tiles (Phase 4B) BUILT** —
> available on the test environment (UAT). Category sections for other pages ship with it.

**The category page.** A customer who opens a category can:

- **search** for a product by name within that category,
- **sort** the list: your own order, most rented, price up or down, newest,
- tick **"Available today"** to see only equipment that is free right now in the chosen branch.

These options appear once a category has at least 9 products. The list is split into pages of 24 products.
When sorting by price, products with a "price on request" always come last.

**Content and Google.** In the panel open **Kategorie wypożyczeń → the category** and fill in:

| Field | Where it shows | Hint |
|---|---|---|
| **Opis** (description) | above the product list | one or two sentences: what is here and what it is for |
| **Treść strony kategorii** (page text) | below the products | a buying guide: what to look at, what to prepare for pick-up |
| **Meta tytuł** and **Meta opis** (meta title and description) | in Google results | write it the way customers search, e.g. "Generator hire Warsaw" |

Leave the Google fields empty and the page uses the category name with your company name, and the description.

**The rental page (`/wypozyczalnia`).** A customer sees:

- **a search over the whole catalogue**,
- **category tiles**: a photo, the name, the number of products and a "from PLN X gross / day" price taken
  from the cheapest priced product in the category ("Price on request" when none has a price),
- under the tiles **"Other products"**: up to 24 products without a category (the search finds the rest),
- a **"See all products (N)"** link under the tiles: the whole offer as a list, with sorting and an
  "available today" filter,
- with no tile at all, the product list straight away.

**What you set:**

1. **Put products into categories** — a tile appears once a category has at least one visible product.
2. **Category photo:** **Kategorie wypożyczeń → the category → Zdjęcie** (JPG, PNG or WEBP, up to 6 MB).
   Without it the tile takes the photo of the first product in the category, and failing that the category icon.
3. **Order:** switch on reordering in the category table and drag the rows.
4. **Tile layout:** **Ustawienia systemowe → Wygląd → Układ kafli kategorii**: "Zdjęcie nad nazwą"
   (photo above the name, default), "Nazwa na zdjęciu" (name on the photo) or "Ikona" (icon). Frames and
   buttons follow the same style as the product tiles (point 5).

**Categories on other pages.** You can also add category tiles and products in tabs to the homepage and other
pages from the section library ([how to set them up](page-sections.en.md)).

## 5. Product tiles in four styles

> **Status: BUILT (Phase 5)** — available on the test environment (UAT).

A tile shows what lets a customer judge a product in a second: the photo, the kind of equipment and
the model, two or three parameters, and the gross price per day with the longer-rental rate below it.
Long names are never cut off. The whole tile leads to the product page.

| Style | Look | On hover | Good when |
|---|---|---|---|
| **Soft** ("Miękki", default) | strongly rounded, parameters on a light panel, full-width button | lifts, the button fills with the brand colour | you want a friendly, universal look |
| **Technical** ("Techniczny") | square corners, shared lines, three parameters and the deposit, an arrow | a frame in the brand colour | customers compare parameters |
| **Catalogue** ("Katalogowy") | no frame, a large square photo, two tiles side by side on a phone | the model gets underlined | your photos are good and consistent |
| **Industrial** ("Budowlany") | dark panel, the largest price, a strip button | the strip fills with the brand colour | you want a strong character |

**Where to set it**

1. **System settings ("Ustawienia systemowe") → Appearance ("Wygląd") → "Styl kafelków produktów"**: one style for the whole site, that is
   product sections, the catalogue, categories and the services list.
2. **Product section → "Styl kafelków"**: leave "Same as the whole site" ("Jak na całej stronie") or pick
   another style for this one section.
3. **Product section → "Kolorystyka kafelków"** (tile colours): light, dark or matched to the section background.

Button colours come from your brand colour. The system picks a shade on which the label stays readable.

**To make tiles look their best**

- On the product, star the parameters customers ask about most. With no star and no additional
  points, the tile takes the first ones on the list.
- Fill in the brand: it splits the name into the kind ("Power generator") and the model ("Honda EU 22i").
- Add a photo of the same model as in the name. Save a photo on a white background as JPG or PNG
  (up to 12 megapixels and 6 MB): it is recognised and shown whole. Other photos fill the frame.
- Fill in the weekly price and the price past the threshold only if you use them. Otherwise leave the fields
  empty: the daily price then applies.
- Turn on "Featured" ("Polecane") for the few products you want to highlight.

When the company has several branches and the customer picks one, the tile shows how many units are available there today. A product with
none today is marked "Currently unavailable".

## 6. Trust and enquiries

> **Status: PARTLY BUILT (Phase 6).** Ready: [enquiries in the panel, asking about a product and the "Zapytaj o
> sprzęt" block](customer-journey-inquiry.md), the contact bar and the branch cards. The other items on the list are planned.

- **FAQ block** — general questions and ones pinned to a category or product (deposit, documents,
  transport); Google sees them as FAQ.
- **[Branch cards](customer-journey-locations.md#what-the-customer-sees-on-the-website)** — whether it is open, address, hours with public
  holidays, phone and directions. Fill the data in under **Lokalizacje → the branch**.
- **Reviews** — genuine only: from Google or from customers after a completed rental. The rating
  on a product card comes only from this data.

### Contact bar

A thin bar above the header, on every page. The customer sees the branch, whether it is open now, and the phone number.
Clicking the branch opens the hours of the whole week.

| What is shown | Where it comes from |
|---|---|
| Branch | the one the customer picked; until then, the main branch |
| "Open until 17:00" or "Closed, we open tomorrow at 7:00" | the branch's opening hours |
| Phone number (a click calls it) | the selected branch; without a number there, the main branch, then the company details from the settings |

Once opened, it shows:

- the whole week with today highlighted, with public holidays and other exceptions, and below it up to three further exceptions of the next three weeks,
- the address and a directions button,
- with several branches, their list. Clicking a branch shows its hours; "Wybierz ten oddział" (choose this branch) changes
  the branch across the shop and in the cart.

On a phone the bar shows whether you are open and the branch name, and scrolls away. The hours slide up from the bottom of the
screen. The **"Zadzwoń"** (call) and **"Zapytaj"** (ask) buttons stay at the bottom on offer and content pages. They are left
out of the cart, checkout, booking and customer account, so that they cover nothing there.

**How to set it up**

1. Open **Treść → Pasek kontaktu**.
2. Pick a colour: Ciemny (dark, the default), Jasny (light), Kolor firmy (your brand colour) or Własny kolor (your
   own). The text colour is chosen for you so that it stays readable. With in-between shades the bar may be slightly
   darker or lighter than the colour you picked.
3. Switch the bar and, separately, the phone buttons on or off. With the bar off, the branch switcher returns to the
   header.
4. Check the preview next to the settings and click "Zapisz" (save).

**Opening hours**

The phone number and hours are set in **Lokalizacje → branch**, in the "Godziny otwarcia" (opening hours) section.

1. Switch each day on and enter the hours. "7" is enough: the field turns it into "7:00". "Poniedziałek na wt–pt" copies
   Monday to Tuesday-Friday.
2. Click **"Dodaj święta"** (add public holidays): the statutory days off of the next 12 months are added as closed. You can change
   or remove each one. Repeat it once a year. Until a holiday has an entry, the bar will not say you are open on that day.
3. Add time off and short days with **"Dodaj dzień"** (add a day): a date, a reason and the hours, or closed. Such an entry takes
   precedence over the regular hours.
4. Anything else goes into the note ("Dopisek do godzin"), for example "Equipment pick-up until 30 minutes before closing".

Hours entered earlier as plain text are split into days by the form. Text it cannot read moves to the note and the day is marked
"Brak informacji" (no information). Set such a day by hand and save. An entry such as "Niedziela i święta: Zamknięte" becomes the
dates of the holidays of the next 12 months. The bar and the branch card show those of the next three weeks, three at most.

## 7. Recommendations — "goes well together"

> **Status: PLANNED (Phase 7).** Two complementary sources.

1. **Related products you set.** On a product you point to what is rented together (compactor →
   vibrating plate, fuel, gloves). Customers see them on the product page and in the cart as
   "You may also need".
2. **Suggestions from a signed-in customer's history.** If a customer rented, say, a scarifier in
   spring, the system suggests equipment from categories other customers order together with it
   (garden roller, tiller) — and what they ordered themselves in a similar period.

When neither source has data, the product page shows similar products from the same category.

## 8. Priced promotions and discount codes

> **Status: PLANNED (Phase 8)** — preceded by a dedicated analysis of pricing rules, promotion conflicts, cart recalculation and legal requirements.

A promotion becomes a pricing mechanism: percentage or fixed discount, a period, chosen products or
categories, a struck-through price on the card and in the cart. With a price reduction the site
shows the lowest price from the 30 days before the reduction (Omnibus directive requirement). Plus
discount codes in the cart, a sample rental cost on the product page ("3 days = PLN X + deposit
PLN Y"), promotion and news listing pages, and a newsletter.

## Delivery order

| Phase | What you get |
|---|---|
| 0 | Presentation fixes: column layout, similar products from the same category, relative links in buttons, sitemap with the catalogue, honest labels on cards |
| 1 | Algorithmic sections + products in promotions + data hints |
| 2 | Links with autosuggest, the menu as a tree with submenus and headings |
| 3 | Wording per business type |
| 4 | Categories with image and SEO, category tiles and rows |
| 5 | Product tiles in four styles |
| 6 | FAQ, contact bar, enquiries in the panel, branches, reviews |
| 7 | Recommendations: manual links and customer history |
| 8 | Priced promotions, discount codes, sample cost |
