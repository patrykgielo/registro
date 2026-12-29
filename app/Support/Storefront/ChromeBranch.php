<?php

declare(strict_types=1);

namespace App\Support\Storefront;

/** One branch as the storefront chrome prints it. Every string is untrusted plain text. */
final readonly class ChromeBranch
{
    /** @param list<string> $addressLines */
    public function __construct(
        public int $id,
        public string $name,
        public bool $selected,
        public ?string $address,
        /** Google Maps directions to the address. */
        public ?string $routeUrl,
        /** The branch's own dialable number, else the first one further down: primary branch, company. */
        public ?string $phone,
        public ?string $phoneHref,
        public BranchHours $hours,
        /** False when the panel would have nothing to show; the bar then prints no button. */
        public bool $hasPanel,
        /** Street line and locality line, the empty one left out: a break may only fall between them. */
        public array $addressLines = [],
    ) {}
}
