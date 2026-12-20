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
     * @param  int  $matching  products passing every filter (before the limit)
     * @param  int  $shown  products the page will render (after the limit)
     * @param  list<array{key: string, label: string, count: int, zeroing: bool}>  $funnel  `zeroing` marks the first step that empties the list
     * @param  list<array{level: string, message: string}>  $hints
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
}
