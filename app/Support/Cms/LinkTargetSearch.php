<?php

declare(strict_types=1);

namespace App\Support\Cms;

use App\Models\Organization;
use App\Models\Page;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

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
     * The same suggestions as {@see search()}, one record per suggestion with what the picker prints next
     * to the name (offer phase 2, step 2.7): the kind of target, the address it leads to and a short
     * `meta` - a human line, never a raw path ("5 produktów", "80 zł / doba", "Strona", "Katalog",
     * "Promocja"; see {@see metaFor()}). Still at most {@see PER_GROUP} per group, all of them
     * visible on the site; the extra lookups are one grouped query per kind, never one per suggestion.
     *
     * @return array<string, array<int, array{key: string, type: string, type_label: string, name: string, meta: string|null, path: string|null}>>
     */
    public function results(string $term, Organization $organization): array
    {
        $groups = $this->search($term, $organization);
        $refs = [];

        foreach ($groups as $options) {
            foreach (array_keys($options) as $key) {
                $ref = LinkRef::fromKey($key);

                if ($ref !== null) {
                    $refs[$key] = $ref;
                }
            }
        }

        $this->resolver->warm($refs, $organization);
        $meta = $this->metaFor($refs, $organization);

        return array_map(fn (array $options): array => array_values(array_map(
            fn (string $name, string $key): array => [
                'key' => $key,
                'type' => $refs[$key]->type,
                'type_label' => Str::ucfirst(self::typeName($refs[$key]->type)),
                'name' => $name,
                'meta' => $meta[$key] ?? null,
                'path' => $this->resolver->resolve($refs[$key], $organization)->path,
            ],
            $options,
            array_keys($options),
        )), $groups);
    }

    /**
     * What a link field currently holds, for the line under it ("Kategoria: Nagrzewnice olejowe - adres:
     * /wypozyczalnia/nagrzewnice-olejowe") and for the red reason when the target is not shown. Never
     * blank, never names another tenant's object (a pointer to one reads as a deleted target).
     *
     * `meta` is the same human line the suggestions carry ("5 produktów", "80 zł / doba", "Strona",
     * "Katalog", "Promocja", "Własny adres"; null for a deleted target). The first two need a query:
     * they are filled only with `$withMeta` (one pointer = one lookup); without it a category or a product
     * has `meta` null, so describing a whole tree stays at one query per kind
     * ({@see MenuTree::describe()} fills them in one batch via {@see metaFor()}).
     *
     * @return array{target_type: string, target_label: string, path: string|null, status: string, warning: string|null, meta: string|null}
     */
    public function describe(?string $url, mixed $ref, Organization $organization, bool $withMeta = false): array
    {
        $pointer = LinkRef::fromMixed($ref);

        if ($pointer !== null && $pointer->isKnown()) {
            $resolution = $this->resolver->resolve($pointer, $organization);
            $missing = $resolution->status === LinkStatus::Missing;

            return [
                'target_type' => Str::ucfirst(self::typeName($pointer->type)),
                'target_label' => $resolution->name ?? 'Cel usunięty',
                'path' => $resolution->path,
                'status' => $resolution->status->value,
                'warning' => $resolution->isOk() ? null : ($resolution->reason ?? 'cel jest niedostępny'),
                'meta' => $missing ? null : ($withMeta
                    ? ($this->metaFor([$pointer->key() => $pointer], $organization)[$pointer->key()] ?? null)
                    : self::typeMeta($pointer->type)),
            ];
        }

        $text = trim((string) $url);
        $safe = LinkTarget::isSafe($text);

        return [
            'target_type' => 'Własny link',
            'target_label' => $text,
            'path' => $safe ? $text : null,
            'status' => $safe ? 'ok' : 'invalid',
            'warning' => $safe ? null : 'brak poprawnego adresu',
            'meta' => $safe ? 'Własny adres' : null,
        ];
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

    /**
     * The human line printed next to a target: a category says how many products it holds, a product its
     * price, the rest what they are. One grouped lookup per kind, never one per pointer; a deleted target
     * has none.
     *
     * @param  array<string, LinkRef>  $refs  keyed by `type:id`
     * @return array<string, string>
     */
    public function metaFor(array $refs, Organization $organization): array
    {
        $meta = [];
        $categoryIds = [];
        $productIds = [];

        foreach ($refs as $key => $ref) {
            if (! $ref->isKnown() || $this->resolver->resolve($ref, $organization)->status === LinkStatus::Missing) {
                continue;
            }

            match ($ref->type) {
                LinkRef::RENTAL_CATEGORY => $categoryIds[$key] = (int) $ref->id,
                LinkRef::PRODUCT => $productIds[$key] = (int) $ref->id,
                default => $meta[$key] = (string) self::typeMeta($ref->type),
            };
        }

        if ($categoryIds !== []) {
            $counts = Service::withoutGlobalScope('organization')
                ->where('services.organization_id', $organization->id)
                ->whereIn('services.rental_category_id', array_values($categoryIds))
                ->visibleOnSite()
                ->groupBy('services.rental_category_id')
                ->selectRaw('services.rental_category_id as category_id, count(*) as total')
                ->pluck('total', 'category_id');

            foreach ($categoryIds as $key => $id) {
                $meta[$key] = self::productsCount((int) ($counts[$id] ?? 0));
            }
        }

        if ($productIds !== []) {
            $products = Service::withoutGlobalScope('organization')
                ->where('services.organization_id', $organization->id)
                ->whereIn('services.id', array_values($productIds))
                ->get(['id', 'price_per_day', 'price'])
                ->keyBy('id');

            foreach ($productIds as $key => $id) {
                $product = $products->get($id);

                if ($product?->price_per_day !== null) {
                    $meta[$key] = self::money((float) $product->price_per_day).' zł / doba';
                } elseif ($product?->price !== null) {
                    $meta[$key] = self::money((float) $product->price).' zł';
                }
            }
        }

        return $meta;
    }

    /**
     * What a kind of target is called when there is nothing more to say about it.
     */
    private static function typeMeta(string $type): ?string
    {
        return match ($type) {
            LinkRef::PAGE => 'Strona',
            LinkRef::CATALOGUE => 'Katalog',
            LinkRef::PROMOTION => 'Promocja',
            default => null,
        };
    }

    /**
     * 80 / 80,50 (no trailing ",00").
     */
    private static function money(float $amount): string
    {
        $formatted = number_format($amount, 2, ',', ' ');

        return str_ends_with($formatted, ',00') ? substr($formatted, 0, -3) : $formatted;
    }

    /**
     * Polish plural of "produkt": 1 produkt, 2-4 produkty, 5+ and 12-14 produktów.
     */
    private static function productsCount(int $count): string
    {
        $last = $count % 10;
        $tens = $count % 100;

        return $count.' '.match (true) {
            $count === 1 => 'produkt',
            $last >= 2 && $last <= 4 && ($tens < 12 || $tens > 14) => 'produkty',
            default => 'produktów',
        };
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

            // A rental-only business has one catalogue: the services list would only repeat its products.
            if ($which === LinkRef::CATALOGUE_SERVICES && ! $organization->supportsAppointments()) {
                continue;
            }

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
