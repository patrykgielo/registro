<?php

declare(strict_types=1);

namespace App\Support\ContentGrid;

use App\Enums\ServiceType;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Support\TenantFeature;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The editor's "what do I get and what is missing" read-out for an automatic block (offer phase 1,
 * step 1.7). Admin panel text, so Polish like the panel itself.
 *
 * Numbers come from {@see ServiceGridQuery}'s own filter steps, applied one after another - the
 * funnel therefore cannot disagree with what the public page renders. At most 12 cheap COUNT-style
 * queries for a full criteria set, memoised per request (Filament evaluates a component closure
 * several times per Livewire request). Register it `scoped` so the memo dies with the request.
 */
final class ContentGridDiagnostics
{
    private const FUNNEL_LABELS = [
        'categories' => 'w wybranych kategoriach',
        'price' => 'w przedziale cen',
        'new' => 'nowe',
        'promo' => 'w promocji',
        'featured' => 'polecane',
        'stock' => 'na stanie',
    ];

    private const UNREADABLE = 'unreadable';

    /** @var array<string, GridDiagnosis> */
    private array $memo = [];

    /** @var array<string, true> keys whose build already failed (and was logged) in this request */
    private array $failed = [];

    /**
     * @param  int  $prunedCategories  category ids the editor dropped on load because they no longer exist
     */
    public function for(ServiceGridCriteria $criteria, Organization $organization, int $prunedCategories = 0): GridDiagnosis
    {
        return $this->memo[self::key($criteria, $organization, $prunedCategories)] ??= $this->build($criteria, $organization, $prunedCategories);
    }

    /**
     * The one entry point of the page editor (offer phase 1, 1.11): the summary on top of the block and
     * the hint under every field all ask here with the block's `query` state, so one render builds the
     * diagnosis once ({@see for()} memoises it) no matter how many places show a part of it.
     *
     * It must never break the editor: no tenant, or any failure (logged ONCE per request), returns null
     * and every place then renders nothing.
     */
    public function forEditor(mixed $queryState): ?GridDiagnosis
    {
        // A failure before the criteria could even be read has no key: remember it under a fixed one, so a
        // broken state is logged once per request and not once per field.
        if (isset($this->failed[self::UNREADABLE])) {
            return null;
        }

        $key = null;
        $organization = null;

        try {
            $organization = TenantFeature::currentTenant();

            if ($organization === null) {
                return null;
            }

            $state = is_array($queryState) ? $queryState : [];
            $criteria = ServiceGridCriteria::fromBlockData($state);
            $pruned = (int) ($state['categories_pruned'] ?? 0);
            $key = self::key($criteria, $organization, $pruned);

            if (isset($this->failed[$key])) {
                return null;
            }

            return $this->for($criteria, $organization, $pruned);
        } catch (\Throwable $e) {
            $this->failed[$key ?? self::UNREADABLE] = true;
            Log::warning('Content grid diagnostics failed', [
                'organization_id' => $organization?->id,
                'exception' => $e::class,
                'message' => Str::limit($e->getMessage(), 200),
            ]);

            return null;
        }
    }

    private static function key(ServiceGridCriteria $criteria, Organization $organization, int $prunedCategories): string
    {
        return $organization->id.'|'.$criteria->hash().'|'.$prunedCategories;
    }

    private function build(ServiceGridCriteria $criteria, Organization $organization, int $prunedCategories): GridDiagnosis
    {
        $stats = $this->catalogueStats($criteria, $organization);
        $total = (int) $stats->total;

        // Funnel: every active filter applied cumulatively, each step counted.
        $funnel = [['key' => 'visible', 'label' => 'Widoczne w sklepie', 'count' => $total, 'zeroing' => false]];
        $counts = ['visible' => $total];
        $running = ServiceGridQuery::base($organization);
        foreach (ServiceGridQuery::filterSteps($criteria, $organization) as $key => $step) {
            $step($running);
            $count = (clone $running)->count();
            $counts[$key] = $count;
            $funnel[] = ['key' => $key, 'label' => self::FUNNEL_LABELS[$key], 'count' => $count, 'zeroing' => false];
        }

        $matching = (int) end($counts);
        $previous = null;
        foreach ($funnel as $i => $step) {
            if ($step['count'] === 0 && ($previous === null || $previous > 0)) {
                $funnel[$i]['zeroing'] = true;
                break;
            }
            $previous = $step['count'];
        }

        $shown = min($matching, $criteria->limit);

        return new GridDiagnosis(
            matching: $matching,
            shown: $shown,
            funnel: $funnel,
            hints: $this->hints($criteria, $organization, $stats, $total, $matching, $prunedCategories),
            headline: $matching === 0
                ? 'Ten blok nie wyświetli się na stronie: żaden produkt nie spełnia kryteriów.'
                : 'Pasuje '.self::products($matching).' — na stronie pokażemy '.$shown,
            headlineLevel: $matching === 0 ? GridDiagnosis::DANGER : GridDiagnosis::INFO,
        );
    }

    /**
     * One aggregate over the tenant's visible products feeds most hints.
     */
    private function catalogueStats(ServiceGridCriteria $criteria, Organization $organization): object
    {
        $new = ServiceGridQuery::NEWNESS_SQL;
        $price = ServiceGridQuery::EFFECTIVE_PRICE_SQL;

        return ServiceGridQuery::base($organization)->toBase()->selectRaw(
            'COUNT(*) as total, '
            ."SUM(CASE WHEN {$new} >= ? AND {$new} <= ? THEN 1 ELSE 0 END) as new_cnt, "
            ."MAX({$new}) as newest, "
            .'SUM(CASE WHEN services.is_popular = 1 THEN 1 ELSE 0 END) as featured_cnt, '
            .'SUM(CASE WHEN services.service_type = ? OR services.quantity_total > 0 THEN 0 ELSE 1 END) as no_stock_cnt, '
            ."SUM(CASE WHEN {$price} IS NULL OR services.price_on_request = 1 THEN 1 ELSE 0 END) as unpriced_cnt, "
            ."MIN(CASE WHEN services.price_on_request = 0 THEN {$price} END) as min_price, "
            ."MAX(CASE WHEN services.price_on_request = 0 THEN {$price} END) as max_price",
            [now()->subDays($criteria->newDays), now(), ServiceType::TimeSlot->value]
        )->first();
    }

    /**
     * Every hint carries the criteria field it is about (`GridDiagnosis::FIELDS`) or null when it is about
     * the shop as a whole; the editor shows it next to that field. Sentences, thresholds and counts are
     * independent of where a hint is shown.
     *
     * @return list<array{level: string, message: string, field: string|null}>
     */
    private function hints(ServiceGridCriteria $criteria, Organization $organization, object $stats, int $total, int $matching, int $prunedCategories): array
    {
        $hints = [];
        $add = function (string $level, string $message, ?string $field = null) use (&$hints): void {
            $hints[] = ['level' => $level, 'message' => $message, 'field' => $field];
        };

        // 1. Nothing visible at all.
        if ($total === 0) {
            $add(GridDiagnosis::WARNING, 'W sklepie nie ma jeszcze widocznych produktów — dodaj je w Produkty i opublikuj.');
        }

        // 2. Would match, but is switched off / a draft.
        $hiddenQuery = ServiceGridQuery::withHidden($organization);
        foreach (ServiceGridQuery::filterSteps($criteria, $organization) as $step) {
            $step($hiddenQuery);
        }
        $notShown = $hiddenQuery->count() - $matching;
        if ($notShown > 0) {
            $add(GridDiagnosis::WARNING, sprintf(
                '%s do kryteriów, ale %s — nie %s na stronie.',
                self::plural($notShown, "{$notShown} produkt pasuje", "{$notShown} produkty pasują", "{$notShown} produktów pasuje"),
                self::plural($notShown, 'jest nieaktywny lub w wersji roboczej', 'są nieaktywne lub w wersji roboczej', 'jest nieaktywnych lub w wersji roboczej'),
                self::plural($notShown, 'pokaże się', 'pokażą się', 'pokażą się'),
            ));
        }

        // 3. "Tylko nowe".
        if ($criteria->onlyNew && $total > 0) {
            if ((int) $stats->new_cnt === 0) {
                $add(GridDiagnosis::WARNING, sprintf(
                    'Żaden produkt nie został dodany w %s (najnowszy: %s).',
                    self::lastDays($criteria->newDays),
                    Carbon::parse((string) $stats->newest)->format('d.m.Y'),
                ), GridDiagnosis::FIELD_ONLY_NEW);
            } elseif ((int) $stats->new_cnt === $total) {
                $add(GridDiagnosis::INFO, sprintf(
                    'Wszystkie produkty (%d) dodano w ciągu %s (np. po imporcie katalogu) — filtr „nowe" niczego nie zawęża.',
                    $total,
                    self::lastDays($criteria->newDays, 'dni'),
                ), GridDiagnosis::FIELD_ONLY_NEW);
            }
        }

        // 4. "Tylko w promocji".
        if ($criteria->onlyPromo) {
            $this->promotionHints($organization, fn (string $level, string $message) => $add($level, $message, GridDiagnosis::FIELD_ONLY_PROMO));
        }

        // 5. "Tylko polecane".
        if ($criteria->onlyFeatured && $total > 0 && (int) $stats->featured_cnt === 0) {
            $add(GridDiagnosis::WARNING, 'Żaden produkt nie jest oznaczony jako Polecany — zaznacz go w Produkt → SEO i konwersja → Wyróżnienie na liście.', GridDiagnosis::FIELD_ONLY_FEATURED);
        }

        // 6. "Najczęściej zamawiane".
        if ($criteria->sort === ServiceGridCriteria::SORT_POPULAR && $matching > 0) {
            $this->popularityHints($criteria, $organization, $matching, fn (string $level, string $message) => $add($level, $message, GridDiagnosis::FIELD_SORT));
        }

        // 7. Categories.
        $this->categoryHints($criteria, $organization, $prunedCategories, fn (string $level, string $message) => $add($level, $message, GridDiagnosis::FIELD_CATEGORY_IDS));

        // 8. Price.
        if ($criteria->priceRangeInvalid) {
            $add(GridDiagnosis::WARNING, 'Cena „od" jest większa niż „do" — filtr ceny nie jest stosowany.', GridDiagnosis::FIELD_PRICE);
        }
        if ($criteria->hasPriceBound()) {
            $unpriced = (int) $stats->unpriced_cnt;
            if ($unpriced > 0) {
                $add(GridDiagnosis::INFO, sprintf(
                    '%s „cena na zapytanie" lub bez ceny pominięto przez filtr ceny.',
                    self::products($unpriced),
                ), GridDiagnosis::FIELD_PRICE);
            }
            if ($stats->min_price !== null && $stats->max_price !== null) {
                $cheapest = (float) $stats->min_price;
                $dearest = (float) $stats->max_price;
                if (($criteria->priceMin !== null && $criteria->priceMin > $dearest)
                    || ($criteria->priceMax !== null && $criteria->priceMax < $cheapest)) {
                    $add(GridDiagnosis::WARNING, sprintf(
                        'Najtańszy produkt kosztuje %s, najdroższy %s — Twój zakres nie obejmuje żadnego.',
                        self::money($cheapest),
                        self::money($dearest),
                    ), GridDiagnosis::FIELD_PRICE);
                }
            }
        }

        // 9. "Tylko na stanie".
        if ($criteria->onlyInStock) {
            if (! $organization->supportsRentals()) {
                $add(GridDiagnosis::INFO, 'Filtr dotyczy tylko produktów do wypożyczenia.', GridDiagnosis::FIELD_ONLY_IN_STOCK);
            } elseif ((int) $stats->no_stock_cnt > 0) {
                $add(GridDiagnosis::INFO, sprintf(
                    '%s stan 0 — pominięte (filtr nie uwzględnia rezerwacji na daty).',
                    self::plural((int) $stats->no_stock_cnt, "{$stats->no_stock_cnt} produkt ma", "{$stats->no_stock_cnt} produkty mają", "{$stats->no_stock_cnt} produktów ma"),
                ), GridDiagnosis::FIELD_ONLY_IN_STOCK);
            }
        }

        // 10. More matches than the limit shows and no way to see the rest.
        if ($matching > $criteria->limit && $criteria->seeAllUrl === null && $criteria->seeAllRef === null) {
            $add(GridDiagnosis::INFO, sprintf(
                'Pasuje %s, na stronie pokażemy %d — dodaj link „Zobacz wszystkie".',
                self::products($matching),
                $criteria->limit,
            ), GridDiagnosis::FIELD_SEE_ALL_URL);
        }

        return $hints;
    }

    /**
     * Three different reasons a promotion filter comes up empty; the admin fixes each in a different place.
     *
     * @param  callable(string, string): void  $add
     */
    private function promotionHints(Organization $organization, callable $add): void
    {
        $live = '(active = 1 AND (valid_from IS NULL OR valid_from <= ?) AND (valid_until IS NULL OR valid_until >= ?))';
        $now = now();

        $row = DB::table('promotions')
            ->where('organization_id', $organization->id)
            ->selectRaw(
                'COUNT(*) as total, '
                ."SUM(CASE WHEN {$live} THEN 1 ELSE 0 END) as live, "
                ."SUM(CASE WHEN {$live} AND EXISTS (SELECT 1 FROM promotion_service ps JOIN services s ON s.id = ps.service_id WHERE ps.promotion_id = promotions.id AND s.organization_id = ?) THEN 1 ELSE 0 END) as live_with_products, "
                .'MIN(CASE WHEN active = 1 AND valid_from > ? THEN valid_from END) as next_start',
                [$now, $now, $now, $now, $organization->id, $now]
            )
            ->first();

        $total = (int) $row->total;

        if ($total === 0) {
            $add(GridDiagnosis::WARNING, 'Nie masz jeszcze promocji — utwórz ją w Promocje.');

            return;
        }

        if ((int) $row->live === 0) {
            $message = sprintf(
                'Masz %s, ale żadna nie jest teraz aktywna',
                self::plural($total, "{$total} promocję", "{$total} promocje", "{$total} promocji"),
            );
            if ($row->next_start !== null) {
                $message .= '; najbliższa zaczyna się '.Carbon::parse((string) $row->next_start)->format('d.m.Y');
            }
            $add(GridDiagnosis::WARNING, $message.'.');

            return;
        }

        if ((int) $row->live_with_products === 0) {
            $add(GridDiagnosis::WARNING, 'Brak aktywnych promocji z przypisanymi produktami — przypisz produkty w Promocje → Produkty objęte promocją.');
        }
    }

    /**
     * @param  callable(string, string): void  $add
     */
    private function popularityHints(ServiceGridCriteria $criteria, Organization $organization, int $matching, callable $add): void
    {
        $query = ServiceGridQuery::filtered($criteria, $organization);
        ServiceGridQuery::joinPopularity($query, $organization);

        $row = $query->toBase()->selectRaw(
            'SUM(CASE WHEN (COALESCE(pop_orders.cnt, 0) + COALESCE(pop_appointments.cnt, 0)) > 0 THEN 1 ELSE 0 END) as with_demand'
        )->first();

        $withDemand = (int) ($row->with_demand ?? 0);
        $days = ServiceGridQuery::POPULARITY_WINDOW_DAYS;

        [$genitive, $nominative] = match (true) {
            $organization->supportsRentals() && $organization->supportsAppointments() => ['zamówień i rezerwacji', 'Zamówienia i rezerwacje'],
            $organization->supportsRentals() => ['zamówień', 'Zamówienia'],
            default => ['rezerwacji', 'Rezerwacje'],
        };

        if ($withDemand === 0) {
            $add(GridDiagnosis::WARNING, "Brak {$genitive} z ostatnich {$days} dni — sortowanie „najczęściej zamawiane\" użyje kolejności ręcznej.");
        } elseif ($withDemand < $matching) {
            $add(GridDiagnosis::INFO, "{$nominative} obejmują tylko {$withDemand} z {$matching} pasujących produktów; reszta w kolejności ręcznej.");
        }
    }

    /**
     * @param  callable(string, string): void  $add
     */
    private function categoryHints(ServiceGridCriteria $criteria, Organization $organization, int $prunedCategories, callable $add): void
    {
        // The category field is hidden (and the filter ignored) for a tenant without rentals.
        if (! $organization->supportsRentals()) {
            return;
        }

        if ($prunedCategories > 0) {
            $add(GridDiagnosis::INFO, $prunedCategories === 1
                ? 'Usunięto kategorię, której już nie ma.'
                : 'Usunięto '.self::plural($prunedCategories, "{$prunedCategories} kategorię", "{$prunedCategories} kategorie", "{$prunedCategories} kategorii").', których już nie ma.');
        }

        if ($criteria->categoryIds === []) {
            return;
        }

        $categories = RentalCategory::query()
            ->where('organization_id', $organization->id)
            ->whereIn('id', $criteria->categoryIds)
            ->get(['id', 'name', 'is_active'])
            // Hints follow the order the owner picked the categories in. Without this the
            // order is whatever the engine returns: insertion order on SQLite, index order
            // on MySQL — the same page would list them differently per environment.
            ->sortBy(fn (RentalCategory $category): int|false => array_search($category->id, $criteria->categoryIds))
            ->values();

        $visibleCounts = ServiceGridQuery::base($organization)
            ->whereIn('services.rental_category_id', $categories->pluck('id')->all())
            ->toBase()
            ->groupBy('services.rental_category_id')
            ->selectRaw('services.rental_category_id as category_id, COUNT(*) as cnt')
            ->pluck('cnt', 'category_id');

        foreach ($categories as $category) {
            if ((int) ($visibleCounts[$category->id] ?? 0) === 0) {
                $add(GridDiagnosis::WARNING, "Kategoria „{$category->name}\" nie ma aktywnych produktów.");
            }
            if (! $category->is_active) {
                $add(GridDiagnosis::INFO, "Kategoria „{$category->name}\" jest nieaktywna — jej strona jest ukryta, produkty nadal się pokażą w tym bloku.");
            }
        }
    }

    private static function products(int $n): string
    {
        return self::plural($n, "{$n} produkt", "{$n} produkty", "{$n} produktów");
    }

    /**
     * Polish plural: 1 / 2-4 (except 12-14) / the rest.
     */
    private static function plural(int $n, string $one, string $few, string $many): string
    {
        if ($n === 1) {
            return $one;
        }

        $lastTwo = $n % 100;
        $last = $n % 10;

        return ($last >= 2 && $last <= 4 && ($lastTwo < 12 || $lastTwo > 14)) ? $few : $many;
    }

    /**
     * "ostatnich 30 dniach" (locative) or, with $form = 'dni', "ostatnich 30 dni" after "w ciągu".
     */
    private static function lastDays(int $days, string $form = 'dniach'): string
    {
        if ($form === 'dni') {
            return $days === 1 ? 'ostatniego dnia' : "ostatnich {$days} dni";
        }

        return $days === 1 ? 'ostatnim dniu' : "ostatnich {$days} dniach";
    }

    private static function money(float $amount): string
    {
        $formatted = number_format($amount, 2, ',', ' ');

        return preg_replace('/,00$/', '', $formatted).' zł';
    }
}
