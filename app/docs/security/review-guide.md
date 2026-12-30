# Security review guide

The checklist a security review of this project works from, and what happens to a finding.
The reviewer is the `agent-security-audit-specialist` agent (read-only) or a person; the guide is
the same for both.

## When a review is required

Every code change goes through code review and a security review
([`progi-ryzyka.md`](../organizacja-agentow/progi-ryzyka.md)). These areas get the closest attention:

- sign-in, registration, password reset, sessions, redirects after sign-in;
- roles, permissions, panel access;
- how the tenant (company) is established, or a query that leaves the tenant scope;
- payments, orders, stock reservation;
- file uploads and anything that renders stored HTML or SVG;
- public output of data a company can hide (drafts, inactive products, "price on request");
- middleware, trusted proxies, rate limits, CORS, headers;
- Docker, nginx, deploy scripts, workflows, secrets.

Risk levels per area: [`../organizacja-agentow/progi-ryzyka.md`](../organizacja-agentow/progi-ryzyka.md).

## What a finding is

A finding has a place (file and line), a severity, and a **scenario**: who sends what and what
they get that they should not. A practice the code does not follow, without a scenario that
causes harm here, is a note, not a finding.

Every finding is marked as introduced by the change under review or as already present before it.

| Severity | Meaning here |
|---|---|
| Critical | One company reads or changes another company's data; code execution; sign-in bypass |
| High | Privilege escalation inside a company; exposure of personal data; payment or stock integrity |
| Medium | Exposure of data a company chose to hide; missing limit on an abusable action |
| Low | Hardening with no shown scenario |

## Where findings go

**An open finding is never written into this repository.** The repository is public. Until the
fix is merged, a finding lives in the reviewer's report and in the private issue tracker.

1. The reviewer reports it, with the scenario.
2. The coordinator checks it in the code before it is registered.
3. It is registered in the private tracker and fixed through the normal process, with a test that
   fails on the old code.
4. After the fix is merged, the defence may be described here: in `patterns/` (how the protection
   works and how to keep it) or in `vulnerabilities/` (the history of a fixed issue). The status of
   each older write-up is in its file.

`baseline.md` and `audit-reports/` are historical snapshots. They are not updated.

## Checklist by area

### Tenant isolation

- Which deployment model does the code run in? Shared and dedicated stacks need opposite code:
  `.claude/rules/architecture-models.md`.
- Is the tenant taken from the request (`$request->attributes->get('tenant')`), never from the
  session? History: [`vulnerabilities/VULN-003-root-domain-tenant-bypass.md`](vulnerabilities/VULN-003-root-domain-tenant-bypass.md).
- Does every Livewire component and Filament action that loads a record by id stay inside the
  tenant? [`patterns/livewire-tenant-isolation.md`](patterns/livewire-tenant-isolation.md).
- Console commands and queued jobs: the tenant scope does not filter there. Does the code scope
  itself?
- Cache keys, file paths and mail links: do they carry the tenant?

### Authorization

- Does the resource extend `BaseResource`? Actions ask `get*AuthorizationResponse()`, not
  `canDelete()`, and there are no policies, so an unwired check allows everyone:
  [`patterns/resource-authorization.md`](patterns/resource-authorization.md).
- Relation managers and custom actions: their own check?
- Role assignment filtered on the server: [`patterns/role-escalation-guard.md`](patterns/role-escalation-guard.md).
- A gate on `super-admin`: that role does not exist on a dedicated stack.
  `.claude/rules/spatie-roles.md`.

### Sign-in and redirects

- Redirect target validated with `IntendedDestination::isSameOrigin()`; no `url()->previous()`,
  no `parse_url()` for the decision. `.claude/rules/auth-redirects.md`.
- No unnamed positional throttle, and no bucket shared by actions with different abuse profiles:
  [`vulnerabilities/VULN-010-throttle-bucket-over-sharing.md`](vulnerabilities/VULN-010-throttle-bucket-over-sharing.md).
- Webhook routes are exempt from CSRF (`bootstrap/app.php`): does the route authenticate the sender itself?
- Session regenerated on sign-in; `.claude/rules/security.md`.

### Hidden data

- A "price on request" product keeps its stored price. Does any ordering, filter, "from" price,
  HTML attribute, structured data, API field or mail depend on it?
- Drafts and inactive records: reachable by direct address, search, sitemap or API?

### Orders, stock, payments

- Stock is reserved through one entrance with a lock: `.claude/rules/rental-availability.md`,
  [`vulnerabilities/VULN-005-cart-rental-overselling-race.md`](vulnerabilities/VULN-005-cart-rental-overselling-race.md).
- Does a payment status change only after the provider's notification is verified?
  [`vulnerabilities/VULN-007-payment-reconciliation.md`](vulnerabilities/VULN-007-payment-reconciliation.md).

### Input, output, uploads

- Raw SQL fragments: where does every interpolated part come from? Directions and column names
  from an allow-list, values as bindings.
- Stored HTML: where is it printed unescaped? Mail templates escape every value unless it is
  wrapped in `TrustedHtml` (`.claude/rules/notifications.md`).
- Templates rendered from stored text:
  [`vulnerabilities/VULN-004-template-rendering-rce.md`](vulnerabilities/VULN-004-template-rendering-rce.md),
  `.claude/rules/notifications.md`.
- Uploads: what does this field validate, by name or by content? Can it take SVG, and if so is
  it sanitised ([`../features/svg-logo-sanitization.md`](../features/svg-logo-sanitization.md))?
  The public disk is reachable from the web: nothing private is stored on it.

### Personal data and logs

- The audit log is encrypted and must not carry more personal data than needed:
  [`vulnerabilities/VULN-008-audit-log-pii-protection.md`](vulnerabilities/VULN-008-audit-log-pii-protection.md).
- Logs, exceptions and queue payloads: no passwords, tokens or full personal records.

### Configuration and infrastructure

- `TRUSTED_PROXIES_CIDR` empty or a real range, never `*`. `APP_DEBUG=false` outside development.
- `.env*` files are not tracked (only `.example` and `.testing`).
- Compose, nginx, deploy scripts and workflows: `.claude/rules/deployment.md`,
  `.claude/rules/ci-cd-troubleshooting.md`. Workflows that deploy run only by hand.
- Dependency audits: see "Automated Scanning" in [`README.md`](README.md).
