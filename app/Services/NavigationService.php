<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MenuLocation;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Page;
use App\Support\Cms\LinkResolver;
use App\Support\Settings\SettingsManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Service for managing frontend navigation menus.
 *
 * The menu is merged from two sources on ONE numeric scale (`pages.menu_order` / `menu_items.sort`,
 * lower = higher): CMS pages flagged `show_in_menu` (as before) and `MenuItem` entries - the
 * catalogue, a category, an external address - that need no page. See {@see compose()} for the rules.
 *
 * What is cached is the finished, tenant-specific list of `{label, href}` with RELATIVE paths: no host
 * (a stack answering on two hosts would otherwise serve the warming request's host) and no "active"
 * flag (that depends on the request that reads the cache, see {@see isActive()}).
 * Cache is invalidated when pages, menu items or the things a menu item points at change
 * (see {@see \App\Observers\LinkTargetObserver}); the TTL bounds the rest (a promotion running out).
 */
class NavigationService
{
    /**
     * Cache TTL in seconds (30 minutes).
     */
    private const CACHE_TTL = 1800;

    /**
     * Part of the cache key. Bump it when the SHAPE of a cached entry changes: a reader of the new
     * shape must never meet an old entry (it would 500 every public page until the TTL ran out).
     */
    private const CACHE_VERSION = 'v2';

    private const SOURCE_PAGE = 'page';

    private const SOURCE_LINK = 'link';

    /**
     * Get menu items for a specific location.
     *
     * @param  string  $location  Menu location ('header', 'footer')
     * @return Collection<int, array{label: string, href: string}>
     */
    public function getMenuItems(string $location = 'header'): Collection
    {
        return Cache::remember(
            $this->cacheKey($location),
            self::CACHE_TTL,
            fn () => $this->compose($location, $this->requestTenant())['items']
                ->map(fn (array $item) => ['label' => $item['label'], 'href' => $item['href']])
                ->values()
        );
    }

    /**
     * The merged menu for one tenant and location, plus what was left out and why (the panel preview).
     *
     *  - pages: `published()`, `show_in_menu`, location or `both` (unchanged);
     *  - menu items: active, location or `both`, with an EXPLICIT organization filter (the model's
     *    global scope does nothing in the console and fails open on routes without a tenant) and
     *    read only when a tenant is known; a pointer to an unreachable target, or no usable address,
     *    leaves the entry out of the menu;
     *  - an address that appears twice: the menu item wins over the page (an explicit choice beats a
     *    historical flag) - this also covers a stand-in page "wypozyczalnia" next to a catalogue item;
     *  - order: `sort`, then pages before menu items, then id.
     *
     * @return array{items: Collection<int, array{label: string, href: string, sort: int, source: string, id: int}>, skipped: Collection<int, array{label: string, source: string, reason: string}>}
     */
    public function compose(string $location, ?Organization $tenant): array
    {
        $skipped = collect();

        $links = $tenant === null ? collect() : $this->linkItems($location, $tenant, $skipped);
        $pages = $this->pageItems($location, $tenant);

        $claimed = $links->map(fn (array $item) => $this->normalise($item['href']))->all();

        $pages = $pages->reject(function (array $item) use ($claimed, $skipped): bool {
            if (! in_array($this->normalise($item['href']), $claimed, true)) {
                return false;
            }

            $skipped->push([
                'label' => $item['label'],
                'source' => self::SOURCE_PAGE,
                'reason' => 'duplikat — pozycja menu ma ten sam adres',
            ]);

            return true;
        });

        $items = $pages->concat($links)->sortBy([
            ['sort', 'asc'],
            ['source', 'desc'], // 'page' > 'link' alphabetically, so desc = pages first
            ['id', 'asc'],
        ])->values();

        return ['items' => $items, 'skipped' => $skipped->values()];
    }

    /**
     * Whether a menu entry points at the page being viewed. Decided per request, never cached.
     */
    public function isActive(string $href): bool
    {
        if (str_starts_with($href, '/')) {
            // path() is "/" on the home page: ltrim first, or the result would be "//".
            return $this->normalise($href) === $this->normalise('/'.ltrim(request()->path(), '/'));
        }

        return $this->normalise($href) === $this->normalise(request()->url());
    }

    /**
     * Clear navigation cache for all locations.
     *
     * @param  int|null  $tenantId  Explicit tenant id to clear. Pass this when the caller
     *                              already knows the exact tenant a change belongs to (e.g.
     *                              a model observer working off $model->organization_id) —
     *                              relying on the ambient TenantFeature::currentTenant() there
     *                              would clear the WRONG bucket for console/queue writes that
     *                              have no resolved "current" tenant. Left null for
     *                              caller-context clears (admin panel action, tests).
     */
    public function clearCache(?int $tenantId = null): void
    {
        Cache::forget($this->cacheKey('header', $tenantId));
        Cache::forget($this->cacheKey('footer', $tenantId));
    }

    /**
     * @param  Collection<int, array{label: string, source: string, reason: string}>  $skipped
     * @return Collection<int, array{label: string, href: string, sort: int, source: string, id: int}>
     */
    private function linkItems(string $location, Organization $tenant, Collection $skipped): Collection
    {
        $resolver = app(LinkResolver::class);

        $entries = MenuItem::withoutGlobalScope('organization')
            ->where('menu_items.organization_id', $tenant->id)
            ->where('menu_items.is_active', true)
            ->whereIn('menu_items.location', [$location, MenuLocation::BOTH->value])
            ->orderBy('menu_items.sort')
            ->orderBy('menu_items.id')
            ->get();

        // One query per pointer type for the whole menu, not one per entry.
        $resolver->warm($entries->map(fn (MenuItem $entry) => $entry->pointer())->filter(), $tenant);

        $items = collect();

        foreach ($entries as $entry) {
            $href = $resolver->hrefFor($entry->url, $entry->url_ref, $tenant);

            if ($href === null || $href === '#') {
                $skipped->push([
                    'label' => $entry->label,
                    'source' => self::SOURCE_LINK,
                    'reason' => $href === null
                        ? 'cel jest niedostępny: '.($this->reason($resolver, $entry, $tenant) ?? 'nie ma go na stronie')
                        : 'brak poprawnego adresu',
                ]);

                continue;
            }

            $items->push([
                'label' => $entry->label,
                'href' => $href,
                'sort' => $entry->sort,
                'source' => self::SOURCE_LINK,
                'id' => $entry->id,
            ]);
        }

        return $items;
    }

    /**
     * @return Collection<int, array{label: string, href: string, sort: int, source: string, id: int}>
     */
    private function pageItems(string $location, ?Organization $tenant): Collection
    {
        // The homepage of THIS tenant, read explicitly (Page::$is_homepage reads the ambient tenant).
        $homepageId = $tenant === null
            ? null
            : app(SettingsManager::class)->getForOrganization('cms.homepage_page_id', $tenant);
        $homepageId = is_numeric($homepageId) ? (int) $homepageId : null;

        return Page::query()
            ->when($tenant !== null, fn ($query) => $query->where('pages.organization_id', $tenant->id))
            ->published()
            ->where('show_in_menu', true)
            ->where(function ($query) use ($location) {
                $query->where('menu_location', $location)
                    ->orWhere('menu_location', MenuLocation::BOTH->value);
            })
            ->orderBy('menu_order')
            ->orderBy('id')
            ->select('id', 'title', 'slug', 'menu_label', 'menu_order')
            ->get()
            ->map(fn (Page $page) => [
                'label' => $page->menu_label ?: $page->title,
                'href' => ($homepageId !== null ? $homepageId === $page->id : $page->is_homepage) ? '/' : route('page.show', $page->slug, false),
                'sort' => (int) $page->menu_order,
                'source' => self::SOURCE_PAGE,
                'id' => $page->id,
            ]);
    }

    private function reason(LinkResolver $resolver, MenuItem $entry, Organization $tenant): ?string
    {
        $pointer = $entry->pointer();

        return $pointer === null ? null : $resolver->resolve($pointer, $tenant)->reason;
    }

    /**
     * Comparable form of an address: path only (no fragment), no trailing slash, host in lower case.
     */
    private function normalise(string $href): string
    {
        $href = explode('#', $href, 2)[0];

        if ($href === '') {
            return '#';
        }

        if (preg_match('#^(https?)://([^/?]+)(.*)$#i', $href, $m) === 1) {
            $href = strtolower($m[1]).'://'.strtolower($m[2]).$m[3];
        }

        $query = '';

        if (str_contains($href, '?')) {
            [$href, $query] = explode('?', $href, 2);
            $query = '?'.$query;
        }

        if (strlen($href) > 1 && str_ends_with($href, '/') && ! preg_match('#^https?://[^/]+/$#', $href)) {
            $href = rtrim($href, '/');
        }

        return $href.$query;
    }

    /**
     * Tenant-scoped cache key (fixes cross-tenant navigation leak on shared stack).
     *
     * Mirrors the pattern in ServiceAreaValidator::cacheKey() — the query behind
     * compose() is already correctly scoped (explicit organization_id for menu items,
     * the model scope for pages), but that scoping is on the RESULT, not the cache KEY,
     * and the key is what decides who gets served that result. A bare key without the
     * tenant meant the first tenant to warm it for up to CACHE_TTL dictated every other
     * tenant's menu.
     *
     * Falls back to a shared 'none' bucket when no tenant is resolved. Unlike
     * ServiceAreaValidator's routes (behind RequireTenant), navigation renders on every
     * public page INCLUDING the root domain, where there genuinely is no tenant — so the
     * fallback bucket is reachable in normal operation, not just console/edge cases, and
     * must not leak tenant-specific content into it.
     *
     * Deliberately reads the request attribute directly instead of
     * TenantFeature::currentTenant() (the ServiceAreaValidator pattern this otherwise
     * mirrors) — currentTenant()'s 3rd fallback branch reads session('tenant_id'), which
     * ResolveTenant writes on EVERY subdomain visit, including anonymous ones. A visitor
     * who merely browsed tenant A's subdomain earlier in the same browser session and then
     * lands on the root domain would have their session's stale tenant id resolve here,
     * serving A's cached menu on what is supposed to be a neutral, tenant-less page —
     * empirically confirmed while writing this fix's own tests (see
     * NavigationCacheTenantIsolationTest's class docblock). This is the same failure class
     * already fixed in routes/web.php's home route and documented across VULN-003
     * Layers 1/2/5 — see that route's own "public home route" docblock and
     * models.md's "tenant_resolution_attempted" section.
     */
    private function cacheKey(string $location, ?int $tenantId = null): string
    {
        $tenantId ??= $this->requestTenant()?->id;

        return 'navigation.menu.'.self::CACHE_VERSION.".{$location}.".($tenantId ?? 'none');
    }

    private function requestTenant(): ?Organization
    {
        try {
            $tenant = app('request')->attributes->get('tenant');

            return $tenant instanceof Organization ? $tenant : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
