<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MenuItemKind;
use App\Enums\MenuLocation;
use App\Services\NavigationService;
use App\Support\Cms\LinkRef;
use App\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One entry of a menu TREE: a link (page, catalogue, category, product, promotion, own address) or a
 * heading without a link. Each location (header, footer) is its own tree; an entry lives in exactly one.
 * Depth is at most 2 (an entry and its children), enforced by {@see \App\Support\Cms\MenuTree} - the only
 * writer. The tree is the single source of the public menu; `Page::$show_in_menu` is kept in step with it
 * ({@see \App\Support\Cms\PageMenuSync}).
 *
 * `url` / `url_ref` follow the same contract as a CMS block link field ({@see LinkRef}):
 * the pointer wins at render time, `url` is the hand-typed address or the cached path.
 * `position` is the index among siblings (same parent), ties broken by id.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $parent_id
 * @property MenuLocation $location
 * @property MenuItemKind $kind
 * @property string $label
 * @property string|null $url
 * @property array<string, mixed>|null $url_ref
 * @property int $position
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
        'kind',
        'label',
        'url',
        'url_ref',
        'position',
        'is_active',
    ];

    /** An entry and its children: nothing deeper. */
    public const MAX_DEPTH = 2;

    protected $casts = [
        'location' => MenuLocation::class,
        'kind' => MenuItemKind::class,
        'url_ref' => 'array',
        'position' => 'integer',
        'is_active' => 'boolean',
    ];

    protected $attributes = [
        'kind' => 'link',
        'position' => 0,
    ];

    protected static function booted(): void
    {
        // The menu is cached per tenant and location; the tenant comes from the row itself, because
        // this can fire from a seeder or a queue where no "current" tenant exists (services.md).
        static::saved(fn (MenuItem $item) => app(NavigationService::class)->clearCache($item->organization_id));
        static::deleted(fn (MenuItem $item) => app(NavigationService::class)->clearCache($item->organization_id));
    }

    /**
     * @return BelongsTo<MenuItem, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<MenuItem, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('position')->orderBy('id');
    }

    public function isHeading(): bool
    {
        return $this->kind === MenuItemKind::HEADING;
    }

    public function pointer(): ?LinkRef
    {
        return LinkRef::fromMixed($this->url_ref);
    }
}
