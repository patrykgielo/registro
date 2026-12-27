<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a menu entry is: a link (page, category, catalogue, product, promotion, own address) or a heading
 * without a link of its own - a dropdown parent in the header, a column title in the footer.
 */
enum MenuItemKind: string
{
    case LINK = 'link';

    case HEADING = 'heading';
}
