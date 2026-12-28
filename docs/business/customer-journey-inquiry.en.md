# Customer Journey — Inquiry

**For customers:** some products have no public price. Instead of booking, the customer sees an "Ask for a price"
button and sends a short form.

**For owners:** every inquiry is saved in the panel under "Zapytania" (inquiries), and you get an email about it.
You answer the customer from your own mail program. There is no automatic quote or payment in this path.

The button appears on equipment with "Cena do potwierdzenia" (price to be confirmed) turned on.

## Flow

```mermaid
flowchart TD
    A["Product page"] --> B{Price to be confirmed?}
    B -- No --> C["Normal booking — see\nCustomer Journey: Rental"]
    B -- Yes --> D["Price and calendar hidden,\n'Ask for a price' button shown"]
    D --> E["Customer fills in the form"]
    E --> F["Inquiry saved in the panel"]
    F --> G["Email to the company"]
    E --> H["Customer sees a confirmation"]
```

## What the customer enters

Name and email (required), phone, a from–to period and a message (optional). The form carries a short notice
about their data with a link to the privacy policy. The link appears once you choose the policy page in the page
settings.

If the customer is signed in or has a branch selected, the inquiry remembers it.

## Handling an inquiry

1. Open "Zapytania". The number next to the menu item counts new inquiries. The "Nowe" (new), "W toku" (in progress)
   and "Zamknięte" (closed) tabs sort the list, and the "Czeka" (waiting) column shows how long an open inquiry has
   been waiting. After a day it is highlighted.
2. Open the inquiry and use "Odpowiedz e-mailem" (reply by email): your mail program opens with the address and
   subject filled in.
3. Set the status to "W toku" or "Zamknięte".
4. Write down what was agreed in "Notatka wewnętrzna" (internal note). Only your team sees it.

"Czas do pierwszej zmiany statusu" (time to first status change) tells you how long it took for someone to pick the
inquiry up.

Inquiries are visible to people with permission to handle them: by default the owner and administrators.

## What to set up

In settings, on the "Checkout" tab, section "Zapytania klientów" (customer inquiries):

- **E-mail dla zapytań** — where the messages arrive. When empty, the sender address from the email settings is used.
  A "noreply" address does not count: the inquiry list then reminds you to set a real one. Replying to the message
  writes to the customer. When very many inquiries arrive (over 20 an hour), further messages are not sent, so check
  the list then: every inquiry is on it.
- **Usuwaj zamknięte zapytania po** — how long closed inquiries are kept: 12 months after closing by default, from 1
  to 36. Open inquiries stay.

## Customer data

Inquiries are part of the data file a customer downloads from their account, and are removed when the account is
deleted. You can also delete a single inquiry from its page.
