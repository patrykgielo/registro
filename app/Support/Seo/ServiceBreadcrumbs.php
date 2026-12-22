<?php

declare(strict_types=1);

namespace App\Support\Seo;

use App\Models\Service;

/**
 * The breadcrumb trail of a product page - ONE definition for the visible `<nav>` and the JSON-LD
 * BreadcrumbList, so the two cannot drift apart (offer phase 3, 3.4).
 *
 *  - time-slot service: Start -> Usługi -> name
 *  - rental item:       Start -> Wypożyczalnia -> [Kategoria] -> name
 *
 * An INACTIVE category stays in the visible trail as plain text but gets no link (its page 404s - D7),
 * and is left out of the JSON-LD altogether: a BreadcrumbList item without an address is not valid.
 */
final class ServiceBreadcrumbs
{
    /**
     * @return array<int, array{name: string, url: ?string}> every entry but the last has a URL unless it
     *                                                       points at something unreachable; the last is the page itself
     */
    public static function for(Service $service): array
    {
        $trail = [['name' => __('common.home'), 'url' => route('home')]];

        if ($service->service_type?->isRental()) {
            $trail[] = ['name' => __('rentals.title'), 'url' => route('rental.index')];

            $category = $service->publicCategory();

            if ($category !== null) {
                $trail[] = [
                    'name' => $category->name,
                    'url' => $category->is_active ? route('rental.category', $category->slug) : null,
                ];
            }
        } else {
            $trail[] = ['name' => __('services.show.breadcrumb_services'), 'url' => route('services.index')];
        }

        $trail[] = ['name' => $service->name, 'url' => $service->publicUrl()];

        return $trail;
    }

    /**
     * The JSON-LD BreadcrumbList node list: positions are consecutive, unreachable entries skipped.
     * Takes the trail {@see self::for()} already built, so the page computes it once.
     *
     * @param  array<int, array{name: string, url: ?string}>  $trail
     * @return array<int, array{'@type': string, position: int, name: string, item: string}>
     */
    public static function listItems(array $trail): array
    {
        $items = [];

        foreach ($trail as $crumb) {
            if ($crumb['url'] === null) {
                continue;
            }

            $items[] = [
                '@type' => 'ListItem',
                'position' => count($items) + 1,
                'name' => $crumb['name'],
                'item' => $crumb['url'],
            ];
        }

        return $items;
    }
}
