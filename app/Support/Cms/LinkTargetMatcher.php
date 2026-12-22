<?php

declare(strict_types=1);

namespace App\Support\Cms;

use App\Models\Organization;
use App\Models\Page;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;

/**
 * The reverse of {@see LinkResolver}: which pointer a stored PATH stands for (offer phase 2, 2.3
 * `--references`). Only a pointer to something that exists for THIS tenant and is publicly reachable is
 * returned - a path to a missing or hidden page stays a plain path, no pointer to a dead target is made.
 * A path with a query or a fragment is never converted (the pointer would lose it), and neither is `/`
 * (it always means "the home page", whichever page that is).
 */
final class LinkTargetMatcher
{
    public function __construct(private readonly LinkResolver $resolver) {}

    public function match(string $path, Organization $organization): ?LinkRef
    {
        if (! str_starts_with($path, '/') || strpbrk($path, '?#') !== false) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', trim($path, '/')), fn (string $s) => $s !== ''));
        $segments = array_map('rawurldecode', $segments);

        $ref = match (count($segments)) {
            1 => $this->single($segments[0], $organization),
            2 => $this->nested($segments[0], $segments[1], $organization),
            3 => $this->rentalProduct($segments, $organization),
            default => null,
        };

        if ($ref === null || ! $this->resolver->resolve($ref, $organization)->isOk()) {
            return null;
        }

        // A round trip: the pointer must resolve to the very same path, or it is not the same link.
        $resolved = $this->resolver->resolve($ref, $organization)->path;

        return $resolved === '/'.implode('/', array_map('rawurlencode', $segments)) || $resolved === '/'.implode('/', $segments)
            ? $ref
            : null;
    }

    private function single(string $segment, Organization $organization): ?LinkRef
    {
        return match ($segment) {
            'wypozyczalnia' => LinkRef::catalogue(LinkRef::CATALOGUE_RENTALS),
            'uslugi' => LinkRef::catalogue(LinkRef::CATALOGUE_SERVICES),
            default => $this->id(Page::class, $segment, LinkRef::PAGE, $organization),
        };
    }

    private function nested(string $first, string $slug, Organization $organization): ?LinkRef
    {
        return match ($first) {
            'wypozyczalnia' => $this->id(RentalCategory::class, $slug, LinkRef::RENTAL_CATEGORY, $organization),
            // Looked up by slug whatever the item's type; the round trip in match() is what keeps this
            // honest: a RENTAL item resolves to /wypozyczalnia/..., not /uslugi/..., so an old
            // /uslugi/{rental} address (a 404 since offer phase 3) is never turned into a pointer.
            'uslugi' => $this->id(Service::class, $slug, LinkRef::PRODUCT, $organization),
            'promocje' => $this->id(Promotion::class, $slug, LinkRef::PROMOTION, $organization),
            default => null,
        };
    }

    /**
     * `/wypozyczalnia/{kategoria}/{produkt}` and `/wypozyczalnia/produkt/{produkt}`: a rental product.
     * Only the product slug is looked up; whether the category segment is the right one is decided by
     * the round trip in match() (the pointer must resolve to this very path).
     *
     * @param  array<int, string>  $segments
     */
    private function rentalProduct(array $segments, Organization $organization): ?LinkRef
    {
        return $segments[0] === 'wypozyczalnia'
            ? $this->id(Service::class, $segments[2], LinkRef::PRODUCT, $organization)
            : null;
    }

    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     */
    private function id(string $model, string $slug, string $type, Organization $organization): ?LinkRef
    {
        $id = $model::withoutGlobalScope('organization')
            ->where((new $model)->getTable().'.organization_id', $organization->id)
            ->where((new $model)->getTable().'.slug', $slug)
            ->value('id');

        return $id === null ? null : new LinkRef($type, (int) $id);
    }
}
