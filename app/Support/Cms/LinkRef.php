<?php

declare(strict_types=1);

namespace App\Support\Cms;

/**
 * A stored POINTER to something on the tenant's own site: `{type, id}`.
 *
 * Block data and menu items keep a link as plain text (`url`) and, next to it, an optional
 * `<field>_ref` holding this pointer. The pointer is resolved to a path at render time
 * ({@see LinkResolver}), so the link survives a slug change, a change of the address scheme and a move
 * to another domain. This class is the pure value object: it only validates the SHAPE, never
 * touches the database, and never throws - the data it reads is untrusted (hand-edited JSON, imports,
 * tampered Livewire payloads).
 *
 * Unknown but well-formed types are kept (`isKnown() === false`) so a row written by a newer code
 * version survives a rollback; the resolver then falls back to the stored `url`.
 */
final readonly class LinkRef
{
    public const PAGE = 'page';

    public const CATALOGUE = 'catalogue';

    public const RENTAL_CATEGORY = 'rental_category';

    public const PRODUCT = 'product';

    public const PROMOTION = 'promotion';

    /** @var array<int, string> */
    public const TYPES = [
        self::PAGE,
        self::CATALOGUE,
        self::RENTAL_CATEGORY,
        self::PRODUCT,
        self::PROMOTION,
    ];

    public const CATALOGUE_RENTALS = 'rentals';

    public const CATALOGUE_SERVICES = 'services';

    /** @var array<int, string> */
    public const CATALOGUES = [self::CATALOGUE_RENTALS, self::CATALOGUE_SERVICES];

    public function __construct(
        public string $type,
        public int|string $id,
    ) {}

    public static function catalogue(string $which): self
    {
        return new self(self::CATALOGUE, $which);
    }

    /**
     * @return self|null null = not a usable pointer (wrong shape / wrong id for the type)
     */
    public static function fromMixed(mixed $value): ?self
    {
        if (! is_array($value) || array_is_list($value)) {
            return null;
        }

        $type = $value['type'] ?? null;
        $id = $value['id'] ?? null;

        if (! is_string($type) || preg_match('/\A[a-z][a-z_]{0,31}\z/', $type) !== 1) {
            return null;
        }

        if ($type === self::CATALOGUE) {
            return is_string($id) && in_array($id, self::CATALOGUES, true) ? new self($type, $id) : null;
        }

        $intId = self::positiveInt($id);

        if (in_array($type, self::TYPES, true)) {
            return $intId === null ? null : new self($type, $intId);
        }

        // Unknown type (written by other code): keep it, but only with a tame id.
        if ($intId !== null) {
            return new self($type, $intId);
        }

        return is_string($id) && preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/', $id) === 1 ? new self($type, $id) : null;
    }

    /**
     * The `type:id` form used as a Select option value.
     */
    public static function fromKey(mixed $key): ?self
    {
        if (! is_string($key) || ! str_contains($key, ':')) {
            return null;
        }

        [$type, $id] = explode(':', $key, 2);

        return self::fromMixed(['type' => $type, 'id' => $id]);
    }

    public function isKnown(): bool
    {
        return in_array($this->type, self::TYPES, true);
    }

    public function key(): string
    {
        return $this->type.':'.$this->id;
    }

    /**
     * @return array{type: string, id: int|string}
     */
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id];
    }

    private static function positiveInt(mixed $id): ?int
    {
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }

        if (is_string($id) && preg_match('/\A[1-9][0-9]{0,17}\z/', $id) === 1) {
            return (int) $id;
        }

        return null;
    }
}
