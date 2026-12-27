<?php

declare(strict_types=1);

namespace App\Support\Cms;

/**
 * What a {@see LinkRef} points at right now, for one tenant.
 *
 * `path` is set whenever the target EXISTS (also when it is hidden) - that is what the editor stores as
 * the `url` cache. What the public site renders is decided by `status`: only `Ok` becomes a link.
 */
final readonly class LinkResolution
{
    public function __construct(
        public LinkStatus $status,
        public ?string $path = null,
        public ?string $name = null,
        public ?string $reason = null,
    ) {}

    public static function missing(): self
    {
        return new self(LinkStatus::Missing, reason: 'cel został usunięty — wybierz inny');
    }

    public function isOk(): bool
    {
        return $this->status === LinkStatus::Ok;
    }

    public function renderablePath(): ?string
    {
        return $this->isOk() ? $this->path : null;
    }
}
