<?php

declare(strict_types=1);

namespace App\Support\ContentGrid;

/**
 * What the page editor tells the admin about an automatic block: how many products match, where the
 * list shrinks, and what is missing in the data. Purely informational - never blocks a save (an empty
 * section prepared for the future is legal).
 */
final readonly class GridDiagnosis
{
    public const INFO = 'info';

    public const WARNING = 'warning';

    public const DANGER = 'danger';

    /**
     * The criteria fields a hint can be about. A hint with `field` null is about the shop as a whole
     * ("no visible products", "matching but switched off") and stays in the summary on top of the block.
     * The two price fields share one hint, shown under the first of them.
     */
    public const FIELD_ONLY_NEW = 'only_new';

    public const FIELD_ONLY_PROMO = 'only_promo';

    public const FIELD_ONLY_FEATURED = 'only_featured';

    public const FIELD_SORT = 'sort';

    public const FIELD_CATEGORY_IDS = 'category_ids';

    public const FIELD_PRICE = 'price_min';

    public const FIELD_ONLY_IN_STOCK = 'only_in_stock';

    public const FIELD_SEE_ALL_URL = 'see_all_url';

    public const FIELDS = [
        self::FIELD_ONLY_NEW,
        self::FIELD_ONLY_PROMO,
        self::FIELD_ONLY_FEATURED,
        self::FIELD_SORT,
        self::FIELD_CATEGORY_IDS,
        self::FIELD_PRICE,
        self::FIELD_ONLY_IN_STOCK,
        self::FIELD_SEE_ALL_URL,
    ];

    /**
     * @param  int  $matching  products passing every filter (before the limit)
     * @param  int  $shown  products the page will render (after the limit)
     * @param  list<array{key: string, label: string, count: int, zeroing: bool}>  $funnel  `zeroing` marks the first step that empties the list
     * @param  list<array{level: string, message: string, field: string|null}>  $hints  `field`: one of {@see self::FIELDS}, or null when the hint is about the shop as a whole
     * @param  string  $headline  Polish sentence for the top line
     * @param  string  $headlineLevel  info|danger
     */
    public function __construct(
        public int $matching,
        public int $shown,
        public array $funnel,
        public array $hints,
        public string $headline,
        public string $headlineLevel,
    ) {}

    /**
     * Hints about the shop as a whole (no `field`): they belong in the summary on top of the block.
     *
     * @return list<array{level: string, message: string, field: string|null}>
     */
    public function generalHints(): array
    {
        return $this->hintsFor(null);
    }

    /**
     * The hints of one criteria field, in the order they are produced.
     *
     * @return list<array{level: string, message: string, field: string|null}>
     */
    public function hintsFor(?string $field): array
    {
        return array_values(array_filter($this->hints, fn (array $hint): bool => ($hint['field'] ?? null) === $field));
    }
}
