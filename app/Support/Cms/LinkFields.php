<?php

declare(strict_types=1);

namespace App\Support\Cms;

/**
 * The ONE list of block fields that hold a link (`url`) and may carry a pointer (`url_ref`).
 *
 * Read by the resolver warm-up, the relativising command and the editor warnings, so none of them has
 * to guess which `url` keys are links (`video.url` is NOT one: an external film address). A test
 * compares this map with the `LinkPicker` usages in `BuilderBlocks::allBlocks()`, so a new link field
 * cannot be added to the panel without being listed here.
 */
final class LinkFields
{
    /**
     * Block type => paths inside the block's `data`. `*` iterates the children of a list.
     *
     * @var array<string, array<int, string>>
     */
    public const MAP = [
        'hero' => ['cta_buttons.*.url'],
        'cta_banner' => ['cta_buttons.*.url'],
        'cta' => ['button_url'],
        'content_grid' => ['query.see_all_url'],
    ];

    public const REF_SUFFIX = '_ref';

    /**
     * @return array<int, string>
     */
    public static function forBlock(string $blockType): array
    {
        return self::MAP[$blockType] ?? [];
    }

    public static function refKey(string $urlKey): string
    {
        return $urlKey.self::REF_SUFFIX;
    }

    /**
     * Calls `$callback(array &$container, string $urlKey, string $path)` for every link field present in
     * the blocks (the container is the array that holds `$urlKey` and `$urlKey_ref`) and returns the
     * blocks as modified by the callback. Malformed blocks are skipped, never reported.
     *
     * @param  array<int|string, mixed>  $blocks
     * @return array<int|string, mixed>
     */
    public static function each(array $blocks, callable $callback): array
    {
        foreach (array_keys($blocks) as $index) {
            $type = is_array($blocks[$index]) ? ($blocks[$index]['type'] ?? null) : null;

            if (! is_string($type) || ! is_array($blocks[$index]['data'] ?? null)) {
                continue;
            }

            foreach (self::forBlock($type) as $pattern) {
                self::visit($blocks[$index]['data'], explode('.', $pattern), "{$index}.data", $callback);
            }
        }

        return $blocks;
    }

    /**
     * Every well-formed pointer stored in the blocks.
     *
     * @param  array<int|string, mixed>  $blocks
     * @return array<int, LinkRef>
     */
    public static function refs(array $blocks): array
    {
        $refs = [];

        self::each($blocks, function (array &$container, string $urlKey) use (&$refs): void {
            // Stored JSON holds `{type, id}`; the editor's form state holds the Select's `type:id`.
            $value = $container[self::refKey($urlKey)] ?? null;
            $ref = LinkRef::fromMixed($value) ?? LinkRef::fromKey($value);

            if ($ref !== null) {
                $refs[] = $ref;
            }
        });

        return $refs;
    }

    /**
     * @param  array<int|string, mixed>  $node
     * @param  array<int, string>  $segments
     */
    private static function visit(array &$node, array $segments, string $path, callable $callback): void
    {
        $segment = array_shift($segments);

        if ($segments === []) {
            $callback($node, $segment, $path.'.'.$segment);

            return;
        }

        if ($segment === '*') {
            foreach (array_keys($node) as $key) {
                if (is_array($node[$key])) {
                    self::visit($node[$key], $segments, $path.'.'.$key, $callback);
                }
            }

            return;
        }

        if (isset($node[$segment]) && is_array($node[$segment])) {
            self::visit($node[$segment], $segments, $path.'.'.$segment, $callback);
        }
    }
}
