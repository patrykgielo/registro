---
name: route-helper-ignores-where-constraints
description: route() builds a URL even when the parameter fails the route's where() constraint; UrlGenerationException means a MISSING parameter only
metadata:
  type: feedback
---

Do not assume `route('name', $value)` throws for a value the route's `where()` constraint rejects. It returns the URL; `UrlGenerationException` is thrown only for missing parameters.

**Why:** a brief stated the opposite; checked 2026-12-30 with `route('page.show', 'admin')`, which returned `/admin`.

**How to apply:** to ask whether an address is served, ask the route or the router (`Route::getRoutes()->getByName(...)->matches(Request::create($path))`, or `->match()` to see which route wins). A form rule may be stricter than the route (`Page::isReservedSlug()` refuses words the route serves), so it does not answer that question.
