<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MenuLocation;
use App\Enums\PageLayout;
use App\Services\NavigationService;
use App\Support\Cms\PageMenuSync;
use App\Support\Settings\SettingsManager;
use App\Traits\BelongsToOrganization;
use App\Traits\NormalizesEmptyJsonToNull;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Page extends Model
{
    use BelongsToOrganization, NormalizesEmptyJsonToNull;

    protected $fillable = [
        'organization_id',
        'title',
        'slug',
        'body',
        'content',
        'layout',
        'published_at',
        'meta_title',
        'meta_description',
        'featured_image',
        'show_in_menu',
        'menu_order',
        'menu_label',
        'menu_location',
    ];

    protected $casts = [
        'content' => 'array',
        'published_at' => 'datetime',
        'layout' => PageLayout::class,
        'show_in_menu' => 'boolean',
        'menu_order' => 'integer',
        'menu_location' => MenuLocation::class,
    ];

    /**
     * First path segments that belong to the system: the `/{slug}` route serves nothing at or below them.
     * A whole segment only (`admin`, `admin/x`), never a mere prefix (`administracja`).
     */
    public const SYSTEM_PATH_SEGMENTS = [
        'admin',
        'platform',
        'api',
        'livewire',
        'filament',
        'horizon',
        'storage',
        'sanctum',
        'health',
        'register',
        'customer',
        'get-started',
    ];

    /**
     * Addresses the page form refuses: the system words plus the storefront's own. The route still matches
     * the storefront words, so a page already stored under or below one is not cut off by it.
     */
    public const RESERVED_SLUGS = [
        ...self::SYSTEM_PATH_SEGMENTS,
        'uslugi',
        'wypozyczalnia',
        'aktualnosci',
        'promocje',
        'portfolio',
        'kontakt',
        'rezerwacja',
        'login',
        'logout',
        'forgot-password',
        'reset-password',
        'verify-email',
        'profil',
    ];

    /** A reserved word itself, or anything the route will not serve. */
    public static function isReservedSlug(string $slug): bool
    {
        $slug = strtolower($slug);

        return in_array($slug, self::RESERVED_SLUGS, true)
            || in_array(Str::before($slug, '/'), self::SYSTEM_PATH_SEGMENTS, true);
    }

    /**
     * Route constraint for `/{slug}`: everything except an address whose first segment is a system word.
     * Case-sensitive, like route matching in general.
     */
    public static function slugRoutePattern(): string
    {
        $words = implode('|', array_map('preg_quote', self::SYSTEM_PATH_SEGMENTS));

        return "^(?!(?:{$words})(?:/|$)).*$";
    }

    /**
     * @return array<int, string>
     */
    protected function normalizeEmptyJsonToNullFields(): array
    {
        return ['content'];
    }

    /**
     * @return array<int, string>
     */
    protected function normalizeEmptyHtmlToNullFields(): array
    {
        return ['body'];
    }

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::creating(function ($page) {
            if (empty($page->slug)) {
                $page->slug = Str::slug($page->title);
            }
        });

        static::updating(function ($page) {
            if ($page->isDirty('title') && empty($page->slug)) {
                $page->slug = Str::slug($page->title);
            }
        });

        // Cache invalidation for navigation menu.
        // Passes organization_id explicitly rather than relying on ambient
        // TenantFeature::currentTenant() — this hook can fire from console/queue context
        // (seeders, tinker) with no "current" tenant resolved, which would otherwise clear
        // the wrong ('none') bucket and leave this page's real tenant bucket stale.
        static::created(function (Page $page) {
            app(PageMenuSync::class)->onCreated($page);
        });

        static::saved(function (Page $page) {
            // "Pokaż w menu" is a convenience over the menu tree: it adds the page to / removes it from the tree.
            app(PageMenuSync::class)->onSaved($page);

            app(NavigationService::class)->clearCache($page->organization_id);
        });

        static::deleted(function (Page $page) {
            app(NavigationService::class)->clearCache($page->organization_id);
        });
    }

    /**
     * Scope for published pages.
     */
    public function scopePublished($query)
    {
        return $query->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }

    /**
     * Scope for draft pages.
     */
    public function scopeDraft($query)
    {
        return $query->whereNull('published_at')
            ->orWhere('published_at', '>', now());
    }

    /**
     * Scope for pages shown in menu.
     */
    public function scopeInMenu(Builder $query, ?string $location = null): Builder
    {
        return $query->where('show_in_menu', true)
            ->when($location, function (Builder $q) use ($location) {
                $q->where(function (Builder $inner) use ($location) {
                    $inner->where('menu_location', $location)
                        ->orWhere('menu_location', MenuLocation::BOTH->value);
                });
            })
            ->orderBy('menu_order');
    }

    /**
     * Check if page is published.
     */
    public function isPublished(): bool
    {
        return $this->published_at !== null && $this->published_at->isPast();
    }

    /**
     * Check if page is draft.
     */
    public function isDraft(): bool
    {
        return ! $this->isPublished();
    }

    /**
     * Check if this page is set as the homepage.
     */
    public function getIsHomepageAttribute(): bool
    {
        $settingsManager = app(SettingsManager::class);
        $homepageId = $settingsManager->get('cms.homepage_page_id');

        return $homepageId !== null && (int) $homepageId === $this->id;
    }

    /**
     * Get the URL for this page.
     * Returns "/" for homepage, otherwise the page route.
     */
    public function getUrlAttribute(): string
    {
        if ($this->is_homepage) {
            return route('home');
        }

        return route('page.show', $this->slug);
    }
}
