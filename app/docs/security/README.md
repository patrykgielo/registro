# Security Documentation Hub

Complete security documentation for the Registro application.

---

## Quick Links

### Baseline & Compliance
- [Security Baseline](baseline.md) - Snapshot from the audit of 2025-12-10 (historical, not updated)
- [Audit Reports](audit-reports/) - Historical security audits

### Known Issues
- [VULN-001: Missing Rate Limiting](vulnerabilities/VULN-001-missing-rate-limiting.md) (MEDIUM — FIXED)
- [VULN-002: No Audit Logging](vulnerabilities/VULN-002-no-audit-logging.md) (MEDIUM)
- [VULN-003: Root-Domain Tenant Isolation Bypass](vulnerabilities/VULN-003-root-domain-tenant-bypass.md) (CRITICAL — FIXED, Layers 1-6)
- [VULN-004: Template Rendering SSTI → RCE](vulnerabilities/VULN-004-template-rendering-rce.md) (CRITICAL — FIXED)
- [VULN-005: Cart/Rental Overselling Race](vulnerabilities/VULN-005-cart-rental-overselling-race.md) (CRITICAL — FIXED)
- [VULN-006: Tenant-Scoping Gaps](vulnerabilities/VULN-006-tenant-scoping-gaps.md) (HIGH — FIXED)
- [VULN-007: P24 Payment Reconciliation Gaps](vulnerabilities/VULN-007-payment-reconciliation.md) (HIGH — FIXED)
- [VULN-008: Audit Log PII Protection](vulnerabilities/VULN-008-audit-log-pii-protection.md) (MEDIUM — FIXED)
- [VULN-009: Low-Severity Cleanup Batch](vulnerabilities/VULN-009-low-severity-cleanup.md) (LOW — FIXED)
- [VULN-010: Throttle Bucket Over-Sharing (Auth + Checkout)](vulnerabilities/VULN-010-throttle-bucket-over-sharing.md) (MEDIUM — FIXED)

### Review guide
- [Security review guide](review-guide.md) - when a review is required, the project checklist, where findings go

### Project Patterns
- [Livewire Tenant Isolation](patterns/livewire-tenant-isolation.md)
- [Role Escalation Guard (UserResource/RoleResource)](patterns/role-escalation-guard.md)
- [Resource Authorization Layer (BaseResource)](patterns/resource-authorization.md)

---

## Security Status (snapshot of 2025-12-10)

**Last Audit**: 2025-12-10
**Risk Score**: 72/100 (MODERATE-LOW)
**Deployment Status**: ✅ APPROVED

| Severity | Count | Status |
|----------|-------|--------|
| CRITICAL | 0 | None |
| HIGH | 0 | None |
| MEDIUM | 2 | Non-blocking |
| LOW | 3 | Informational |

**OWASP Compliance**: 80% (8/10 fully passed)

---

## Quick Start

A security review is a read-only step of the normal process. The reviewer is the
`agent-security-audit-specialist` agent; it reads the change and its callers and reports
findings with a scenario. It does not fix code and does not write files here.

When a review is required, what the reviewer checks and what happens to a finding:
[review-guide.md](review-guide.md).

---

## Recent Changes (v0.6.2 - Booking Wizard, snapshot of 2025-12-10)

### New Endpoints
- POST `/booking/step/{step}` - Store wizard step data
- POST `/booking/confirm` - Create appointment
- GET `/booking/confirmation/{appointment}` - Show confirmation
- GET `/booking/ical/{appointment}` - Download calendar file
- POST `/booking/save-progress` - AJAX session save
- GET `/booking/unavailable-dates` - Calendar availability

### Security Highlights
✅ No SQL injection vulnerabilities (Eloquent ORM used throughout)
✅ Authorization checks on appointment viewing/download
✅ CSRF protection enabled on all POST routes
✅ iCal injection prevention (RFC 5545 escaping)
✅ Race condition mitigation (re-check slot availability)

### Recommendations
⚠️ Add rate limiting to booking endpoints (P2)
⚠️ Add audit logging for booking events (P2)
ℹ️ Cache unavailable dates for performance (P2)

**Full Report**: [2025-12-10 Pre-Deployment Audit](audit-reports/2025-12-10-pre-deployment-booking-wizard.md)

---

## Documentation Structure

```
app/docs/security/
├── README.md                          # This file
├── review-guide.md                    # Checklist for a review, where findings go
├── lifecycle-security-decisions.md    # Decisions about the account and data lifecycle
├── baseline.md                        # Snapshot of 2025-12-10 (historical)
├── vulnerabilities/                   # Issue write-ups (VULN-001 ... VULN-010), status in each file
├── audit-reports/                     # Historical audits
└── patterns/                          # How a protection works and how to keep it
    ├── livewire-tenant-isolation.md
    ├── resource-authorization.md
    └── role-escalation-guard.md
```

---

## Vulnerability Management

### Severity Levels

See [review-guide.md](review-guide.md#what-a-finding-is).

### Workflow

1. **Detection**: a review or a report names the issue, with a scenario
2. **Check**: the finding is confirmed in the code before it is registered
3. **Registration**: in the private issue tracker, with a severity. Not in this repository:
   it is public, and an open issue is never described here
4. **Fix**: through the normal process, with a test that fails on the old code
5. **Second review** of the fix
6. **Description**: after the fix is merged, the defence may be documented in `patterns/`
   or the history of the issue in `vulnerabilities/`

---

## OWASP Top 10 2021 Coverage (snapshot of 2025-12-10)

| Category | Status | Notes |
|----------|--------|-------|
| **A01: Broken Access Control** | ✅ PASSED | Authorization checks on appointment endpoints |
| **A02: Cryptographic Failures** | ✅ PASSED | No plaintext secrets, proper encryption |
| **A03: Injection** | ✅ PASSED | Eloquent ORM, no raw queries, iCal escaping |
| **A04: Insecure Design** | ⚠️ PARTIAL | Missing rate limiting on booking routes |
| **A05: Security Misconfiguration** | ✅ PASSED | Laravel defaults, CSRF enabled |
| **A06: Vulnerable Components** | ℹ️ INFO | Run `composer audit` and `npm audit` regularly |
| **A07: Authentication Failures** | ✅ PASSED | Auth middleware on all protected routes |
| **A08: Data Integrity Failures** | ℹ️ INFO | Calendar generation secure, download headers set |
| **A09: Logging/Monitoring** | ⚠️ PARTIAL | No audit logging for booking events |
| **A10: SSRF** | ✅ PASSED | No external HTTP requests from user input |

**Compliance**: 80% (8/10 fully passed, 2/10 partial with recommendations)

---

## Laravel-Specific Security (snapshot of 2025-12-10)

### Patterns Used

✅ **Eloquent ORM** - SQL injection prevention (no raw queries)
✅ **Laravel Validation** - Input sanitization
✅ **Auth Middleware** - Authentication on protected routes
✅ **Manual Authorization** - IDOR prevention (user ownership checks)
✅ **CSRF Protection** - VerifyCsrfToken middleware
✅ **Blade Escaping** - XSS prevention ({{ }} auto-escapes)

### Future Enhancements

⚠️ **Authorization Policies** - Replace manual checks with policies
⚠️ **Rate Limiting** - Add throttle middleware to booking routes
⚠️ **Audit Logging** - Log security-critical events
⚠️ **Session Regeneration** - Prevent session fixation on login

---

## Infrastructure Security

### Docker

**Status**: Mixed
- ✅ PHP-FPM not exposed (internal network only)
- ✅ Nginx HTTPS enforced (Let's Encrypt SSL)
- ⚠️ MySQL port exposed (3306) - Mitigated by UFW firewall
- ⚠️ Redis port exposed (6379) - Mitigated by UFW firewall

**Mitigation**: UFW firewall blocks external access (ADR-007)

### VPS Hardening

✅ **UFW Firewall**: Active (ports 22, 80, 443 allowed)
✅ **SSH**: Key-based authentication (password disabled)
✅ **SSL/HTTPS**: Let's Encrypt certificates (ADR-014)
✅ **HSTS**: Enabled (max-age=31536000)
✅ **Security Headers**: X-Frame-Options, X-Content-Type-Options, etc.

### CI/CD Security

✅ **GitHub Actions**: Secret scanning (GitGuardian)
✅ **Actions Pinned**: Commit hashes (supply chain security)
⚠️ **Automated Audits**: Not yet configured (recommendation: add to workflow)

---

## Compliance

### GDPR

✅ **User Consent**: Tracked (notify_email, notify_sms fields)
✅ **Data Minimization**: Only necessary fields collected
✅ **Right to Access**: Users can view own bookings
⚠️ **Audit Logging**: Needed for data processing activities (P2)
✅ **Right to Erasure**: Implemented in profile deletion flow

### PCI DSS (Future)

❌ **Not Applicable**: No payment processing yet
⚠️ **Future**: If payments added, full PCI DSS compliance required

---

## Contact & Escalation

### Security Issues

**Email**: security@registro.com (if production)
**Development**: registro-dev@example.com

### Escalation Procedure

1. **CRITICAL**: Immediate notification to team lead + deployment freeze
2. **HIGH**: Notify within 4 hours, fix within 48 hours
3. **MEDIUM**: Fix within 30 days
4. **LOW**: Include in next sprint

### Bug Bounty (Future)

**Status**: Not yet active
**Scope**: TBD when application goes live

---

## Automated Scanning

**Added 2026-08-16, report-only:** `composer audit --locked` runs as a step in the `lint` job of
`.github/workflows/test.yml` and the `test` job of `deploy-production.yml`, and a Trivy OS-package scan of the built
image runs as a step in `deploy-production.yml`'s `build` job. Neither is scheduled: `test.yml` runs on every
pull request into `develop` and by hand, `deploy-production.yml` only by hand (see the top of
`.github/workflows/RELEASE_PROCESS.md`), and neither fails the pipeline yet. Findings go to the
run's job summary; see the 2026-08-16 entry in `.claude/rules/ci-cd-troubleshooting.md` for the
counts measured on this repo and how to make either check blocking.

### Commands (manual, ad hoc)

```bash
# Composer dependency audit (same command CI runs)
composer audit --locked

# npm dependency audit
npm audit --audit-level=moderate

# Docker image CVE scan (same tool CI runs, against a locally built image)
docker build --build-arg OPCACHE_MODE=production -t registro:local . && \
  trivy image --vuln-type os registro:local

# Laravel security check
php artisan security:check  # If package installed
```

### Scheduled Scans (Future)

**Weekly**: Automated dependency audit (GitHub Actions) — not yet true; today's `composer
audit`/Trivy steps run only when someone dispatches `test.yml` or `deploy-production.yml`
manually, not on a cron.
**Monthly**: Manual penetration testing
**Quarterly**: Third-party security audit

---

## Resources

### OWASP
- [OWASP Top 10 2021](https://owasp.org/Top10/)
- [OWASP API Security Top 10](https://owasp.org/API-Security/editions/2023/en/0x00-header/)
- [OWASP Cheat Sheet Series](https://cheatsheetseries.owasp.org/)

### Laravel Security
- [Laravel Security Best Practices](https://laravel.com/docs/12.x/security)
- [Laravel Authorization](https://laravel.com/docs/12.x/authorization)
- [Laravel Rate Limiting](https://laravel.com/docs/12.x/routing#rate-limiting)

### Tools
- [Snyk](https://snyk.io/) - Dependency scanning
- [OWASP ZAP](https://www.zaproxy.org/) - Web app security scanner
- [Docker Scout](https://docs.docker.com/scout/) - Container CVE scanning

---

**Documentation Version**: 1.0
**Last Updated**: 2025-12-10
**Next Review**: 2025-12-25
