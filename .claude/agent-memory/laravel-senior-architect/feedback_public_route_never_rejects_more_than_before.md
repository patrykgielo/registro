---
name: public-route-never-rejects-more-than-before
description: Do not make a public content route reject addresses it accepts today just to match a form rule; live installations may hold records we cannot see
metadata:
  type: feedback
---

Tightening a form is fine; tightening a public route that serves stored content is not, unless it is the stated goal.

**Why:** coordinator decision, 2026-12-30: the `/{slug}` route was about to reject every word the page form refuses. A live installation may hold pages we cannot see, and nothing is gained by rejecting words that have their own routes. It also turns some 404 answers into 405.

**How to apply:** when a form and a route share a word list, keep two constants with one source (the route's words spread into the form's list) instead of one list for both. Compare the old and new route answers over sample addresses before reporting.
