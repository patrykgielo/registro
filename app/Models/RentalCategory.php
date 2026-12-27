<?php

namespace App\Models;

use App\Support\Media\CutoutDetector;
use App\Traits\BelongsToOrganization;
use App\Traits\NormalizesEmptyJsonToNull;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class RentalCategory extends Model
{
    use BelongsToOrganization, HasFactory, NormalizesEmptyJsonToNull;

    /**
     * `/wypozyczalnia/produkt/{produkt}` is the address of a product WITHOUT a category, so a category
     * called "produkt" would make `/wypozyczalnia/produkt/x` ambiguous (offer phase 3, D6). The panel
     * rejects it; the places that GENERATE a slug (auto-slug, catalogue import) go through
     * {@see self::storableSlug()}.
     */
    public const RESERVED_SLUG = 'produkt';

    protected $fillable = [
        'organization_id',
        'name',
        'slug',
        'description',
        'body',
        'meta_title',
        'meta_description',
        'icon',
        'image',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'image_is_cutout' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function ($category) {
            // `saving` runs BEFORE `creating`, so a slug generated here must be made storable here too.
            if (empty($category->slug) && ! empty($category->name)) {
                $category->slug = self::storableSlug(Str::slug($category->name));
            }
        });

        // Last line of defence for code paths that do not validate (seeders, imports, tinker): on create AND
        // whenever the slug changes. A row that ALREADY holds the reserved slug is left alone until its slug
        // is edited (nothing renames a stored address behind the operator's back) - see
        // app/docs/features/oferta-na-stronie/faza-3-terminologia.md.
        static::saving(function ($category) {
            app(CutoutDetector::class)->judge($category, 'image', 'image_is_cutout');

            if (! empty($category->slug) && $category->isDirty('slug')) {
                $category->slug = self::storableSlug($category->slug);
            }
        });
    }

    /**
     * The slug a category asked to be called may take: the reserved one gets a suffix. Compared
     * case-insensitively ("Produkt" is as ambiguous as "produkt"); the suffixed result is lower case.
     */
    public static function storableSlug(string $slug): string
    {
        return mb_strtolower(trim($slug)) === self::RESERVED_SLUG ? self::RESERVED_SLUG.'-kategoria' : $slug;
    }

    /** @return array<int, string> */
    protected function normalizeEmptyHtmlToNullFields(): array
    {
        return ['body'];
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class, 'rental_category_id')
            ->where('service_type', \App\Enums\ServiceType::ItemRental->value);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order');
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
