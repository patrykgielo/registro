<?php

declare(strict_types=1);

namespace App\Support\Cms;

use App\Models\Organization;
use App\Models\Page;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\Settings\SettingsManager;
use Illuminate\Routing\Exceptions\UrlGenerationException;

/**
 * Turns a stored link (`url` text + optional `url_ref` pointer) into what the public site renders.
 *
 *  - no pointer, a malformed one, or one of an UNKNOWN type -> the stored text, exactly as before the
 *    pointer existed ({@see LinkTarget::href()}: "#" for an empty / unsafe value);
 *  - a pointer to something that exists for THIS tenant and is publicly reachable -> a fresh,
 *    relative path (the stored text is ignored, even a hand-edited or hostile one);
 *  - a pointer to something deleted / hidden / expired / belonging to another tenant -> `null`: the
 *    caller renders NO element. The stored text would lead to the same 404.
 *
 * Every query carries an explicit `organization_id` - the models' global scope is a no-op in the
 * console and queue (`models.md`), and a tampered pointer to another tenant's id must be inert.
 * Registered `scoped` (one instance per request, never a singleton: the memo is tenant data).
 * Visibility mirrors each public route's own gate (the sitemap uses the same definitions).
 */
final class LinkResolver
{
    /**
     * Most DISTINCT pointers one request resolves, and most ids one query carries. Block JSON can be
     * hand-edited, imported or tampered with: a page with thousands of pointers must cost a bounded number
     * of queries, not thousands. A pointer over the limit is treated as unreachable (nothing is rendered
     * for it) - no real page comes near it.
     */
    public const MAX_REFS_PER_REQUEST = 200;

    private const IDS_PER_QUERY = 100;

    private int $resolvedRefs = 0;

    private int $limit = self::MAX_REFS_PER_REQUEST;

    /** @var array<string, LinkResolution> */
    private array $memo = [];

    /** @var array<int, int|null> */
    private array $homepageIds = [];

    /** @var array<string, int|null> `type:id` => the organization that owns it (null = nobody: deleted) */
    private array $owners = [];

    /** @var array<int, bool> */
    private array $hasVisibleServices = [];

    /**
     * @param  array<string, mixed>  $data  the array holding `$key` and `$key_ref` (a button, a block's data)
     */
    public function href(array $data, string $key, ?Organization $organization = null): ?string
    {
        $url = $data[$key] ?? null;

        return $this->hrefFor(
            is_string($url) ? $url : null,
            $data[LinkFields::refKey($key)] ?? null,
            $organization,
        );
    }

    /**
     * Raises this request's cap on distinct pointers. For callers whose input is already bounded by a limit
     * of their own - the menu tree holds at most `2 * MenuTree::MAX_NODES` nodes, checked on every save - so
     * a legitimate menu is not shown as "missing" past the generic cap meant for hand-edited block JSON.
     * Never lowers the cap.
     */
    public function allowUpTo(int $limit): void
    {
        $this->limit = max($this->limit, $limit);
    }

    /**
     * @return string|null null = the pointer is valid but its target is not reachable: render nothing
     */
    public function hrefFor(?string $url, mixed $ref, ?Organization $organization = null): ?string
    {
        $pointer = LinkRef::fromMixed($ref);

        if ($pointer === null || ! $pointer->isKnown()) {
            return LinkTarget::href($url);
        }

        $organization ??= $this->requestTenant();

        if ($organization === null) {
            return null;
        }

        return $this->resolve($pointer, $organization)->renderablePath();
    }

    public function resolve(LinkRef $ref, Organization $organization): LinkResolution
    {
        if (! $ref->isKnown()) {
            return LinkResolution::missing();
        }

        $memoKey = $this->memoKey($ref, $organization);

        if (! isset($this->memo[$memoKey])) {
            $this->warm([$ref], $organization);
        }

        return $this->memo[$memoKey] ?? LinkResolution::missing();
    }

    /**
     * Whether a pointer that is not this tenant's own leads to ANOTHER tenant's object (as opposed to a
     * deleted one). Only asked by the editor's validation; the owners of every pointer of the type that
     * the request has found missing are read in ONE query.
     */
    public function belongsToAnotherTenant(LinkRef $ref, Organization $organization): bool
    {
        if (! $ref->isKnown() || $ref->type === LinkRef::CATALOGUE) {
            return false;
        }

        if ($this->resolve($ref, $organization)->status !== LinkStatus::Missing) {
            return false;
        }

        if (! array_key_exists($ref->key(), $this->owners)) {
            $this->loadOwners($ref->type, $organization);
        }

        $owner = $this->owners[$ref->key()] ?? null;

        return $owner !== null && $owner !== $organization->id;
    }

    /**
     * The path to store as the `url` cache: set whenever the target exists, also when it is hidden.
     */
    public function cachePath(LinkRef $ref, Organization $organization): ?string
    {
        return $this->resolve($ref, $organization)->path;
    }

    /**
     * Resolves all pointers with ONE query per type (plus one for the visible ids of products /
     * promotions), however many links the page holds.
     *
     * @param  iterable<LinkRef>  $refs
     */
    public function warm(iterable $refs, Organization $organization): void
    {
        $idsByType = [];

        foreach ($refs as $ref) {
            if (! $ref->isKnown() || isset($this->memo[$this->memoKey($ref, $organization)]) || isset($idsByType[$ref->type][$ref->key()])) {
                continue;
            }

            if ($this->resolvedRefs >= $this->limit) {
                break;
            }

            $this->resolvedRefs++;
            $idsByType[$ref->type][$ref->key()] = $ref->id;
        }

        foreach ($idsByType as $type => $ids) {
            foreach (array_chunk(array_values($ids), self::IDS_PER_QUERY) as $chunk) {
                match ($type) {
                    LinkRef::CATALOGUE => $this->loadCatalogues($chunk, $organization),
                    LinkRef::PAGE => $this->loadPages($chunk, $organization),
                    LinkRef::RENTAL_CATEGORY => $this->loadCategories($chunk, $organization),
                    LinkRef::PRODUCT => $this->loadProducts($chunk, $organization),
                    LinkRef::PROMOTION => $this->loadPromotions($chunk, $organization),
                };
            }
        }
    }

    /**
     * One pass over a page's blocks: every pointer in them is loaded before the first link renders.
     * Anything that is not a list of blocks is ignored.
     */
    public function warmBlocks(mixed $blocks, ?Organization $organization = null): void
    {
        $organization ??= $this->requestTenant();

        if ($organization === null || ! is_array($blocks)) {
            return;
        }

        $this->warm(LinkFields::refs($blocks), $organization);
    }

    public static function catalogueName(string $which): string
    {
        return $which === LinkRef::CATALOGUE_RENTALS ? 'Katalog wypożyczalni' : 'Katalog usług';
    }

    private function requestTenant(): ?Organization
    {
        // The request attribute, NOT TenantFeature::currentTenant(): its session fallback can name the
        // previous visit's tenant on a root-domain page (services.md "Cache Keys").
        $tenant = request()->attributes->get('tenant');

        return $tenant instanceof Organization ? $tenant : null;
    }

    private function memoKey(LinkRef $ref, Organization $organization): string
    {
        return $organization->id.':'.$ref->key();
    }

    /**
     * @param  array<int, int|string>  $which
     */
    private function loadCatalogues(array $which, Organization $organization): void
    {
        foreach ($which as $catalogue) {
            $ref = LinkRef::catalogue((string) $catalogue);

            if ($catalogue === LinkRef::CATALOGUE_RENTALS) {
                $this->remember($ref, $organization, new LinkResolution(
                    $organization->supportsRentals() ? LinkStatus::Ok : LinkStatus::Hidden,
                    '/wypozyczalnia',
                    self::catalogueName($catalogue),
                    'katalog wypożyczalni jest wyłączony dla Twojej firmy',
                ));

                continue;
            }

            $this->remember($ref, $organization, new LinkResolution(
                $this->hasVisibleServices($organization) ? LinkStatus::Ok : LinkStatus::Hidden,
                '/uslugi',
                self::catalogueName((string) $catalogue),
                'nie ma jeszcze żadnych widocznych produktów ani usług',
            ));
        }
    }

    /**
     * @param  array<int, int|string>  $ids
     */
    private function loadPages(array $ids, Organization $organization): void
    {
        $homepageId = $this->homepageId($organization);

        $pages = Page::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->whereIn('id', $ids)
            ->get(['id', 'title', 'slug', 'published_at'])
            ->keyBy('id');

        foreach ($ids as $id) {
            $page = $pages->get($id);

            if ($page === null) {
                $this->remember(new LinkRef(LinkRef::PAGE, $id), $organization, LinkResolution::missing());

                continue;
            }

            $published = $page->published_at !== null && $page->published_at->lte(now());
            $path = $homepageId === $page->id ? '/' : $this->path('page.show', $page->slug);

            $this->remember(new LinkRef(LinkRef::PAGE, $id), $organization, new LinkResolution(
                $published && $path !== null ? LinkStatus::Ok : LinkStatus::Hidden,
                $path,
                $page->title,
                $path === null ? "adres strony „{$page->title}” jest zarezerwowany" : "strona „{$page->title}” jest nieopublikowana",
            ));
        }
    }

    /**
     * @param  array<int, int|string>  $ids
     */
    private function loadCategories(array $ids, Organization $organization): void
    {
        $categories = RentalCategory::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->whereIn('id', $ids)
            ->get(['id', 'name', 'slug', 'is_active'])
            ->keyBy('id');

        foreach ($ids as $id) {
            $category = $categories->get($id);

            if ($category === null) {
                $this->remember(new LinkRef(LinkRef::RENTAL_CATEGORY, $id), $organization, LinkResolution::missing());

                continue;
            }

            $path = $this->path('rental.category', $category->slug);

            $this->remember(new LinkRef(LinkRef::RENTAL_CATEGORY, $id), $organization, new LinkResolution(
                $category->is_active && $path !== null ? LinkStatus::Ok : LinkStatus::Hidden,
                $path,
                $category->name,
                "kategoria „{$category->name}” jest nieaktywna",
            ));
        }
    }

    /**
     * @param  array<int, int|string>  $ids
     */
    private function loadProducts(array $ids, Organization $organization): void
    {
        $base = fn () => Service::withoutGlobalScope('organization')
            ->where('services.organization_id', $organization->id)
            ->whereIn('services.id', $ids);

        // `rental_category_id` + the category: a rental item's address contains the category slug
        // (Service::publicUrl()). Loaded in one extra query for all products, with the tenant guard
        // off because the resolver runs outside a request - so the organization is spelled out here,
        // exactly as SitemapBuilder does: another tenant's category must never reach an address.
        $products = $base()
            ->with(['category' => fn ($category) => $category
                ->withoutGlobalScope('organization')
                ->where('rental_categories.organization_id', $organization->id)])
            ->get(['id', 'organization_id', 'name', 'slug', 'is_active', 'published_at', 'service_type', 'rental_category_id'])
            ->keyBy('id');
        // The same gate as the product page and the sitemap, not a re-implementation of it.
        $visible = $base()->visibleOnSite()->pluck('services.id')->flip();

        foreach ($ids as $id) {
            $product = $products->get($id);

            if ($product === null) {
                $this->remember(new LinkRef(LinkRef::PRODUCT, $id), $organization, LinkResolution::missing());

                continue;
            }

            $path = $this->productPath($product);

            $this->remember(new LinkRef(LinkRef::PRODUCT, $id), $organization, new LinkResolution(
                $visible->has($product->id) && $path !== null ? LinkStatus::Ok : LinkStatus::Hidden,
                $path,
                $product->name,
                $product->is_active
                    ? "produkt „{$product->name}” nie jest jeszcze opublikowany"
                    : "produkt „{$product->name}” jest nieaktywny",
            ));
        }
    }

    /**
     * @param  array<int, int|string>  $ids
     */
    private function loadPromotions(array $ids, Organization $organization): void
    {
        $base = fn () => Promotion::withoutGlobalScope('organization')
            ->where('promotions.organization_id', $organization->id)
            ->whereIn('promotions.id', $ids);

        $promotions = $base()->get(['id', 'title', 'slug', 'active', 'valid_from', 'valid_until'])->keyBy('id');
        $live = $base()->activeAndValid()->pluck('promotions.id')->flip();

        foreach ($ids as $id) {
            $promotion = $promotions->get($id);

            if ($promotion === null) {
                $this->remember(new LinkRef(LinkRef::PROMOTION, $id), $organization, LinkResolution::missing());

                continue;
            }

            $path = $this->path('promotion.show', $promotion->slug);

            $reason = match (true) {
                ! $promotion->active => "promocja „{$promotion->title}” jest wyłączona",
                $promotion->valid_until !== null && $promotion->valid_until->isPast() => "promocja „{$promotion->title}” już się zakończyła",
                default => "promocja „{$promotion->title}” jeszcze się nie rozpoczęła",
            };

            $this->remember(new LinkRef(LinkRef::PROMOTION, $id), $organization, new LinkResolution(
                $live->has($promotion->id) && $path !== null ? LinkStatus::Ok : LinkStatus::Hidden,
                $path,
                $promotion->title,
                $reason,
            ));
        }
    }

    private function loadOwners(string $type, Organization $organization): void
    {
        $prefix = $organization->id.':'.$type.':';
        $ids = [];

        foreach ($this->memo as $memoKey => $resolution) {
            if ($resolution->status === LinkStatus::Missing && str_starts_with($memoKey, $prefix)) {
                $id = (int) substr($memoKey, strlen($prefix));

                if (! array_key_exists($type.':'.$id, $this->owners)) {
                    $ids[] = $id;
                }
            }
        }

        $model = match ($type) {
            LinkRef::PAGE => Page::class,
            LinkRef::RENTAL_CATEGORY => RentalCategory::class,
            LinkRef::PRODUCT => Service::class,
            LinkRef::PROMOTION => Promotion::class,
            default => null,
        };

        if ($model === null || $ids === []) {
            return;
        }

        $rows = $model::withoutGlobalScope('organization')->whereIn('id', $ids)->pluck('organization_id', 'id');

        foreach ($ids as $id) {
            $owner = $rows->get($id);
            $this->owners[$type.':'.$id] = $owner === null ? null : (int) $owner;
        }
    }

    private function remember(LinkRef $ref, Organization $organization, LinkResolution $resolution): void
    {
        $this->memo[$this->memoKey($ref, $organization)] = $resolution;
    }

    private function productPath(Service $product): ?string
    {
        try {
            return $product->publicUrl(false);
        } catch (UrlGenerationException) {
            return null;
        }
    }

    private function path(string $route, string $slug): ?string
    {
        try {
            return route($route, $slug, false);
        } catch (UrlGenerationException) {
            // A slug the route's own constraint rejects (e.g. a reserved prefix): unreachable.
            return null;
        }
    }

    private function homepageId(Organization $organization): ?int
    {
        if (! array_key_exists($organization->id, $this->homepageIds)) {
            $value = app(SettingsManager::class)->getForOrganization('cms.homepage_page_id', $organization);
            $this->homepageIds[$organization->id] = is_numeric($value) ? (int) $value : null;
        }

        return $this->homepageIds[$organization->id];
    }

    private function hasVisibleServices(Organization $organization): bool
    {
        return $this->hasVisibleServices[$organization->id] ??= Service::withoutGlobalScope('organization')
            ->where('services.organization_id', $organization->id)
            ->visibleOnSite()
            ->exists();
    }
}
