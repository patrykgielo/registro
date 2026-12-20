# Offer on the website — products, content and promotions

> **Status: phases 0–1 BUILT (reach environments with the next release), phases 2–8 PLANNED.** This page describes how a business owner will build a site
> that sells the offer: product sections assembled from rules, links picked from a list, category
> tiles, trust, recommendations and priced promotions. Each section carries its own status.
> Technical plan and delivery order: [`app/docs/features/oferta-na-stronie/`](../../app/docs/features/oferta-na-stronie/README.md).

**For owners:** the homepage should sell on its own. Instead of hand-picking products every week,
you set a rule — "new arrivals from the last month", "garden equipment up to PLN 150 a day",
"everything in the spring promotion" — and the section refreshes itself when you add products,
end a promotion or customers start renting something more often.

## How you build the homepage today

You assemble the homepage in the admin panel: **Pages → homepage → blocks**. Available blocks
include Hero, Feature list (advantages, "How it works"), Content grid (products, branches, posts,
promotions) and CTA Banner. In the product grid you pick specific products from a list.

In "Manual" mode, after adding a new product add it to the grid if it should appear on the
homepage. "Automatic" mode (below) takes that step off your hands.

In buttons (Hero, CTA, CTA Banner) you enter a path within the site, e.g. `/wypozyczalnia`, or a
full external address. A path works the same on the test and production site. On product cards you
highlight chosen items with the **"Featured"** ("Polecane") toggle on the product
(SEO and conversion → Highlight on the list).

## 1. Algorithmic sections — products chosen by a rule

> **Status: BUILT (Phase 1)** — available with the next release.

In the **Content grid** block (content type: Products) you choose **Selection → "Automatic — by criteria"** and set:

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

**Data hints.** Under the rule the panel shows how many products match and says plainly what is
missing for the section to fill up — e.g. "No product was added in the last 30 days", "No running
promotion has products assigned — assign products in Promotions", "No orders in the last 90 days —
'most rented' will use your own order". A section that matches nothing is not shown on the site —
customers never see an empty frame.

**Promotions get a product list.** In **Promotions** you assign the products the promotion covers.
From then on the "On promotion only" rule shows them while the promotion runs — after the end date
they drop out of the section by themselves. Discounts and struck-through prices come in Phase 8.

## 2. Links picked from a list, catalogue in the menu

> **Status: READY TO SHIP (Phase 2).**

In a button (Hero, CTA, CTA Banner) and in the "See all" link you start typing in the
**"Find on the site"** field ("Znajdź w serwisie") — "Wyp…",
"Zagęsz…" — and the panel suggests matching pages, catalogue, categories, products and promotions.
You pick one, the address fills itself in and does not depend on the domain. When a page's or
product's address changes, the link follows it without editing the button. For an outside site,
a phone number or an e-mail address use **"Enter your own address"** ("Wpisz własny adres").

If the chosen page, product or promotion is switched off or deleted, the button disappears from the
site and the panel shows a warning with the reason next to the field — a customer never lands on an
empty page.

You build the header and footer menu in **Content → Menu** ("Treść → Menu"): add an item, type a
label, pick the target with the same suggesting field (catalogue, category, product, promotion,
page or an external address), the place (header, footer or both) and the order. Pages marked
"Show in menu" stay in the menu as before; the "Menu" list shows a preview of the whole.

## 3. Wording that fits the business

> **Status: PLANNED (Phase 3).**

A rental business sees **"Products"** wherever the offer is mentioned, a service business sees
**"Services"**, and a business running both sees a name covering both. This applies to the panel,
the content-type choice in blocks and what the customer sees: breadcrumbs and product page
addresses.

## 4. Categories as the shop window

> **Status: PLANNED (Phase 4).**

A category gets an image, a description and SEO fields. A new **"Categories"** block shows tiles
with image, name and a "from PLN X / day" price taken from the cheapest product. A **"Category
rows"** block stacks several categories, each with a row of products. The category page gets
search, an availability filter and sorting by price.

## 5. A new product card in sections

> **Status: PLANNED (Phase 5).**

The product card in grids will be redesigned: the product photo up front, name, price and at most
a few key specifications, "New" and "Promotion" badges. Less data, more clarity — a card should be
judged in a second.

## 6. Trust and enquiries

> **Status: PLANNED (Phase 6).**

- **FAQ block** — general questions and ones pinned to a category or product (deposit, documents,
  transport); Google sees them as FAQ.
- **Contact bar** — phone and opening hours from branch data in the header; on phones a sticky
  "Call / Ask" button.
- **Enquiries in the panel** — every form enquiry as a ticket with a status and response time; an
  "Ask about equipment" block for any page.
- **Branches block** — address, hours, phone and map. Fill these in under **Branches** so the
  branch card on the site shows them.
- **Reviews** — genuine only: from Google or from customers after a completed rental. The rating
  on a product card comes only from this data.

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

> **Status: PLANNED (Phase 8).**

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
| 2 | Links with autosuggest, link items in the menu |
| 3 | Wording per business type |
| 4 | Categories with image and SEO, category tiles and rows |
| 5 | New product card |
| 6 | FAQ, contact bar, enquiries in the panel, branches, reviews |
| 7 | Recommendations: manual links and customer history |
| 8 | Priced promotions, discount codes, sample cost |
