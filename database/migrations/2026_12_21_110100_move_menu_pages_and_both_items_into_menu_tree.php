<?php

declare(strict_types=1);

use App\Models\Organization;
use App\Support\Cms\OwnHosts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const MAX_LABEL = 100;

    /**
     * One-off move of the two old sources of the menu into the single tree (offer phase 2, step 2.6):
     *
     *  1. an item with location `both` becomes TWO items, one in the header tree and one in the footer
     *     tree (an item lives in exactly one tree);
     *  2. every page with `show_in_menu` becomes an item pointing at it (`url_ref` = `{page, id}`), in the
     *     tree its `menu_location` names (`both` = both trees). The label is `menu_label`, else the title.
     *     A page that already has an item in that tree is skipped; so is a page whose path an existing
     *     item already carries (the old merge showed such an address once, and the item won - this keeps
     *     the stand-in page `wypozyczalnia` next to a catalogue item from doubling).
     *  3. per organization and tree, the items are numbered 0, 1, 2 ... in the order the old merge showed
     *     them: the shared number (`pages.menu_order` / the old `sort`), pages before items on a tie, id.
     *
     * Raw `DB` statements, no models: model events, global scopes and the current schema of `Page` must
     * not matter to a migration. `pages.show_in_menu` is left untouched - it keeps meaning "this page is in
     * the menu" and is now kept in step with the tree (App\Support\Cms\PageMenuSync).
     * Idempotent for the shape this migration itself leaves behind: a second run finds nothing left to move
     * (entries are matched by their page pointer). It is NOT a general re-run tool - items edited by hand in
     * between (a page pointer removed, a label changed) are simply taken as they are.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            $this->splitBothItems();

            $organizationIds = DB::table('pages')->where('show_in_menu', true)->whereNotNull('organization_id')->pluck('organization_id')
                ->merge(DB::table('menu_items')->pluck('organization_id'))
                ->unique()
                ->values();

            foreach ($organizationIds as $organizationId) {
                $this->buildTrees((int) $organizationId);
            }
        });
    }

    /**
     * Best effort: the old schema (`sort`, no tree) cannot hold what the new editor allows.
     *  - items that point at a page are removed and the page gets `show_in_menu`, the location of its
     *    items (`both` when it sat in both trees) and a `menu_order` taken from the item's position, so the
     *    old page-driven menu shows it again;
     *  - everything else stays (children are detached when the schema step drops `parent_id`; a heading
     *    item stays and is skipped by the old menu for lack of an address);
     *  - the two items that came from one `both` item stay two items - the old menu shows them in the
     *    right trees either way.
     * Positions are NOT converted back to the shared scale: the merged order of the old menu is lost.
     */
    public function down(): void
    {
        DB::transaction(function (): void {
            $items = DB::table('menu_items')->orderBy('id')->get();
            $removeIds = [];
            $pageLocations = [];
            $pagePositions = [];

            foreach ($items as $item) {
                $pageId = $this->pagePointer($item->url_ref);

                if ($pageId === null) {
                    continue;
                }

                $removeIds[] = $item->id;
                $pageLocations[$pageId][$item->location] = true;
                $pagePositions[$pageId] = min($pagePositions[$pageId] ?? PHP_INT_MAX, (int) $item->position);
            }

            if ($removeIds === []) {
                return;
            }

            // Children of a removed item must not be deleted with it by the self-referencing FK.
            DB::table('menu_items')->whereIn('parent_id', $removeIds)->update(['parent_id' => null]);

            foreach ($pageLocations as $pageId => $locations) {
                DB::table('pages')->where('id', $pageId)->update([
                    'show_in_menu' => true,
                    'menu_location' => count($locations) > 1 ? 'both' : array_key_first($locations),
                    'menu_order' => min($pagePositions[$pageId], 999),
                ]);
            }

            DB::table('menu_items')->whereIn('id', $removeIds)->delete();
        });
    }

    private function splitBothItems(): void
    {
        foreach (DB::table('menu_items')->where('location', 'both')->orderBy('id')->get() as $row) {
            $copy = (array) $row;
            unset($copy['id']);
            $copy['location'] = 'footer';

            DB::table('menu_items')->insert($copy);
            DB::table('menu_items')->where('id', $row->id)->update(['location' => 'header']);
        }
    }

    private function buildTrees(int $organizationId): void
    {
        $items = DB::table('menu_items')->where('organization_id', $organizationId)->orderBy('id')->get();
        $pages = DB::table('pages')
            ->where('organization_id', $organizationId)
            ->where('show_in_menu', true)
            ->orderBy('id')
            ->get(['id', 'title', 'slug', 'menu_label', 'menu_order', 'menu_location']);

        // Addresses are compared as paths: the homepage page is "/", whatever its slug, and an item may hold
        // the absolute address of this very tenant's site (the field used to require one).
        $homepageId = $this->homepageId($organizationId);
        $hosts = $this->ownHosts($organizationId);
        $pageIdsInTree = [];
        $pathsInTree = [];

        foreach ($items as $item) {
            $pageId = $this->pagePointer($item->url_ref);

            if ($pageId !== null) {
                $pageIdsInTree[$item->location][$pageId] = true;
            }

            if (is_string($item->url) && $item->url !== '') {
                $pathsInTree[$item->location][$this->comparable($this->relative($item->url, $hosts))] = true;
            }
        }

        // [location => list of [scale, source (0 = page, 1 = item), id, existing row id|null, new row|null]]
        $entries = [];

        foreach ($items as $item) {
            $entries[$item->location][] = [(int) $item->position, 1, (int) $item->id, (int) $item->id, null];
        }

        $now = now();

        foreach ($pages as $page) {
            $path = $homepageId === (int) $page->id ? '/' : '/'.$page->slug;

            foreach ($this->locationsOf($page->menu_location) as $location) {
                if (isset($pageIdsInTree[$location][$page->id]) || isset($pathsInTree[$location][$this->comparable($path)])) {
                    continue;
                }

                $label = trim((string) ($page->menu_label ?: $page->title));
                $entries[$location][] = [(int) $page->menu_order, 0, (int) $page->id, null, [
                    'organization_id' => $organizationId,
                    'parent_id' => null,
                    'location' => $location,
                    'kind' => 'link',
                    'label' => mb_substr($label === '' ? (string) $page->slug : $label, 0, self::MAX_LABEL),
                    'url' => $path,
                    'url_ref' => json_encode(['type' => 'page', 'id' => (int) $page->id]),
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]];
            }
        }

        foreach ($entries as $list) {
            usort($list, fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

            foreach ($list as $position => [, , , $existingId, $new]) {
                if ($existingId !== null) {
                    DB::table('menu_items')->where('id', $existingId)->update(['position' => $position]);
                } else {
                    DB::table('menu_items')->insert($new + ['position' => $position]);
                }
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function locationsOf(mixed $menuLocation): array
    {
        return match ($menuLocation) {
            'footer' => ['footer'],
            'both' => ['header', 'footer'],
            default => ['header'],
        };
    }

    private function pagePointer(mixed $urlRef): ?int
    {
        $decoded = is_string($urlRef) ? json_decode($urlRef, true) : $urlRef;

        if (! is_array($decoded) || ($decoded['type'] ?? null) !== 'page') {
            return null;
        }

        $id = $decoded['id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    private function homepageId(int $organizationId): ?int
    {
        $value = DB::table('settings')
            ->where('organization_id', $organizationId)
            ->where('group', 'cms')
            ->where('key', 'homepage_page_id')
            ->value('value');

        $decoded = is_string($value) ? json_decode($value, true) : $value;
        $id = is_array($decoded) ? ($decoded[0] ?? null) : $decoded;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * @return array<int, string>
     */
    private function ownHosts(int $organizationId): array
    {
        $slug = DB::table('organizations')->where('id', $organizationId)->value('slug');

        return is_string($slug) && $slug !== ''
            ? OwnHosts::forOrganization((new Organization)->forceFill(['slug' => $slug]))
            : [];
    }

    /**
     * An absolute address on one of this tenant's own hosts as its path; anything else unchanged.
     *
     * @param  array<int, string>  $hosts
     */
    private function relative(string $url, array $hosts): string
    {
        return OwnHosts::relativise($url, $hosts)[0] ?? $url;
    }

    private function comparable(string $path): string
    {
        $path = strtolower(explode('#', trim($path), 2)[0]);

        return strlen($path) > 1 ? rtrim($path, '/') : $path;
    }
};
