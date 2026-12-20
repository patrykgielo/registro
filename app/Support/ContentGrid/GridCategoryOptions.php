<?php

declare(strict_types=1);

namespace App\Support\ContentGrid;

use App\Models\RentalCategory;
use App\Support\TenantFeature;

/**
 * The category choices of the automatic "Siatka treści" block editor: ALL of the tenant's categories,
 * inactive ones marked. Filament rejects a stored value that is not among the options, so an inactive
 * category picked earlier must stay selectable or the whole page becomes unsaveable.
 *
 * Registered `scoped`: the list is read once per request instead of once per block (Filament calls
 * options() and the hydration hook for every block on the page), keyed by tenant for safety.
 */
final class GridCategoryOptions
{
    /** @var array<string, array<int, string>> */
    private array $memo = [];

    /**
     * @return array<int, string> id => label
     */
    public function all(): array
    {
        $tenantId = TenantFeature::currentTenant()?->id;

        // No resolved tenant, no options: never rely on the global scope alone.
        if ($tenantId === null) {
            return [];
        }

        return $this->memo[(string) $tenantId] ??= RentalCategory::query()
            ->where('organization_id', $tenantId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'is_active'])
            ->mapWithKeys(fn (RentalCategory $category) => [
                $category->id => $category->is_active ? $category->name : $category->name.' (nieaktywna)',
            ])
            ->all();
    }
}
