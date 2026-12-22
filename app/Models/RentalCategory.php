<?php

namespace App\Models;

use App\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class RentalCategory extends Model
{
    use BelongsToOrganization, HasFactory;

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
        'icon',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function ($category) {
            if (empty($category->slug) && ! empty($category->name)) {
                $category->slug = Str::slug($category->name);
            }

            // Last line of defence for code paths that do not validate (seeders, imports, tinker).
            if (! empty($category->slug)) {
                $category->slug = self::storableSlug($category->slug);
            }
        });
    }

    /** The slug a category asked to be called may take: the reserved one gets a suffix. */
    public static function storableSlug(string $slug): string
    {
        return $slug === self::RESERVED_SLUG ? $slug.'-kategoria' : $slug;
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
