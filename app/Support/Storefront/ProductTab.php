<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Models\Service;
use Illuminate\Support\Collection;

/** One tab of the "Produkty w zakładkach" block: a category and its first products. */
final readonly class ProductTab
{
    /** @param  Collection<int, Service>  $products  with `category` loaded, ready for x-product-card */
    public function __construct(
        public string $label,
        /** The category page. */
        public string $url,
        public Collection $products,
    ) {}
}
