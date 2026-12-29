---
name: testing-patterns-and-gotchas
description: Older inline notes moved out of MEMORY.md - factory states, SQLite gotchas, Przelewy24/webhook/state-machine/command/410 test patterns, throttle bucket collision, Browser selector gotcha, PHP 8.3 diffInDays
metadata:
  type: reference
---

## Environment
- Docker only: `docker compose exec -T app php artisan test`; `.env.testing` forces SQLite; local PHP 8.2, Docker 8.3.
- ThrottleRequests must be disabled in controller/webhook test setUp().

## Factory states
`Service::factory()->itemRental()` / `->timeSlot()`; `Rental::factory()->held()` (held_until +15min) / `->pending()`;
`Cart::factory()->active()|abandoned()|converted()`; `Order::factory()->pendingPayment()|paid()|confirmed()|inProgress()|cancelled()|completed()|expired()`;
`CartItem::factory()` / `OrderItem::factory()` create their parent + itemRental service. Order needed `HasFactory` (added 2026-03-26) - check new models for it.

## SQLite gotchas
- No ENUM (string works), no `lockForUpdate()` (silently ignored inside transactions, so `CartService::convertToOrder()` tests run unmocked), JSON queries and timestamp precision differ.
- `ALTER TABLE ... ADD CONSTRAINT ... CHECK` unsupported: guard with `if (DB::getDriverName() !== 'sqlite')` ([[feedback_sqlite_check_constraint]]).

## PHP 8.3 Carbon
`diffInDays()` returns float: cast `(int) $start->diffInDays($end)`; `$end->diffInDays($start)` is negative. Fixed in `CartService.php:54` (`(int) $start->diffInDays($end) + 1`).

## Przelewy24Service
`client()` must be `protected` so an anonymous subclass can override it; `TransactionStatusNotification` builds from a real payload + `Config`;
`isSignValid()` testable via `Przelewy24::createSignature()`; `Przelewy24Exception` extends Guzzle `BadResponseException` (mock the PSR-7 request/response).

## Webhook controller (`POST /webhooks/przelewy24`, name `webhooks.p24`)
Needs the `actingAsTenant()` ResolveTenant stub. Always returns `OK` 200 (catches everything). Mock the service with `$this->mock(...)`; "marks paid" test uses
`andReturnUsing()` that performs the real transition; idempotency = mock returns null. GET gives 404/405.

## Other patterns
- Artisan: `$this->artisan('x')->assertSuccessful()->expectsOutputToContain(...)`; backdate `updated_at` with `DB::table()->update()` AFTER factory creation.
- 410 deprecated routes and `/api/rental/...` use `{service:slug}` binding: need the ResolveTenant stub; "must stay alive" = `assertNotEquals(410|500, ...)`.
- State machine: `$order->status()->transitionTo('x')`, forbidden = `TransitionNotAllowedException`, `canBe('x')` is side-effect free; factory states bypass the machine.

## Bare `throttle:N,M` shares one bucket (2026-08-08)
`ThrottleRequests::resolveRequestSignature()` keys by user id or domain|ip when no prefix is given, so `throttle:5,1` (login/logout) and `throttle:60,1`
(rental availability AJAX) share a bucket for an authenticated user. Caused a real 429 in `OrderLifecycleEmailTest`; test workaround is `Cache::flush()` before the throttled action. Not fixed app-side.

## Browser selector gotcha
Filament login inputs have `id="form.email"` (dotted statePath): use `[id="form.email"]`; the bare dotted string is read as CSS `tag.class` and HANGS.

## Historical test counts (2026-03-29): 397 passed, 5 failed (pre-existing). Stale; re-run the baseline yourself.
Pre-existing failures as of 2026-08-08: only `TenantFeatureTest` (booking wizard step 4 404). Don't trust, re-run.
