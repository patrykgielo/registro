<?php

declare(strict_types=1);

namespace App\Support\ContentGrid;

use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkTarget;

/**
 * What a "Siatka treści" block in automatic mode asks for.
 *
 * Built from the block's stored `query` array. That array is UNTRUSTED: it is read on a public page
 * and may be hand-edited, legacy, or simply corrupted (a string, nested arrays, huge numbers). Every
 * value is normalised to something the query can safely use and a missing / invalid one falls back to
 * its default - this class never throws and never lets a foreign type reach SQL.
 */
final readonly class ServiceGridCriteria
{
    /** Most products one automatic block renders. */
    public const MAX_QUERY_ITEMS = 24;

    public const DEFAULT_LIMIT = 6;

    public const DEFAULT_NEW_DAYS = 30;

    public const MAX_NEW_DAYS = 365;

    /** Most category ids honoured (a hand-edited array of thousands must not become an IN list). */
    public const MAX_CATEGORY_IDS = 50;

    public const MAX_LABEL_LENGTH = 60;

    /** Upper bound of a price filter; the column is DECIMAL(10,2). */
    private const MAX_PRICE = 99999999.99;

    public const SORT_MANUAL = 'manual';

    public const SORT_NEWEST = 'newest';

    public const SORT_PRICE_ASC = 'price_asc';

    public const SORT_PRICE_DESC = 'price_desc';

    public const SORT_POPULAR = 'popular';

    public const SORTS = [
        self::SORT_MANUAL,
        self::SORT_NEWEST,
        self::SORT_PRICE_ASC,
        self::SORT_PRICE_DESC,
        self::SORT_POPULAR,
    ];

    /**
     * @param  array<int, int>  $categoryIds
     * @param  bool  $priceRangeInvalid  "from" was greater than "to": both bounds were dropped
     */
    public function __construct(
        public array $categoryIds = [],
        public ?float $priceMin = null,
        public ?float $priceMax = null,
        public bool $priceRangeInvalid = false,
        public bool $onlyNew = false,
        public int $newDays = self::DEFAULT_NEW_DAYS,
        public bool $onlyPromo = false,
        public bool $onlyFeatured = false,
        public bool $onlyInStock = false,
        public string $sort = self::SORT_MANUAL,
        public int $limit = self::DEFAULT_LIMIT,
        public ?string $seeAllUrl = null,
        public ?string $seeAllLabel = null,
        public ?LinkRef $seeAllRef = null,
    ) {}

    /**
     * A non-array (or a list instead of a key => value map) yields the defaults. Callers that must
     * treat such data as "render nothing" (the public resolver does) check that themselves first.
     */
    public static function fromBlockData(mixed $data): self
    {
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            return new self;
        }

        $min = self::price($data['price_min'] ?? null);
        $max = self::price($data['price_max'] ?? null);
        $invalid = false;

        if ($min !== null && $max !== null && $min > $max) {
            $min = $max = null;
            $invalid = true;
        }

        return new self(
            categoryIds: self::ids($data['category_ids'] ?? null),
            priceMin: $min,
            priceMax: $max,
            priceRangeInvalid: $invalid,
            onlyNew: self::flag($data['only_new'] ?? null),
            newDays: self::intBetween($data['new_days'] ?? null, 1, self::MAX_NEW_DAYS, self::DEFAULT_NEW_DAYS),
            onlyPromo: self::flag($data['only_promo'] ?? null),
            onlyFeatured: self::flag($data['only_featured'] ?? null),
            onlyInStock: self::flag($data['only_in_stock'] ?? null),
            sort: self::sort($data['sort'] ?? null),
            limit: self::intBetween($data['limit'] ?? null, 1, self::MAX_QUERY_ITEMS, self::DEFAULT_LIMIT),
            seeAllUrl: self::link($data['see_all_url'] ?? null),
            seeAllLabel: self::label($data['see_all_label'] ?? null),
            seeAllRef: self::knownRef($data['see_all_url_ref'] ?? null),
        );
    }

    public function hasPriceBound(): bool
    {
        return $this->priceMin !== null || $this->priceMax !== null;
    }

    /**
     * Stable key for per-request memoisation (diagnostics).
     */
    public function hash(): string
    {
        return md5(serialize(get_object_vars($this)));
    }

    /**
     * @return array<int, int>
     */
    private static function ids(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $id = (int) $id;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_slice(array_values($ids), 0, self::MAX_CATEGORY_IDS);
    }

    private static function price(mixed $value): ?float
    {
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }

        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value)) {
            return null;
        }

        $price = (float) $value;

        if (! is_finite($price) || $price < 0) {
            return null;
        }

        return min($price, self::MAX_PRICE);
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private static function intBetween(mixed $value, int $min, int $max, int $default): int
    {
        if (is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1) {
            $value = (int) $value;
        } elseif (is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }

        if (! is_int($value)) {
            return $default;
        }

        return max($min, min($max, $value));
    }

    private static function sort(mixed $value): string
    {
        return is_string($value) && in_array($value, self::SORTS, true) ? $value : self::SORT_MANUAL;
    }

    /**
     * Only a link the public renderer would also accept survives; anything else is "no link".
     */
    private static function link(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' && LinkTarget::isSafe($value) ? $value : null;
    }

    /**
     * A pointer of a type this code does not know is not a link target: the stored address (if any) decides,
     * and without one there is no link - never a dead "#".
     */
    private static function knownRef(mixed $value): ?LinkRef
    {
        $ref = LinkRef::fromMixed($value);

        return $ref !== null && $ref->isKnown() ? $ref : null;
    }

    private static function label(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? mb_substr($value, 0, self::MAX_LABEL_LENGTH) : null;
    }
}
