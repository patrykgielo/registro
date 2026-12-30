# Security Audit Specialist — Project Memory

## Incidents
- 2026-03-14: RoleDoesNotExist — assignRole('admin') crash on fresh DB, fix: Role::firstOrCreate()
- 2026-03-17: RefreshDatabase wiped dev MySQL — fix: .env.testing, deny permissions, hook
- 2026-08-07: a tinker check wrote to the developers' database (reverted). Verification never writes there; a real value is read in a test on SQLite

## Audits
- [project_registro_role_escalation_guard.md](project_registro_role_escalation_guard.md) — feature/user-role-escalation-guard audit (2026-08-07): guard is sound, one hygiene gap (case-sensitivity) confirmed non-exploitable
- [project_post_login_return_audit.md](project_post_login_return_audit.md) — feature/post-login-return audit (2026-08-17): IntendedDestination/CustomerLandingUrl safe; security rests entirely on consume()'s independent host+path recheck, capture()'s auth-chain refresh branch skips it (fragile, not exploitable today)

## Security Controls
- PreToolUse hook blocks: migrate:fresh/reset/refresh, db:wipe, FILESYSTEM_DISK=local
- .env.testing committed — forces SQLite for tests
- Spatie Roles: firstOrCreate() pattern mandatory
- CSRF protection on all booking endpoints

## Architecture Security
- Multi-tenant: `BelongsToOrganization` scopes queries in HTTP requests; it does not filter in console commands and queued jobs
- Module gating: TenantFeature::active() checks
- Panels: /platform (super-admin) vs /admin (tenant-scoped)
- No direct main/develop commits (hook enforced)

## Process
- No excused test failures (2026-12-29): every failure is a regression
- Deploy workflows run only by hand; `test.yml` runs on every pull request into `develop`
