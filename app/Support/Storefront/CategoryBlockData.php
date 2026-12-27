<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Models\Organization;
use App\Support\TenantFeature;

/** Reading the stored data of the two category blocks. The data is untrusted: nothing here throws. */
final class CategoryBlockData
{
    /** The tenant of the public page, null when it has nothing to show here (none, or no rentals). */
    public static function organization(): ?Organization
    {
        $organization = TenantFeature::currentTenant();

        return $organization?->hasModule('rentals') ? $organization : null;
    }

    /**
     * Category ids the owner picked, in that order; null when the block shows all of them. Ids are still
     * unchecked: {@see CategoryTiles::activeCategories()} drops what is not an active category of the tenant.
     *
     * @param  array<string, mixed>  $data
     * @return array<mixed>|null
     */
    public static function pickedIds(array $data): ?array
    {
        if (($data['source'] ?? null) !== 'picked') {
            return null;
        }

        return is_array($data['category_ids'] ?? null) ? array_values($data['category_ids']) : [];
    }

    public static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** A switch that is on unless it was turned off. */
    public static function flag(mixed $value): bool
    {
        return filter_var($value ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }
}
