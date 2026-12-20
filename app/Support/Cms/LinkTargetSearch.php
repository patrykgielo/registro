<?php

declare(strict_types=1);

namespace App\Support\Cms;

use App\Models\Organization;
use App\Models\Page;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use Illuminate\Database\Eloquent\Builder;

/**
 * Suggestions for the link picker in the panel: what a tenant can point a link at.
 *
 * Only targets that are publicly reachable are SUGGESTED (the same gates as the public routes and the
 * sitemap); {@see label()} names ANY target the tenant owns, hidden ones too, because a stored pointer
 * to a target that was hidden later must still render in the field - a blank label would make
 * Filament reject the whole form (`filament-resources.md`). Every query carries an explicit
 * `organization_id`; nothing of another tenant is ever named.
 */
final class LinkTargetSearch
{
    /** Suggestions per group. */
    public const PER_GROUP = 10;

    public const MAX_TERM_LENGTH = 100;

    public const GROUP_CATALOGUE = 'Katalog';

    public const GROUP_PAGES = 'Strony';

    public const GROUP_CATEGORIES = 'Kategorie';

    public const GROUP_PRODUCTS = 'Produkty';

    public const GROUP_PROMOTIONS = 'Promocje';

    public function __construct(private readonly LinkResolver $resolver) {}

    /**
     * @return array<string, array<string, string>> group label => [option key (`type:id`) => name]
     */
    public function search(string $term, Organization $organization): array
    {
        $term = mb_substr(trim($term), 0, self::MAX_TERM_LENGTH);

        $groups = [
            self::GROUP_CATALOGUE => $this->catalogues($term, $organization),
            self::GROUP_PAGES => $this->pages($term, $organization),
            self::GROUP_CATEGORIES => $this->categories($term, $organization),
            self::GROUP_PRODUCTS => $this->products($term, $organization),
            self::GROUP_PROMOTIONS => $this->promotions($term, $organization),
        ];

        return array_filter($groups, fn (array $options): bool => $options !== []);
    }

    /**
     * What the field shows for a stored pointer. Never blank, never names another tenant's object.
     */
    public function label(LinkRef $ref, Organization $organization): string
    {
        if (! $ref->isKnown()) {
            return 'Nieznany rodzaj celu';
        }

        $resolution = $this->resolver->resolve($ref, $organization);

        if ($resolution->status === LinkStatus::Missing || $resolution->name === null) {
            return 'Cel niedostępny';
        }

        $suffix = $resolution->isOk() ? '' : ' (ukryta na stronie)';

        return $resolution->name.' — '.self::typeName($ref->type).$suffix;
    }

    public static function typeName(string $type): string
    {
        return match ($type) {
            LinkRef::PAGE => 'strona',
            LinkRef::CATALOGUE => 'katalog',
            LinkRef::RENTAL_CATEGORY => 'kategoria',
            LinkRef::PRODUCT => 'produkt',
            LinkRef::PROMOTION => 'promocja',
            default => 'cel',
        };
    }

    /**
     * `%`, `_` and the escape character itself are literal characters in what the owner types.
     * `!` is the escape (a backslash would need different literals in MySQL and SQLite).
     */
    public static function escapeLike(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    /**
     * @return array<string, string>
     */
    private function catalogues(string $term, Organization $organization): array
    {
        $options = [];

        foreach (LinkRef::CATALOGUES as $which) {
            $ref = LinkRef::catalogue($which);
            $resolution = $this->resolver->resolve($ref, $organization);

            if (! $resolution->isOk()) {
                continue;
            }

            $name = (string) $resolution->name;

            if ($term === '' || mb_stripos($name, $term) !== false || mb_stripos((string) $resolution->path, $term) !== false) {
                $options[$ref->key()] = $name;
            }
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function pages(string $term, Organization $organization): array
    {
        $query = Page::withoutGlobalScope('organization')
            ->where('pages.organization_id', $organization->id)
            ->published();

        return $this->options($this->like($query, 'pages.title', $term), 'title', LinkRef::PAGE);
    }

    /**
     * @return array<string, string>
     */
    private function categories(string $term, Organization $organization): array
    {
        if (! $organization->supportsRentals()) {
            return [];
        }

        $query = RentalCategory::withoutGlobalScope('organization')
            ->where('rental_categories.organization_id', $organization->id)
            ->where('rental_categories.is_active', true);

        return $this->options($this->like($query, 'rental_categories.name', $term), 'name', LinkRef::RENTAL_CATEGORY);
    }

    /**
     * @return array<string, string>
     */
    private function products(string $term, Organization $organization): array
    {
        $query = Service::withoutGlobalScope('organization')
            ->where('services.organization_id', $organization->id)
            ->visibleOnSite();

        return $this->options($this->like($query, 'services.name', $term), 'name', LinkRef::PRODUCT);
    }

    /**
     * @return array<string, string>
     */
    private function promotions(string $term, Organization $organization): array
    {
        $query = Promotion::withoutGlobalScope('organization')
            ->where('promotions.organization_id', $organization->id)
            ->activeAndValid();

        return $this->options($this->like($query, 'promotions.title', $term), 'title', LinkRef::PROMOTION);
    }

    private function like(Builder $query, string $column, string $term): Builder
    {
        if ($term !== '') {
            $query->whereRaw($column." LIKE ? ESCAPE '!'", ['%'.self::escapeLike($term).'%']);
        }

        return $query;
    }

    /**
     * @return array<string, string>
     */
    private function options(Builder $query, string $nameColumn, string $type): array
    {
        $table = $query->getModel()->getTable();

        return $query
            ->orderBy($table.'.'.$nameColumn)
            ->orderBy($table.'.id')
            ->limit(self::PER_GROUP)
            ->get(['id', $nameColumn])
            ->mapWithKeys(fn ($row): array => [$type.':'.$row->id => (string) $row->{$nameColumn}])
            ->all();
    }
}
