<?php

declare(strict_types=1);

namespace App\Support\Cms;

use App\Models\Organization;

/**
 * Which links in a block list lead nowhere right now (offer phase 2, 2.5). Same classification as the
 * public render ({@see LinkResolver}), so the warning in the editor and the missing button on the page
 * are one fact. Pointers of an unknown type are not counted: nobody has verified them as unreachable.
 */
final class LinkAudit
{
    public function __construct(private readonly LinkResolver $resolver) {}

    /**
     * @return array{count: int, reasons: array<int, string>}
     */
    public function unreachable(mixed $blocks, Organization $organization): array
    {
        if (! is_array($blocks)) {
            return ['count' => 0, 'reasons' => []];
        }

        $refs = array_filter(LinkFields::refs($blocks), fn (LinkRef $ref): bool => $ref->isKnown());
        $this->resolver->warm($refs, $organization);

        $count = 0;
        $reasons = [];

        foreach ($refs as $ref) {
            $resolution = $this->resolver->resolve($ref, $organization);

            if ($resolution->isOk()) {
                continue;
            }

            $count++;
            $reasons[$resolution->reason ?? 'cel jest niedostępny'] = true;
        }

        return ['count' => $count, 'reasons' => array_keys($reasons)];
    }
}
