<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Forms\Components\SectionBuilder;
use App\Filament\Sections\SectionLibrary;
use App\Filament\Sections\SectionPreset;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGridResolver;
use App\Support\Storefront\ProductTabsBlock;
use Filament\Forms\Components\Builder\Block;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;

/**
 * Gives the items of a section list a readable header: picture, "<name> — <short summary>" and badges.
 *
 * PRESENTATION ONLY. It swaps each block's label for a closure; it never touches a block's name, schema,
 * defaults or dehydration, so what a block saves is exactly what BuilderBlocks defines. SectionBuilder
 * applies it to every editor.
 *
 * With an item key (a header being rendered) the label is markup; without one it is plain text -
 * the type name alone when there is no state either.
 */
final class BuilderBlockSummary
{
    private const SEPARATOR = ' — ';

    private const MAX_LENGTH = 60;

    /**
     * Candidate keys per block type, first non-blank wins. Types not listed use FALLBACK_KEYS.
     *
     * @var array<string, array<int, string>>
     */
    private const KEYS_BY_TYPE = [
        'text_block' => ['content'],
        'image' => ['caption', 'alt'],
        'video' => ['caption', 'url'],
        'quote' => ['quote'],
        'cta' => ['heading', 'description', 'button_text'],
        'two_columns' => ['left_column', 'right_column'],
        'three_columns' => ['column_1', 'column_2', 'column_3'],
        'hero' => ['title', 'subtitle'],
        'content_grid' => ['heading', 'subheading'],
        'category_tiles' => ['heading', 'subheading'],
        'product_tabs' => ['heading', 'subheading'],
        'inquiry_form' => ['heading', 'subheading'],
        'feature_list' => ['heading', 'subheading'],
        'cta_banner' => ['heading', 'subheading'],
        'custom_html' => ['html'],
        'service_features' => ['heading'],
    ];

    private const FALLBACK_KEYS = ['heading', 'title', 'content', 'text'];

    /**
     * @param  array<int, Block>  $blocks
     * @return array<int, Block>
     */
    public static function apply(array $blocks): array
    {
        return array_map(function (Block $block): Block {
            $type = $block->getName();
            $typeLabel = (string) $block->getLabel();

            return $block->label(function (Block $component, ?array $state, ?string $key) use ($type, $typeLabel): string|HtmlString {
                if ($key === null) {
                    return self::plain($type, $typeLabel, $state);
                }

                $builder = $component->getContainer()->getParentComponent();

                return self::header($builder instanceof SectionBuilder ? $builder : null, $key, $type, $typeLabel, $state ?? []);
            });
        }, $blocks);
    }

    /**
     * "<name> — <summary>" as text. The summary is left out when it only repeats the name.
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function plain(string $type, string $typeLabel, ?array $data): string
    {
        if ($data === null) {
            return $typeLabel;
        }

        $name = SectionLibrary::matching($type, $data)?->label ?? $typeLabel;
        $summary = self::distinctSummary($type, $name, $data);

        return $summary === null ? $name : $name.self::SEPARATOR.$summary;
    }

    /** Polish plural: 1 sekcja, 2-4 sekcje, 5+ (and 12-14, 22-24 are NOT few) sekcji. */
    public static function plural(int $count, string $one, string $few, string $many): string
    {
        $lastTwo = $count % 100;
        $last = $count % 10;

        return match (true) {
            $count === 1 => $one,
            $last >= 2 && $last <= 4 && ($lastTwo < 12 || $lastTwo > 14) => $few,
            default => $many,
        };
    }

    /** @param  array<string, mixed>  $data */
    private static function distinctSummary(string $type, string $name, array $data): ?string
    {
        $summary = self::summarize($type, $data);

        return $summary === null || mb_strtolower($summary) === mb_strtolower($name) ? null : $summary;
    }

    /** @param  array<string, mixed>  $data */
    private static function header(?SectionBuilder $builder, string $key, string $type, string $typeLabel, array $data): HtmlString
    {
        $card = SectionLibrary::matching($type, $data);
        $name = $card?->label ?? $typeLabel;
        $summary = self::distinctSummary($type, $name, $data);

        $html = '<img class="sb-thumb" alt="" src="'.SectionPreset::pictureDataUri($card?->picture ?? ($type === 'content_grid' ? 'picked' : 'text')).'">'
            .'<span class="sb-name"><strong>'.e($name).'</strong>'
            .($summary === null ? '' : '<span class="sb-title">'.e(self::SEPARATOR.$summary).'</span>')
            .'</span>';

        $chips = $builder?->sectionHasErrors($key) ? ' <span class="sb-chip sb-chip--error">Uzupełnij pola</span>' : '';

        foreach (self::badges($builder, $type, $data) as [$tone, $text]) {
            // The leading space keeps the words apart where Filament strips the tags (reorder texts).
            $chips .= ' <span class="sb-chip sb-chip--'.$tone.'">'.e($text).'</span>';
        }

        if ($builder !== null) {
            $chips .= self::pickReminder($builder, $key, $type, $data);
        }

        return new HtmlString($html.($chips === '' ? '' : ' <span class="sb-chips">'.$chips.'</span>'));
    }

    /**
     * Only what is true from the block's own state - no queries.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array{0: string, 1: string}> [tone, text]
     */
    private static function badges(?SectionBuilder $builder, string $type, array $data): array
    {
        $badges = [];

        if ($builder !== null && ! $builder->getEditor()->renders($type, $builder->getVariant())) {
            $badges[] = ['warn', 'Nie pokaże się na tej stronie'];
        }

        if ($type === 'category_tiles' || $type === 'product_tabs') {
            return [...$badges, ...self::categoryBadges($type, $data)];
        }

        if ($type !== 'content_grid') {
            return $badges;
        }

        if (blank($data['content_type'] ?? null)) {
            $badges[] = ['warn', 'Wybierz, co pokazać'];
        } elseif (ContentGridResolver::showsAllLocations($data['content_type'], $data)) {
            $badges[] = ['ok', 'Wszystkie aktywne oddziały'];
        } elseif ($data['content_type'] === 'services' && ($data['mode'] ?? null) === 'query') {
            $limit = $data['query']['limit'] ?? null;

            if (is_numeric($limit) && (int) $limit >= 1 && (int) $limit <= ServiceGridCriteria::MAX_QUERY_ITEMS) {
                $badges[] = ['ok', 'Do '.(int) $limit.' '.((int) $limit === 1 ? 'produktu' : 'produktów')];
            }
        }

        return $badges;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{0: string, 1: string}>
     */
    private static function categoryBadges(string $type, array $data): array
    {
        $badges = [];

        if (($data['source'] ?? null) === 'picked') {
            $count = count(array_filter((array) ($data['category_ids'] ?? [])));

            $badges[] = $count === 0
                ? ['warn', 'Wybierz kategorie']
                : ['ok', $count.' '.self::plural($count, 'wybrana kategoria', 'wybrane kategorie', 'wybranych kategorii')];
        }

        $perTab = $data['per_tab'] ?? null;

        if ($type === 'product_tabs' && is_numeric($perTab) && in_array((int) $perTab, ProductTabsBlock::PER_TAB, true)) {
            $badges[] = ['ok', 'Do '.(int) $perTab.' produktów w zakładce'];
        }

        return $badges;
    }

    /**
     * "Wybierz elementy" on a hand-picked list. Picking is not a live field, so the chip follows the state the
     * browser holds: it goes away (and comes back) without a request. The text is only there while the list is
     * empty - Filament also reads the header, tags stripped, into the reorder description.
     *
     * @param  array<string, mixed>  $data
     */
    private static function pickReminder(SectionBuilder $builder, string $key, string $type, array $data): string
    {
        $contentType = $data['content_type'] ?? null;

        if ($type !== 'content_grid' || blank($contentType) || ($contentType === 'services' && ($data['mode'] ?? null) === 'query')
            || ContentGridResolver::showsAllLocations($contentType, $data)) {
            return '';
        }

        $empty = array_filter((array) ($data['content_items'] ?? [])) === [];
        $picked = 'Object.keys($wire.$get('.Js::from("{$builder->getStatePath()}.{$key}.data.content_items")->toHtml().') ?? {}).length';

        return ' <span class="sb-chip sb-chip--warn" x-data x-show="! '.$picked.'" x-text="'.$picked.' ? \'\' : \'Wybierz elementy\'"'
            .($empty ? '' : ' style="display: none"').'>'.($empty ? 'Wybierz elementy' : '').'</span>';
    }

    /**
     * @param  array<string, mixed>|null  $data  the block's own data (what the Builder keeps under `data`)
     */
    public static function summarize(string $type, ?array $data): ?string
    {
        if (blank($data)) {
            return null;
        }

        if ($type === 'gallery') {
            $count = is_array($data['images'] ?? null) ? count(array_filter($data['images'])) : 0;

            return $count > 0 ? self::photos($count) : null;
        }

        foreach (self::KEYS_BY_TYPE[$type] ?? self::FALLBACK_KEYS as $key) {
            if (filled($text = self::plainText($data[$key] ?? null))) {
                return Str::limit($text, self::MAX_LENGTH);
            }
        }

        if ($type === 'feature_list' && is_array($features = $data['features'] ?? null)) {
            $first = reset($features);

            if (is_array($first) && filled($text = self::plainText($first['title'] ?? null))) {
                return Str::limit($text, self::MAX_LENGTH);
            }
        }

        return null;
    }

    /**
     * Text of a field's state. Strings may carry HTML; RichEditor keeps its state as a TipTap document
     * (nested arrays whose leaves are `['type' => 'text', 'text' => '...']`) while the form is open.
     */
    private static function plainText(mixed $value): ?string
    {
        if (is_array($value)) {
            // TipTap text nodes are already plain text (a literal "<script>" typed into the editor is text, not
            // markup), so they skip the HTML clean-up below. Blade escapes whatever reaches the header.
            $text = implode(' ', self::tipTapBlocks($value));
        } elseif (is_string($value)) {
            // `<script>` / `<style>` bodies are code, not text: drop them with their contents before stripping tags.
            $value = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $value);
            $text = html_entity_decode(strip_tags(str_replace('<', ' <', $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } else {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? null : $text;
    }

    /**
     * One string per text block: the text nodes of a paragraph are joined with '' ("Super<b>cena</b>" stays
     * "Supercena"), the paragraphs themselves are joined by the caller with a space.
     *
     * @param  array<mixed>  $node
     * @return array<int, string>
     */
    private static function tipTapBlocks(array $node): array
    {
        if (is_string($node['text'] ?? null)) {
            return [$node['text']];
        }

        $children = array_values(array_filter(is_array($node['content'] ?? null) ? $node['content'] : [], 'is_array'));
        $isInlineContainer = array_filter($children, fn (array $child): bool => is_string($child['text'] ?? null)) !== [];

        if ($isInlineContainer) {
            return [implode('', array_merge(...array_map(fn (array $child): array => self::tipTapBlocks($child), $children)))];
        }

        return array_merge([], ...array_map(fn (array $child): array => self::tipTapBlocks($child), $children));
    }

    private static function photos(int $count): string
    {
        return $count.' '.self::plural($count, 'zdjęcie', 'zdjęcia', 'zdjęć');
    }
}
