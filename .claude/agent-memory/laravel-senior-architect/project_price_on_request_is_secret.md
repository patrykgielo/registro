---
name: price-on-request-is-secret
description: A "price on request" product still has a stored price; nothing public may let a visitor infer it, ordering included
type: project
---

A product marked "price on request" keeps its stored price in the database. The rental company hides it
on purpose, so no public output may depend on it: not only the printed amount, but also ordering, filters
and "from" prices.

**Why:** ordering two such machines by the hidden price told a visitor which one is more expensive.

**How to apply:** when a public query reads a price column or `ServiceGridQuery::EFFECTIVE_PRICE_SQL`,
neutralise it for `price_on_request` rows in every clause (the group flag alone is not enough: the next
`ORDER BY` still sees the price). Test it by changing the hidden price and asserting the same result.
