<?php

declare(strict_types=1);

namespace App\Support\Cms;

use App\Enums\MenuItemKind;
use App\Enums\MenuLocation;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps `Page::$show_in_menu` / `$menu_location` in step with the menu tree, both ways. The tree
 * (`menu_items`) is the single source of what the public menu shows; the page flag is a convenience:
 *
 *  - page -> tree ({@see onSaved()}): switching "Pokaż w menu" on appends the page to the END of the tree(s)
 *    its `menu_location` names (`both` = header and footer) unless it is already there; switching it off
 *    removes every entry that points at the page (children of a removed entry take its place - nothing the
 *    owner arranged below it is lost); changing only the location moves the page's entries accordingly.
 *    Saving a page without touching those fields changes nothing, so a tree arranged by hand is never
 *    reshuffled by an unrelated page edit.
 *  - tree -> page ({@see reconcile()}): after the tree is saved, a page that has an entry has the flag on
 *    (and the location of the trees it sits in), one that has none has it off.
 *
 * Every query carries an explicit organization id: this runs from seeders, imports and queues where the
 * models' global scope does nothing (`models.md`). The page flags are written with the query builder, not
 * the model, so no `Page::saved` event fires and the two directions cannot call each other.
 */
final class PageMenuSync
{
    /**
     * A new page (`created`, not `saved`: `wasRecentlyCreated` stays true on the instance for every later
     * save of it, which would re-run the sync on unrelated edits).
     */
    public function onCreated(Page $page): void
    {
        if ($page->show_in_menu) {
            $this->sync($page);
        }
    }

    /**
     * An existing page whose menu fields were changed by this save.
     */
    public function onSaved(Page $page): void
    {
        if ($page->wasChanged(['show_in_menu', 'menu_location'])) {
            $this->sync($page);
        }
    }

    private function sync(Page $page): void
    {
        if ($page->organization_id === null) {
            return;
        }

        $organizationId = (int) $page->organization_id;
        $targets = $page->show_in_menu ? $this->locationsOf($page->menu_location) : [];

        DB::transaction(function () use ($page, $organizationId, $targets): void {
            $present = [];

            foreach ($this->itemsOf($organizationId) as $item) {
                if (! $this->pointsAt($item, (int) $page->id)) {
                    continue;
                }

                if (in_array($item->location->value, $targets, true)) {
                    $present[$item->location->value] = true;

                    continue;
                }

                $this->remove($item);
            }

            foreach ($targets as $location) {
                if (! isset($present[$location])) {
                    $this->append($page, $organizationId, $location);
                }
            }
        });
    }

    /**
     * Aligns the page flags of one organization with the tree. Call it inside the transaction that saved
     * the tree.
     */
    public function reconcile(int $organizationId): void
    {
        $locationsByPage = [];

        foreach ($this->itemsOf($organizationId) as $item) {
            $pointer = $item->pointer();

            if ($pointer !== null && $pointer->type === LinkRef::PAGE) {
                $locationsByPage[(int) $pointer->id][$item->location->value] = true;
            }
        }

        $pages = DB::table('pages')
            ->where('organization_id', $organizationId)
            ->where(function ($query) use ($locationsByPage): void {
                $query->where('show_in_menu', true);

                if ($locationsByPage !== []) {
                    $query->orWhereIn('id', array_keys($locationsByPage));
                }
            })
            ->get(['id', 'show_in_menu', 'menu_location']);

        foreach ($pages as $page) {
            $inTree = $locationsByPage[$page->id] ?? null;

            if ($inTree === null) {
                if ($page->show_in_menu) {
                    DB::table('pages')->where('id', $page->id)->update(['show_in_menu' => false]);
                }

                continue;
            }

            $location = count($inTree) > 1 ? MenuLocation::BOTH->value : array_key_first($inTree);

            if (! $page->show_in_menu || $page->menu_location !== $location) {
                DB::table('pages')->where('id', $page->id)->update(['show_in_menu' => true, 'menu_location' => $location]);
            }
        }
    }

    /**
     * @return Collection<int, MenuItem>
     */
    private function itemsOf(int $organizationId): Collection
    {
        return MenuItem::withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    private function pointsAt(MenuItem $item, int $pageId): bool
    {
        $pointer = $item->pointer();

        return $pointer !== null && $pointer->type === LinkRef::PAGE && (int) $pointer->id === $pageId;
    }

    /**
     * @return array<int, string>
     */
    private function locationsOf(MenuLocation|string|null $location): array
    {
        $value = $location instanceof MenuLocation ? $location->value : $location;

        return match ($value) {
            MenuLocation::FOOTER->value => [MenuLocation::FOOTER->value],
            MenuLocation::BOTH->value => [MenuLocation::HEADER->value, MenuLocation::FOOTER->value],
            default => [MenuLocation::HEADER->value],
        };
    }

    private function append(Page $page, int $organizationId, string $location): void
    {
        $last = MenuItem::withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->where('location', $location)
            ->whereNull('parent_id')
            ->max('position');

        $organization = Organization::query()->find($organizationId);
        $path = $organization === null
            ? null
            : app(LinkResolver::class)->cachePath(new LinkRef(LinkRef::PAGE, (int) $page->id), $organization);

        $label = trim((string) ($page->menu_label ?: $page->title));

        $item = new MenuItem([
            'location' => $location,
            'kind' => MenuItemKind::LINK,
            'label' => mb_substr($label === '' ? (string) $page->slug : $label, 0, MenuTree::MAX_LABEL),
            'url' => $path ?? '/'.$page->slug,
            'url_ref' => (new LinkRef(LinkRef::PAGE, (int) $page->id))->toArray(),
            'position' => $last === null ? 0 : ((int) $last) + 1,
            'is_active' => true,
        ]);
        // Not mass-assignable: the tenant is explicit (no ambient tenant in a seeder or a queue).
        $item->forceFill(['organization_id' => $organizationId, 'parent_id' => null])->save();
    }

    /**
     * Removes one entry; its children move up into its place (same order), so nothing is deleted with it.
     */
    private function remove(MenuItem $item): void
    {
        $siblings = MenuItem::withoutGlobalScope('organization')
            ->where('organization_id', $item->organization_id)
            ->where('location', $item->location->value)
            ->where('parent_id', $item->parent_id)
            ->orderBy('position')->orderBy('id')
            ->get();

        $children = MenuItem::withoutGlobalScope('organization')
            ->where('organization_id', $item->organization_id)
            ->where('parent_id', $item->id)
            ->orderBy('position')->orderBy('id')
            ->get();

        $order = [];

        foreach ($siblings as $sibling) {
            if ($sibling->id === $item->id) {
                array_push($order, ...$children->all());
            } else {
                $order[] = $sibling;
            }
        }

        foreach ($order as $position => $entry) {
            if ($entry->parent_id !== $item->parent_id || $entry->position !== $position) {
                $entry->forceFill(['parent_id' => $item->parent_id, 'position' => $position])->save();
            }
        }

        $item->delete();
    }
}
