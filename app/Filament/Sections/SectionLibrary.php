<?php

declare(strict_types=1);

namespace App\Filament\Sections;

use App\Filament\Support\BuilderBlocks;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGridResolver;
use App\Support\TenantFeature;
use App\Support\Terminology;

/**
 * The registry of section cards and the rules for offering them.
 *
 * Gating happens on CARDS only. Never hide a block TYPE for a tenant or a role: a hidden type drops the
 * stored sections of that type out of the editor.
 */
final class SectionLibrary
{
    /**
     * @return array<string, SectionPreset> keyed by card key, in display order
     */
    public static function all(): array
    {
        $cards = [
            new SectionPreset('hero', 'hero', SectionGroup::Start, 'Baner główny',
                'Na sam początek strony: duże zdjęcie, hasło i przyciski.', 'hero',
                ['nagłówek', 'slider', 'tło', 'przycisk', 'hero']),

            self::productGrid('picked', 'Wybrane produkty',
                'Gdy sam decydujesz, które produkty i w jakiej kolejności pokazać.', 'picked',
                ['kafelki', 'siatka', 'oferta', 'ręcznie', 'sprzęt']),
            self::productQuery('newest', 'Nowości',
                'Gdy nowo dodany sprzęt ma pokazywać się sam.', 'newest',
                ['kafelki', 'siatka', 'najnowsze', 'automatycznie', 'sprzęt'],
                ['sort' => ServiceGridCriteria::SORT_NEWEST]),
            self::productQuery('sale', 'Produkty w promocji',
                'Gdy masz obniżone ceny i mają być widoczne.', 'sale',
                ['kafelki', 'rabat', 'przecena', 'zniżka', 'okazje'],
                ['only_promo' => true]),
            self::productQuery('popular', 'Najczęściej wypożyczane',
                'Gdy klient nie wie, co wybrać, i szuka sprawdzonego sprzętu.', 'popular',
                ['kafelki', 'popularne', 'bestseller', 'hity'],
                ['sort' => ServiceGridCriteria::SORT_POPULAR], requiresModule: 'rentals'),
            new SectionPreset('included', 'service_features', SectionGroup::Products,
                Terminology::forCurrentTenant()->featuresBlockLabel(),
                'Lista tego, co klient dostaje. Pobiera się sama z karty produktu.', 'included',
                ['cechy', 'lista', 'w zestawie', 'zawiera']),

            new SectionPreset('banner', 'cta_banner', SectionGroup::Contact, 'Baner z przyciskami',
                'Szeroki pas przez całą stronę, który zachęca do rezerwacji lub kontaktu.', 'banner',
                ['wezwanie', 'przycisk', 'rezerwacja', 'kontakt', 'zadzwoń']),
            new SectionPreset('frame', 'cta', SectionGroup::Contact, 'Ramka z przyciskiem',
                'Mniejsza zachęta z jednym przyciskiem między innymi sekcjami.', 'frame',
                ['wezwanie', 'przycisk', 'kontakt']),

            new SectionPreset('features', 'feature_list', SectionGroup::Company, 'Atuty firmy',
                'Kilka krótkich powodów, dla których warto wypożyczyć u Ciebie.', 'features',
                ['zalety', 'ikony', 'dlaczego my', 'lista']),
            self::contentList('portfolio', 'portfolio', 'Realizacje',
                'Gdy chcesz pokazać zdjęcia z wykonanych prac.', 'portfolio', ['portfolio', 'zdjęcie', 'zdjęcia', 'prace']),
            self::contentList('branches', 'locations', 'Oddziały',
                'Gdy klient ma znaleźć najbliższy punkt odbioru.', 'branches', ['lokalizacje', 'adres', 'mapa', 'punkty odbioru']),
            self::contentList('news', 'posts', 'Aktualności',
                'Gdy piszesz o tym, co nowego w firmie, i chcesz pokazać wpisy.', 'news', ['wpisy', 'blog', 'posty']),
            self::contentList('promos', 'promotions', 'Promocje',
                'Gdy ogłaszasz akcje promocyjne i chcesz je wyeksponować.', 'promotions', ['akcje', 'rabaty', 'okazje']),
            new SectionPreset('quote', 'quote', SectionGroup::Company, 'Cytat',
                'Jedno wyróżnione zdanie, na przykład opinia klienta.', 'quote', ['opinia', 'referencje']),

            new SectionPreset('text', 'text_block', SectionGroup::Media, 'Tekst',
                'Dłuższy opis, na przykład zasady wynajmu lub instrukcja.', 'text', ['opis', 'akapit', 'regulamin']),
            new SectionPreset('image', 'image', SectionGroup::Media, 'Zdjęcie',
                'Jedno duże zdjęcie z podpisem.', 'image', ['obraz', 'fotografia']),
            new SectionPreset('gallery', 'gallery', SectionGroup::Media, 'Galeria',
                'Kilka zdjęć obok siebie, na przykład z placu lub magazynu.', 'gallery', ['zdjęcie', 'zdjęcia', 'obrazy', 'album']),
            new SectionPreset('video', 'video', SectionGroup::Media, 'Wideo',
                'Film z YouTube lub Vimeo, na przykład jak obsłużyć maszynę.', 'video', ['film', 'youtube']),
            new SectionPreset('cols2', 'two_columns', SectionGroup::Media, 'Dwie kolumny',
                'Dwie treści obok siebie, na przykład tekst i lista.', 'two-columns', ['układ', 'tekst']),
            new SectionPreset('cols3', 'three_columns', SectionGroup::Media, 'Trzy kolumny',
                'Trzy krótkie treści w rzędzie, na przykład kroki wynajmu.', 'three-columns', ['układ', 'tekst', 'kroki']),

            new SectionPreset('html', 'custom_html', SectionGroup::Advanced, 'Własny HTML',
                'Własny kod, na przykład formularz z innej usługi.', 'custom-html', ['kod', 'skrypt', 'osadzenie'],
                superAdminOnly: true),
        ];

        return array_combine(array_column($cards, 'key'), $cards);
    }

    /**
     * The cards this user may add in this editor, for the current tenant.
     *
     * @return array<string, SectionPreset>
     */
    public static function available(SectionEditor $editor, ?string $variant = null): array
    {
        $tenant = TenantFeature::currentTenant();
        $isSuperAdmin = auth()->user()?->hasRole('super-admin') ?? false;
        $contentTypes = ContentGridResolver::availableContentTypes($tenant);

        return array_filter(self::all(), function (SectionPreset $card) use ($editor, $variant, $tenant, $isSuperAdmin, $contentTypes): bool {
            if (! $editor->renders($card->type, $variant)) {
                return false;
            }

            if ($card->superAdminOnly && ! $isSuperAdmin) {
                return false;
            }

            if ($card->requiresModule !== null && $tenant !== null && ! $tenant->hasModule($card->requiresModule)) {
                return false;
            }

            $contentType = $card->state['content_type'] ?? null;

            return $contentType === null || isset($contentTypes[$contentType]);
        });
    }

    /**
     * The card a STORED section corresponds to - it names the section and draws its picture. Null when the
     * block's settings match no card.
     *
     * @param  array<string, mixed>  $data  the block's own data
     */
    public static function matching(string $type, array $data): ?SectionPreset
    {
        $cards = self::all();

        if ($type !== 'content_grid') {
            foreach ($cards as $card) {
                if ($card->type === $type) {
                    return $card;
                }
            }

            return null;
        }

        $key = match ($data['content_type'] ?? null) {
            'services' => self::productGridKey($data),
            'posts' => 'news',
            'promotions' => 'promos',
            'portfolio' => 'portfolio',
            'locations' => 'branches',
            default => null,
        };

        return $key === null ? null : $cards[$key];
    }

    /** @param  array<string, mixed>  $data */
    private static function productGridKey(array $data): ?string
    {
        if (($data['mode'] ?? null) !== 'query') {
            return 'picked';
        }

        $query = is_array($data['query'] ?? null) ? $data['query'] : [];
        $sort = $query['sort'] ?? null;

        return match (true) {
            (bool) ($query['only_promo'] ?? false) => 'sale',
            $sort === ServiceGridCriteria::SORT_POPULAR => 'popular',
            $sort === ServiceGridCriteria::SORT_NEWEST, (bool) ($query['only_new'] ?? false) => 'newest',
            default => null,
        };
    }

    /** @param  array<int, string>  $synonyms */
    private static function productGrid(string $key, string $label, string $description, string $picture, array $synonyms): SectionPreset
    {
        return new SectionPreset($key, 'content_grid', SectionGroup::Products, $label, $description, $picture, $synonyms, [
            'content_type' => 'services',
            'mode' => 'manual',
            'columns' => '4',
            'heading' => $label,
        ]);
    }

    /**
     * @param  array<int, string>  $synonyms
     * @param  array<string, mixed>  $query
     */
    private static function productQuery(string $key, string $label, string $description, string $picture, array $synonyms, array $query, ?string $requiresModule = null): SectionPreset
    {
        return new SectionPreset($key, 'content_grid', SectionGroup::Products, $label, $description, $picture, $synonyms, [
            'content_type' => 'services',
            'mode' => 'query',
            'columns' => '4',
            'heading' => $label,
            'query' => [...BuilderBlocks::gridQueryDefaults(), 'limit' => 8, ...$query],
        ], requiresModule: $requiresModule);
    }

    /** @param  array<int, string>  $synonyms */
    private static function contentList(string $key, string $contentType, string $label, string $description, string $picture, array $synonyms): SectionPreset
    {
        return new SectionPreset($key, 'content_grid', SectionGroup::Company, $label, $description, $picture, $synonyms, [
            'content_type' => $contentType,
            'heading' => $label,
        ]);
    }
}
