<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Models\Service;
use App\Support\ContentGrid\ServiceGridCriteria;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * What the visitor of a rental list (a category or the whole catalogue) asked for, read from the address (`q`, `sort`,
 * `available`, `page`, and `all` on the catalogue). The address is untrusted: a value that makes no sense is the same as no value.
 */
final readonly class CategoryListing
{
    public const PER_PAGE = 24;

    /** Below this many products the search and sort bar is in the way (unless a filter is active). */
    public const TOOLBAR_THRESHOLD = 9;

    public const MAX_SEARCH_LENGTH = 80;

    /** Each word is one LIKE. */
    public const MAX_SEARCH_WORDS = 8;

    public const SORTS = [
        ServiceGridCriteria::SORT_MANUAL,
        ServiceGridCriteria::SORT_POPULAR,
        ServiceGridCriteria::SORT_PRICE_ASC,
        ServiceGridCriteria::SORT_PRICE_DESC,
        ServiceGridCriteria::SORT_NEWEST,
    ];

    public function __construct(
        public ?string $search = null,
        public string $sort = ServiceGridCriteria::SORT_MANUAL,
        public bool $onlyAvailable = false,
        public bool $all = false,
    ) {}

    /** `$catalogue`: on `/wypozyczalnia` `all=1` asks for every product as a list instead of the tiles. */
    public static function fromRequest(Request $request, bool $catalogue = false): self
    {
        $sort = $request->query('sort');

        return new self(
            search: self::search($request->query('q')),
            sort: is_string($sort) && in_array($sort, self::SORTS, true) ? $sort : ServiceGridCriteria::SORT_MANUAL,
            onlyAvailable: $request->query('available') === '1',
            all: $catalogue && $request->query('all') === '1',
        );
    }

    /** The requested page number, or null when the address names something that cannot be a page. */
    public static function page(Request $request): ?int
    {
        $page = $request->query('page');

        if ($page === null || $page === '') {
            return 1;
        }

        // The length limit keeps the offset arithmetic inside an integer.
        if (! is_string($page) || strlen($page) > 9 || ! ctype_digit($page) || (int) $page < 1) {
            return null;
        }

        return (int) $page;
    }

    public function isFiltered(): bool
    {
        return $this->search !== null || $this->onlyAvailable;
    }

    public function hasDefaultSort(): bool
    {
        return $this->sort === ServiceGridCriteria::SORT_MANUAL;
    }

    /** A sorted or filtered view is the same content as the clean address; page 2 is not (the `all` list is never indexed). */
    public function canonicalUrl(string $url, int $page): string
    {
        return $page > 1 && ! $this->all && ! $this->isFiltered() && $this->hasDefaultSort() ? $url.'?page='.$page : $url;
    }

    /**
     * The parameters worth carrying in a link: what differs from the clean address.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        return array_filter([
            'all' => $this->all ? '1' : null,
            'q' => $this->search,
            'sort' => $this->hasDefaultSort() ? null : $this->sort,
            'available' => $this->onlyAvailable ? '1' : null,
        ], fn (?string $value) => $value !== null);
    }

    /**
     * Every word must be in the product name. `%` and `_` are literal: `!` is the escape character
     * because a backslash means different things to MySQL (NO_BACKSLASH_ESCAPES) and SQLite.
     *
     * @param  Builder<Service>  $query
     */
    public function applySearch(Builder $query): void
    {
        if ($this->search === null) {
            return;
        }

        foreach (array_slice(explode(' ', $this->search), 0, self::MAX_SEARCH_WORDS) as $word) {
            $query->whereRaw(
                "services.name LIKE ? ESCAPE '!'",
                ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%']
            );
        }
    }

    private static function search(mixed $value): ?string
    {
        // Invalid UTF-8 would break the escaping in the view and the database comparison.
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $value = (string) preg_replace('/[\s\p{Z}\p{Cc}]+/u', ' ', $value);
        $value = trim(mb_substr(trim($value), 0, self::MAX_SEARCH_LENGTH));

        return $value === '' ? null : $value;
    }
}
