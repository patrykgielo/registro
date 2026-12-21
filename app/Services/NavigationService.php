<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Organization;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkResolver;
use App\Support\Cms\MenuTree;
use Illuminate\Support\Facades\Cache;

/**
 * Service for the storefront navigation menus.
 *
 * The menu is ONE tree per location (header, footer) kept in `menu_items` and edited as a whole
 * ({@see MenuTree}); nothing else feeds it. Pages join it through `Page::$show_in_menu`, which adds the page
 * to the tree ({@see \App\Support\Cms\PageMenuSync}).
 *
 * What is cached is the finished, tenant-specific tree of `{label, href, children[{label, href}]}` with
 * RELATIVE paths where the target is the site itself: no host (a stack answering on two hosts would
 * otherwise serve the warming request's host) and no "active" flag (that depends on the request that
 * reads the cache, see {@see isActive()}). Entries whose target is unavailable are not in it at all.
 * The cache is cleared when the tree, a page or the things an entry points at change (see
 * {@see \App\Observers\LinkTargetObserver}); the TTL bounds the rest (a promotion running out).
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
     * v3: a tree (`children`, `href` may be null for a heading) instead of a flat list.
     */
    private const CACHE_VERSION = 'v3';

    /**
     * The menu of the current tenant for one location, as the storefront renders it.
     *
     * @param  string  $location  Menu location ('header', 'footer')
     * @return array<int, array{label: string, href: string|null, children: array<int, array{label: string, href: string}>}>
     */
    public function getMenuTree(string $location = 'header'): array
    {
        return Cache::remember(
            $this->cacheKey($location),
            self::CACHE_TTL,
            function () use ($location): array {
                $tenant = $this->requestTenant();

                if ($tenant === null) {
                    return [];
                }

                return $this->resolveNodes(app(MenuTree::class)->nodes($tenant, $location), $tenant);
            }
        );
    }

    /**
     * Turns tree nodes (stored ones or an unsaved draft) into what the storefront renders. The ONE place
     * that decides what is shown:
     *
     *  - an inactive node (and everything under it) is left out;
     *  - a link whose target is unavailable (deleted, hidden, expired, another tenant's, no usable
     *    address) is left out; a heading never has an address of its own;
     *  - a node with available children is kept even when its own address is unavailable - it then
     *    renders as a label without a link; a node with no address and no available children is left out;
     *  - the children are one level (links only).
     *
     * @param  array<int, array<string, mixed>>  $nodes  normalised nodes, see {@see MenuTree::normalise()}
     * @param  bool  $withKeys  keep each node's `key` (the editor maps the result back to its rows)
     * @return array<int, array{label: string, href: string|null, children: array<int, array{label: string, href: string}>, key?: string}>
     */
    public function resolveNodes(array $nodes, Organization $tenant, bool $withKeys = false): array
    {
        $resolver = app(LinkResolver::class);
        $resolver->allowUpTo(MenuTree::MAX_REFS);
        $resolver->warm($this->pointers($nodes), $tenant);

        $tree = [];

        foreach ($nodes as $node) {
            if (! ($node['is_active'] ?? true) || trim((string) ($node['label'] ?? '')) === '') {
                continue;
            }

            $children = [];

            foreach ($node['children'] ?? [] as $child) {
                $href = ($child['is_active'] ?? true) && trim((string) ($child['label'] ?? '')) !== ''
                    ? $this->ownHref($child, $tenant, $resolver)
                    : null;

                if ($href !== null) {
                    $children[] = ['label' => (string) $child['label'], 'href' => $href] + ($withKeys ? ['key' => (string) ($child['key'] ?? '')] : []);
                }
            }

            $href = $this->ownHref($node, $tenant, $resolver);

            if ($href === null && $children === []) {
                continue;
            }

            $tree[] = ['label' => (string) $node['label'], 'href' => $href, 'children' => $children]
                + ($withKeys ? ['key' => (string) ($node['key'] ?? '')] : []);
        }

        return $tree;
    }

    /**
     * The address a node's own link leads to, or null when it has none the public site would render.
     *
     * @param  array<string, mixed>  $node
     */
    public function ownHref(array $node, Organization $tenant, ?LinkResolver $resolver = null): ?string
    {
        if (($node['kind'] ?? 'link') === 'heading') {
            return null;
        }

        $url = $node['url'] ?? null;
        $href = ($resolver ?? app(LinkResolver::class))->hrefFor(is_string($url) ? $url : null, $node['url_ref'] ?? null, $tenant);

        return $href === null || $href === '#' ? null : $href;
    }

    /**
     * Header and footer entries as one flat list (top level, then its children): for the old, unused
     * footer layout that has no room for a hierarchy.
     *
     * @param  array<int, array{label: string, href: string|null, children: array<int, array{label: string, href: string}>}>  $tree
     * @return array<int, array{label: string, href: string}>
     */
    public function flatten(array $tree): array
    {
        $flat = [];

        foreach ($tree as $node) {
            if ($node['href'] !== null) {
                $flat[] = ['label' => $node['label'], 'href' => $node['href']];
            }

            foreach ($node['children'] as $child) {
                $flat[] = $child;
            }
        }

        return $flat;
    }

    /**
     * The footer as columns. A top-level entry WITH children is a column: its label is the column title
     * (a link when it has an address) and the children are the links under it. Top-level links without
     * children - what every footer looked like before the tree - are gathered into ONE column titled
     * `$looseTitle`, placed where the first of them stands. A heading with nothing under it is not in the
     * tree, so it never makes an empty column.
     *
     * @param  array<int, array{label: string, href: string|null, children: array<int, array{label: string, href: string}>}>  $tree
     * @return array<int, array{title: string, href: string|null, links: array<int, array{label: string, href: string}>}>
     */
    public function footerColumns(array $tree, string $looseTitle): array
    {
        $columns = [];
        $looseAt = null;

        foreach ($tree as $node) {
            if ($node['children'] !== []) {
                $columns[] = ['title' => $node['label'], 'href' => $node['href'], 'links' => $node['children']];

                continue;
            }

            if ($node['href'] === null) {
                continue;
            }

            if ($looseAt === null) {
                $columns[] = ['title' => $looseTitle, 'href' => null, 'links' => []];
                $looseAt = array_key_last($columns);
            }

            $columns[$looseAt]['links'][] = ['label' => $node['label'], 'href' => $node['href']];
        }

        return $columns;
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
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array<int, LinkRef>
     */
    private function pointers(array $nodes): array
    {
        $refs = [];

        foreach ($nodes as $node) {
            foreach ([$node, ...($node['children'] ?? [])] as $entry) {
                $ref = LinkRef::fromMixed($entry['url_ref'] ?? null);

                if ($ref !== null && $ref->isKnown()) {
                    $refs[] = $ref;
                }
            }
        }

        return $refs;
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
