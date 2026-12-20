<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MenuLocation;
use App\Services\NavigationService;
use App\Support\Cms\LinkRef;
use App\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A menu entry that is not a CMS page: the catalogue, a category, a product, an external address.
 *
 * `url` / `url_ref` follow the same contract as a CMS block link field ({@see LinkRef}):
 * the pointer wins at render time, `url` is the hand-typed address or the cached path.
 * `sort` is on the same scale as `Page::$menu_order`; {@see NavigationService} merges both.
 *
 * @property int $id
 * @property int $organization_id
 * @property MenuLocation $location
 * @property string $label
 * @property string|null $url
 * @property array<string, mixed>|null $url_ref
 * @property int $sort
 * @property bool $is_active
 */
class MenuItem extends Model
{
    use BelongsToOrganization, HasFactory;

    /**
     * `organization_id` is NOT mass-assignable: the tenant is set by the BelongsToOrganization trait (panel)
     * or explicitly (`forceFill` in a seeder / factory) - never from request data.
     */
    protected $fillable = [
        'location',
        'label',
        'url',
        'url_ref',
        'sort',
        'is_active',
    ];

    protected $casts = [
        'location' => MenuLocation::class,
        'url_ref' => 'array',
        'sort' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        // The menu is cached per tenant and location; the tenant comes from the row itself, because
        // this can fire from a seeder or a queue where no "current" tenant exists (services.md).
        static::saved(fn (MenuItem $item) => app(NavigationService::class)->clearCache($item->organization_id));
        static::deleted(fn (MenuItem $item) => app(NavigationService::class)->clearCache($item->organization_id));
    }

    public function pointer(): ?LinkRef
    {
        return LinkRef::fromMixed($this->url_ref);
    }
}
