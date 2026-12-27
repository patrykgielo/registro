<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\CategoryTileLayout;
use App\Filament\Resources\RentalCategoryResource;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Support\Storefront\CategoryBlockData;
use App\Support\Storefront\CategoryTileData;
use App\Support\Storefront\CategoryTiles;
use App\Support\Storefront\ProductTabsBlock;
use Illuminate\Support\HtmlString;

/**
 * What a category block will show, said in the editor from the same data the page uses. Registered `scoped`:
 * Filament evaluates the closure several times per request, the queries run once.
 */
final class CategoryBlockDiagnostics
{
    /** @var array<string, HtmlString> */
    private array $memo = [];

    /** @param  array<string, mixed>  $data  the editor state: `source`, `category_ids`, `layout` */
    public function tiles(array $data): HtmlString
    {
        $layout = CategoryTileLayout::resolve(CategoryBlockData::text($data['layout'] ?? null));
        $picked = CategoryBlockData::pickedIds($data);

        return $this->remember(['tiles', $layout->value, $picked], function (Organization $organization) use ($layout, $picked): array {
            $tiles = CategoryTiles::forTenant($organization, $layout, $picked);

            if ($tiles->isEmpty()) {
                return $this->nothingToShow($picked);
            }

            $lines = ['Pokażemy '.self::categories($tiles->count()).'.'];
            $needsFixing = false;

            if ($layout !== CategoryTileLayout::Icon) {
                $withoutOwn = CategoryTiles::activeCategories($organization)
                    ->filter(fn (RentalCategory $category): bool => blank($category->image))
                    ->modelKeys();
                $affected = $tiles->filter(fn (CategoryTileData $tile): bool => in_array($tile->id, $withoutOwn, true));
                $icons = $affected->whereNull('photoUrl')->count();
                $fromProducts = $affected->count() - $icons;

                if ($fromProducts > 0) {
                    $lines[] = $fromProducts.' bez zdjęcia, pokażemy zdjęcie produktu.';
                }

                if ($icons > 0) {
                    $lines[] = $icons.' bez zdjęcia kategorii i produktów, pokażemy ikonę.';
                }

                $needsFixing = $affected->isNotEmpty();
            }

            $skipped = $picked === null ? 0 : count($picked) - $tiles->count();

            if ($skipped > 0) {
                $lines[] = self::skipped($skipped);
            }

            return [$lines, $needsFixing || $skipped > 0];
        });
    }

    /** @param  array<string, mixed>  $data  the editor state: `source`, `category_ids` */
    public function tabs(array $data): HtmlString
    {
        $picked = CategoryBlockData::pickedIds($data);

        return $this->remember(['tabs', $picked], function (Organization $organization) use ($picked): array {
            // The icon layout: no photo query, only which categories have products.
            $count = CategoryTiles::forTenant($organization, CategoryTileLayout::Icon, $picked)->count();

            if ($count === 0) {
                return $this->nothingToShow($picked);
            }

            if ($count === 1) {
                return [['Pokażemy 1 kategorię, bez paska zakładek.'], false];
            }

            if ($count > ProductTabsBlock::MAX_TABS) {
                return [['Kategorii z produktami jest '.$count.', pokażemy pierwsze '.ProductTabsBlock::MAX_TABS.'. Wybierz „Wybrane”, aby zdecydować które.'], false];
            }

            $lines = ['Pokażemy '.$count.' '.BuilderBlockSummary::plural($count, 'zakładkę', 'zakładki', 'zakładek').'.'];
            $skipped = $picked === null ? 0 : count($picked) - $count;

            if ($skipped > 0) {
                $lines[] = self::skipped($skipped);
            }

            return [$lines, $skipped > 0];
        });
    }

    /**
     * @param  array<mixed>|null  $picked
     * @return array{0: list<string>, 1: bool}
     */
    private function nothingToShow(?array $picked): array
    {
        if ($picked === []) {
            return [['Wybierz kategorie. Bez nich sekcja nie pokaże się na stronie.'], false];
        }

        return [['Żadna z tych kategorii nie ma widocznych produktów, więc sekcja nie pokaże się na stronie.'], true];
    }

    /**
     * @param  array<mixed>  $key
     * @param  \Closure(Organization): array{0: list<string>, 1: bool}  $build  lines and "offer the category list"
     */
    private function remember(array $key, \Closure $build): HtmlString
    {
        $organization = CategoryBlockData::organization();

        if ($organization === null) {
            return new HtmlString('<p class="sb-diag">Ta sekcja pokazuje kategorie wypożyczalni. Bez modułu wypożyczalni nie pokaże się na stronie.</p>');
        }

        return $this->memo[json_encode([$organization->id, ...$key])] ??= (function () use ($organization, $build): HtmlString {
            [$lines, $link] = $build($organization);

            $html = implode(' ', array_map(e(...), $lines));

            if ($link && RentalCategoryResource::canViewAny()) {
                // A new tab: the page being edited keeps its unsaved changes.
                $html .= ' <a href="'.e(RentalCategoryResource::getUrl('index')).'" target="_blank" rel="noopener">Otwórz listę kategorii (nowa karta)</a>';
            }

            return new HtmlString('<p class="sb-diag" role="status">'.$html.'</p>');
        })();
    }

    private static function skipped(int $count): string
    {
        $several = 'bo są puste lub wyłączone';

        return 'Pominiemy '.self::categories($count).', '.BuilderBlockSummary::plural($count, 'bo jest pusta lub wyłączona', $several, $several).'.';
    }

    private static function categories(int $count): string
    {
        return $count.' '.BuilderBlockSummary::plural($count, 'kategorię', 'kategorie', 'kategorii');
    }
}
