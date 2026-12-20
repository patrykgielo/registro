<?php

declare(strict_types=1);

namespace App\Observers;

use App\Services\NavigationService;
use Illuminate\Database\Eloquent\Model;

/**
 * A menu entry may point at a category, a product or a promotion (offer phase 2). The menu is cached per
 * tenant, so what such a target is - its address and whether it is reachable - must clear that cache
 * when it changes. Registered for RentalCategory, Service and Promotion (pages have their own hook).
 *
 * Only the attributes that decide the address or the visibility clear it: a product saved because its
 * stock changed (a catalogue import saves hundreds) costs nothing. The tenant comes from the row
 * itself - this fires from seeders, imports and queues where no "current" tenant exists.
 */
class LinkTargetObserver
{
    /** @var array<int, string> */
    private const WATCHED = ['slug', 'is_active', 'active', 'published_at', 'valid_from', 'valid_until', 'service_type'];

    public function saved(Model $model): void
    {
        if ($model->wasChanged(self::WATCHED)) {
            $this->clear($model);
        }
    }

    public function deleted(Model $model): void
    {
        $this->clear($model);
    }

    private function clear(Model $model): void
    {
        $organizationId = $model->getAttribute('organization_id');

        if ($organizationId !== null) {
            app(NavigationService::class)->clearCache((int) $organizationId);
        }
    }
}
