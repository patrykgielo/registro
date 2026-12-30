#!/usr/bin/env python3
"""Which product areas change together, from the merge commits of one branch.

Each merge commit on the first-parent line of --ref counts as one pull request; its files are
sorted into areas by the path patterns below (the first match wins). Areas starting with "X "
are cross-cutting (infrastructure, documentation, translations, shared code) and do not count
as product areas. "Strict" keeps an area only if it has at least 2 files and 15% of the pull
request's product files, so an incidental touch does not count.

Input is a local git clone only. Fetch it first. Output files are refused inside a git
working tree.
"""

import sys

sys.dont_write_bytecode = True

import collections  # noqa: E402
import itertools  # noqa: E402
import json  # noqa: E402
import re  # noqa: E402
import subprocess  # noqa: E402

import common  # noqa: E402

AREAS = [
    ("X infra/deploy", r"^(scripts/|docker|Dockerfile|\.github/|tests/shell/|\.githooks/|config/(horizon|trustedproxy|database|queue|cache|logging|filesystems)\.php)"),
    ("X claude-config", r"^(\.claude/|CLAUDE\.md)"),
    ("X docs", r"^(app/docs/|docs/|docs-site/)|\.md$"),
    ("X i18n", r"^lang/"),
    ("tenancy+platform", r"Organization|Tenant|Onboarding|Offboarding|Lifecycle|Filament/Platform|platform|Provision|RequireTenant|SeedWebsite|SeedVertical|Demo"),
    ("product-admin+import", r"Catalog|ServiceResource|SavesFormPerTab|ProductCutout|Media/"),
    ("cart+checkout+payment", r"Cart|Checkout|Payment|Przelewy24|Promotion|Webhook"),
    ("availability+stock", r"RentalAvailability|ServiceUnit|ServiceLocationStock|Inventory|ReleaseExpiredHolds|Concurrency|RentalExtension|ExtensionRequest|Maintenance(Event|Service|Type)"),
    ("orders+rental-lifecycle", r"Order|RentalResource|Models/Rental\.php|RentalStatus|RentalCancel|RentalReturn|StateMachines|Protocol|views/orders"),
    ("catalogue+product-page", r"RentalController|RentalBooking|views/rentals|views/services|RentalListing|RentalCategor|Categor|ProductCard|ProductTab|ProductGrid|product-|category-card|ServiceController|Models/Service\.php|ServiceType|Rental/|components/rental|Feature/Rental|Feature/Storefront/(Product|Categor|Rental)"),
    ("appointments+staff", r"Appointment|Booking|booking|StaffSchedule|StaffVacation|StaffDate|Staff|Calendar|Vehicle|CarBrand|CarModel|ServiceArea|serviceAreaMap|Employee|DurationInput"),
    ("cms+blocks+menu", r"Cms|cms|Block|block|Section|section|ContentGrid|content-grid|Page(Resource|Controller|Observer|Layout|Type)|Models/Page|Resources/Pages|Post|Portfolio|portfolio|Builder|LinkPicker|LinkTarget|LinkRef|LinkWarning|link-target|SafeLink|MenuItem|MenuEditor|menu-editor|MenuLocation|Navigation|/nav/|navigation|purifier|prose-typography|TemplateKey|VisualChoice"),
    ("locations+hours", r"Location|Branch|branch|Opening|WeeklyHours|PolishHolidays|opening-"),
    ("storefront-shell+home+seo", r"layouts/|components/layout|ContactBar|ContactChrome|ContactDetails|contact-bar|contact-dock|Feature/Contact|home|welcome|Seo|Sitemap|Storefront|storefront|errors/|Terminology|Money"),
    ("design-system+ui-kit", r"design-tokens|tailwind|design-system|component-registry|components/(ui|ios|interactive)|css/app\.css|js/app\.js|DesignHub|design-hub|ColorScale|BrandContrast|brand-logo|Logo|vite\.config|Heroicons|css/filament|filament-admin|package(-lock)?\.json"),
    ("account+auth+gdpr", r"Auth|Login|Password|Profile|profile|UserAddress|UserConsent|Gdpr|AccountDeletion|AccountAnonym|AccountClosure|Verification|Register|DataExport|views/auth"),
    ("notifications+email+sms", r"Notification|Email|Sms|Reminder|Mail|Suppression|emails/|mail/|Channels/"),
    ("inquiries+contact-forms", r"Inquir|inquir|Waitlist"),
    ("analytics+statistics", r"Analytics|Statistic|statistics|tracker|charts|BookingStats|EventTracking"),
    ("admin-settings+users+roles", r"SystemSettings|Settings|Setting\.php|system-settings|Role|UserResource|CustomerResource|AuditLog|Audit|Maintenance|maintenance|Permission|permission|EnsureSuperAdmin|Models/User\.php|UserObserver|HasGroupedSettings|Security|security|Middleware|IpBucket|Rules/"),
    ("X framework/shared", r"^(composer\.|bootstrap/|config/|routes/|app/Providers/|phpunit|tests/(TestCase|Pest|Support)|database/(seeders|factories)|app/Http/Kernel|app/Models/Concerns|app/Traits|app/Filament/Resources/BaseResource|public/)"),
    ("X migrations-misc", r"^database/migrations/"),
]
AREAS = [(name, re.compile(pattern)) for name, pattern in AREAS]
UNSORTED = "?? other"


def area(path):
    for name, pattern in AREAS:
        if pattern.search(path):
            return name
    return UNSORTED


def is_product(name):
    return not name.startswith("X") and not name.startswith("??")


def percent(part, whole):
    return round(100 * part / whole)


def main():
    parser = common.parser_for(__doc__)
    common.add_window_args(parser)
    parser.add_argument("--repo", metavar="DIR", default=".", help="local clone (default: here)")
    parser.add_argument("--ref", default="origin/develop", help="branch whose merge commits are analysed (default: %(default)s)")
    parser.add_argument("--json-out", metavar="FILE", help="also write the pair and area counts as JSON")
    args = parser.parse_args()
    window = common.Window(args.since, args.until)
    common.check_outputs([("--out", args.out), ("--json-out", args.json_out)], force=args.force)

    def git(*argv):
        try:
            done = subprocess.run(["git", "-C", args.repo, *argv], capture_output=True, text=True, encoding="utf-8")
        except OSError as error:
            common.die("cannot run git: %s" % error)
        if done.returncode != 0:
            common.die("git %s failed: %s" % (argv[0], done.stderr.strip()[:600]))
        return done.stdout

    # Explicit timestamps: git reads a bare date as "that day, at the current time of day".
    bounds = []
    if window.since is not None:
        bounds.append("--since=" + window.iso(window.since))
    until = [] if window.until is None else ["--until=" + window.iso(window.until)]
    tip = git("rev-list", "-1", "--first-parent", *until, args.ref, "--").strip()
    if not tip:
        common.die("%s has no commit up to the end of the window" % args.ref)
    merges = git("log", args.ref, "--first-parent", "--merges", "--format=%H", *bounds, *until, "--").split()
    if not merges:
        common.die("no merge commits on %s in the window" % args.ref)

    prs = []
    unsorted_files = collections.Counter()
    file_hits = collections.Counter()
    for commit in merges:
        files = [f for f in git("diff", "--name-only", commit + "^1", commit, "--").split("\n") if f]
        areas = collections.Counter()
        for path in files:
            name = area(path)
            areas[name] += 1
            if name == UNSORTED:
                unsorted_files[path] += 1
            if not name.startswith("X"):
                file_hits[path] += 1
        prs.append(areas)

    print(window.describe())
    print("PR merges analysed:", len(prs))
    product = [p for p in ({a for a in areas if is_product(a)} for areas in prs) if p]
    print("PRs touching product areas:", len(product), " docs/infra/config-only:", len(prs) - len(product))
    if product:
        spread = collections.Counter(min(len(p), 5) for p in product)
        print(
            "number of product areas per PR (5=5+):", dict(sorted(spread.items())), " share 1 area:",
            percent(spread[1], len(product)), "%  2:", percent(spread[2], len(product)), "% 3+:",
            percent(sum(v for k, v in spread.items() if k >= 3), len(product)), "%",
        )
    strict = []
    for areas in prs:
        own = {a: n for a, n in areas.items() if is_product(a)}
        total = sum(own.values())
        if not total:
            continue
        strict.append({a for a, n in own.items() if n >= 2 and n / total >= 0.15} or {max(own, key=own.get)})
    strict_spread = collections.Counter(min(len(p), 4) for p in strict)
    if strict:
        print(
            "STRICT (area needs >=2 files and >=15% of PR's product files):", dict(sorted(strict_spread.items())),
            " 1 area:", percent(strict_spread[1], len(strict)), "%",
        )

    touched = collections.Counter(a for p in product for a in sorted(p))
    tree = collections.Counter(area(f) for f in git("ls-tree", "-r", "--name-only", tip).split("\n") if f)
    print("\narea: PRs touching | files in tree | solo PRs (strict)")
    solo = collections.Counter(next(iter(p)) for p in strict if len(p) == 1)
    for name, count in touched.most_common():
        print("  %-30s %3d | %4d | %d" % (name, count, tree[name], solo[name]))
    for name in ("X infra/deploy", "X claude-config", "X docs", "X i18n", "X framework/shared", "X migrations-misc", UNSORTED):
        print("  %-30s %3d | %4d" % (name, sum(1 for areas in prs if name in areas), tree[name]))

    pairs = collections.Counter()
    for p in strict:
        for pair in itertools.combinations(sorted(p), 2):
            pairs[pair] += 1
    print("\ntop strict co-change pairs:")
    for (a, b), count in pairs.most_common(18):
        print("  %2d  %s  <->  %s" % (count, a, b))
    print("\nhot files (product, touched by most PRs):")
    for path, count in file_hits.most_common(22):
        print("  %2d %s  [%s]" % (count, path, area(path)))
    print("\nunclassified top:", unsorted_files.most_common(25))

    if args.json_out:
        try:
            with open(args.json_out, "w", encoding="utf-8") as handle:
                json.dump(
                    dict(pairs=[(a, b, n) for (a, b), n in pairs.items()], cnt=touched, tree=tree, dist=strict_spread, solo=solo),
                    handle,
                )
        except OSError as error:
            common.die("cannot write --json-out: %s" % error)
    return args.out


if __name__ == "__main__":
    common.run(main)
