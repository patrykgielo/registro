<?php

declare(strict_types=1);

namespace App\Support\Cms;

use App\Enums\MenuItemKind;
use App\Enums\MenuLocation;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Services\NavigationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The menu editor's backend (offer phase 2, step 2.6): the menu as a draft array that a Livewire page edits
 * in memory and writes back in one go.
 *
 * Two trees, one per location (`header`, `footer`). A tree is a list of top-level NODES; a node may hold
 * a list of `children` (one level, links only). A draft is `['header' => list<node>, 'footer' => list<node>]`.
 *
 * Node (what {@see load()} returns; {@see save()} reads only the fields marked "in"):
 *
 *   id          int|null  in   the row (null = not saved yet); must belong to the organization
 *   key         string    -    stable identity for the editor (`i<id>`, or the client's own for a new node)
 *   label       string    in   what the visitor reads, 1-100 characters
 *   kind        string    in   `link` | `heading` (a title without a link)
 *   url         ?string   in   own address / `#anchor` / `mailto:` / `tel:`, or the cached path of the pointer
 *   url_ref     ?array    in   `{type, id}` pointer (wins over `url` at render time)
 *   is_active   bool      in   an inactive node is kept but not shown
 *   children    list      in   same shape, `children` empty, `kind` link
 *   -- computed by {@see describe()}, ignored on save --
 *   visible     bool      will the public site show this node (same rules as the storefront)
 *   target_type string    "Strona" | "Katalog" | "Kategoria" | "Produkt" | "Promocja" | "Własny link" | "Nagłówek"
 *   target_label string   the target's name ("Zimowa promocja nagrzewnic"), the address for an own link
 *   path        ?string   what the node resolves to (a relative path or the own address)
 *   status      string    `ok` | `hidden` | `missing` | `invalid` | `inactive`
 *   warning     ?string   why it does not lead anywhere, Polish ("promocja „X” już się zakończyła"), or null
 *
 * Writes touch ONLY `menu_items` of the given organization and, through {@see PageMenuSync::reconcile()},
 * the `show_in_menu` / `menu_location` flags of its pages. Nothing is read from a node that could move a
 * row across organizations or set a parent: `organization_id`, `parent_id`, `position` and `location`
 * come from the position of the node in the draft.
 */
final class MenuTree
{
    public const MAX_LABEL = 100;

    /** Most nodes (top level and children together) in one location. */
    public const MAX_NODES = 200;

    /** Most distinct pointers the two trees can hold; the resolver's per-request cap is raised to this. */
    public const MAX_REFS = 2 * self::MAX_NODES;

    /** @var array<string, true> `type:id` of the pointers of the draft being validated that belong to ANOTHER organization */
    private array $foreignKeys = [];

    public function __construct(private readonly PageMenuSync $pages) {}

    /**
     * One tree as stored: normalised nodes with `key`, WITHOUT the computed fields.
     *
     * @return array<int, array<string, mixed>>
     */
    public function nodes(Organization $organization, MenuLocation|string $location): array
    {
        $rows = MenuItem::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->where('location', $this->location($location)->value)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $present = $rows->pluck('id')->flip();
        $byParent = $rows->filter(fn (MenuItem $row): bool => $row->parent_id !== null && $present->has($row->parent_id))->groupBy('parent_id');
        $topLevel = $rows->filter(fn (MenuItem $row): bool => $row->parent_id === null || ! $present->has($row->parent_id));

        return $topLevel->map(function (MenuItem $row) use ($byParent): array {
            $children = ($byParent->get($row->id) ?? collect())
                ->map(fn (MenuItem $child): array => $this->nodeOf($child, []))
                ->values()
                ->all();

            return $this->nodeOf($row, $children);
        })->values()->all();
    }

    /**
     * One tree with the computed fields: what the editor shows.
     *
     * @return array<int, array<string, mixed>>
     */
    public function load(Organization $organization, MenuLocation|string $location): array
    {
        return $this->describe($organization, $this->nodes($organization, $location));
    }

    /**
     * @return array{header: array<int, array<string, mixed>>, footer: array<int, array<string, mixed>>}
     */
    public function loadAll(Organization $organization): array
    {
        return [
            MenuLocation::HEADER->value => $this->load($organization, MenuLocation::HEADER),
            MenuLocation::FOOTER->value => $this->load($organization, MenuLocation::FOOTER),
        ];
    }

    /**
     * Adds the computed fields to a tree (stored or a draft the editor just changed). Never writes.
     * One resolver pass for the whole tree: the number of queries does not grow with the number of nodes.
     *
     * @param  array<int, mixed>  $nodes
     * @return array<int, array<string, mixed>>
     */
    public function describe(Organization $organization, array $nodes): array
    {
        $nodes = $this->normalise($nodes);
        $resolver = app(LinkResolver::class);
        $resolver->allowUpTo(self::MAX_REFS);
        $visible = array_flip($this->keysOf($this->navigation()->resolveNodes($nodes, $organization, true)));
        $meta = $this->metaOf($nodes, $organization);

        return array_map(function (array $node) use ($organization, $resolver, $visible, $meta): array {
            $node['children'] = array_map(
                fn (array $child): array => $child + $this->computed($child, $organization, $resolver, isset($visible[$child['key']]), $meta, ! $node['is_active']),
                $node['children'],
            );

            return $node + $this->computed($node, $organization, $resolver, isset($visible[$node['key']]), $meta);
        }, $nodes);
    }

    /**
     * A new, unsaved node for the editor ("Dodaj"): the label defaults to the target's name.
     *
     * @return array<string, mixed>
     */
    public function newNode(Organization $organization, MenuItemKind $kind = MenuItemKind::LINK, ?LinkRef $ref = null, ?string $url = null, ?string $label = null): array
    {
        $label ??= $ref !== null ? (app(LinkResolver::class)->resolve($ref, $organization)->name ?? '') : '';

        $node = [
            'id' => null,
            'key' => (string) Str::uuid(),
            'label' => mb_substr(trim($label), 0, self::MAX_LABEL),
            'kind' => $kind->value,
            'url' => $kind === MenuItemKind::HEADING ? null : ($ref !== null ? app(LinkResolver::class)->cachePath($ref, $organization) : $url),
            'url_ref' => $kind === MenuItemKind::HEADING ? null : $ref?->toArray(),
            'is_active' => true,
            'children' => [],
        ];

        return $this->describe($organization, [$node])[0];
    }

    /**
     * Tolerant coercion of whatever the editor holds into well-formed nodes (never throws): the shape
     * the other methods work on. Children are kept one level deep only. {@see validate()} judges the
     * raw draft - this is for rendering and describing.
     *
     * @param  array<int, mixed>  $nodes
     * @return array<int, array<string, mixed>>
     */
    public function normalise(array $nodes, bool $child = false): array
    {
        $result = [];

        foreach ($nodes as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $id = $this->id($raw['id'] ?? null);
            $heading = ($raw['kind'] ?? null) === MenuItemKind::HEADING->value && ! $child;
            $url = is_string($raw['url'] ?? null) ? trim($raw['url']) : null;

            $result[] = [
                'id' => $id,
                'key' => is_string($raw['key'] ?? null) && $raw['key'] !== '' ? $raw['key'] : ($id !== null ? 'i'.$id : (string) Str::uuid()),
                'label' => is_string($raw['label'] ?? null) ? trim($raw['label']) : '',
                'kind' => $heading ? MenuItemKind::HEADING->value : MenuItemKind::LINK->value,
                'url' => $heading || $url === '' ? null : $url,
                'url_ref' => $heading || ! is_array($raw['url_ref'] ?? null) ? null : $raw['url_ref'],
                'is_active' => (bool) ($raw['is_active'] ?? true),
                'children' => $child || ! is_array($raw['children'] ?? null) ? [] : $this->normalise(array_values($raw['children']), true),
            ];
        }

        return $result;
    }

    /**
     * What is wrong with a draft, as `dot.path => Polish message` (empty = valid). Paths read
     * `header.2.label`, `footer.0.children.1.url` - the editor puts the message next to that field.
     * A pointer to a target that is merely hidden or deleted is NOT an error (it is a warning, see
     * `warning`): it must not stop the owner from saving the rest of the menu.
     *
     * @param  array<string, mixed>  $drafts  `['header' => list, 'footer' => list]`, both required
     * @return array<string, string>
     */
    public function validate(Organization $organization, array $drafts): array
    {
        $own = MenuItem::withoutGlobalScope('organization')->where('organization_id', $organization->id)->pluck('id')->all();

        return $this->validateAgainst($organization, $drafts, $own);
    }

    /**
     * Writes both trees in ONE transaction. Rows of the organization that are in neither draft are deleted.
     * Throws a {@see ValidationException} keyed like {@see validate()} (nothing is written then), or one
     * keyed `revision` when `$revision` (from {@see revision()} at load time) no longer matches - somebody
     * else (or a page's "Pokaż w menu" switch) changed the menu since, and saving would silently undo it.
     *
     * @param  array<string, mixed>  $drafts
     * @return array{header: array<int, array<string, mixed>>, footer: array<int, array<string, mixed>>} the stored trees, with the new ids
     */
    public function save(Organization $organization, array $drafts, ?string $revision = null): array
    {
        $resolver = app(LinkResolver::class);
        $resolver->allowUpTo(self::MAX_REFS);

        DB::transaction(function () use ($organization, $drafts, $revision, $resolver): void {
            // Serialises concurrent saves of one menu (MySQL; a no-op on SQLite). The organization row is locked
            // first: a menu with no rows yet has nothing else to lock, and two first saves would both insert.
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();

            $existing = MenuItem::withoutGlobalScope('organization')
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($revision !== null && ! hash_equals($this->revisionOf($existing), $revision)) {
                throw ValidationException::withMessages(['revision' => 'Menu zostało zmienione, odkąd je otworzyłeś. Odśwież widok i ponów zmiany.']);
            }

            $errors = $this->validateAgainst($organization, $drafts, $existing->keys()->all());

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $kept = [];

            foreach ([MenuLocation::HEADER, MenuLocation::FOOTER] as $location) {
                foreach (array_values($drafts[$location->value]) as $position => $node) {
                    $row = $this->write($organization, $existing, $location, null, $position, $node, $resolver);
                    $kept[] = $row->id;

                    foreach (array_values($node['children'] ?? []) as $childPosition => $child) {
                        $kept[] = $this->write($organization, $existing, $location, $row->id, $childPosition, $child, $resolver)->id;
                    }
                }
            }

            // After the upserts: a kept child has been re-parented by now, so the parent's cascade does not take it.
            $stale = $existing->keys()->diff($kept)->values()->all();

            if ($stale !== []) {
                MenuItem::withoutGlobalScope('organization')
                    ->where('organization_id', $organization->id)
                    ->whereIn('id', $stale)
                    ->delete();
            }

            $this->pages->reconcile($organization->id);
        });

        // After the commit: a cache cleared inside the transaction can be refilled with the OLD tree by a
        // request that reads before the commit.
        $this->navigation()->clearCache($organization->id);

        return $this->loadAll($organization);
    }

    /**
     * Fingerprint of the stored menu of an organization. Hand it back to {@see save()} to refuse a write
     * over changes made in the meantime.
     */
    public function revision(Organization $organization): string
    {
        return $this->revisionOf(MenuItem::withoutGlobalScope('organization')->where('organization_id', $organization->id)->get());
    }

    /**
     * The HTML the storefront would render for a (possibly unsaved) tree: the SAME Blade component as the
     * public header / footer, so the editor preview cannot drift from the site. It carries the storefront's
     * Tailwind classes - show it where that stylesheet is loaded (an iframe `srcdoc` with the app CSS), not
     * bare inside the admin panel. Dropdowns are rendered open (a preview has no hover).
     *
     * @param  array<int, mixed>  $nodes
     */
    public function preview(Organization $organization, MenuLocation|string $location, array $nodes): string
    {
        $location = $this->location($location);
        $tree = $this->navigation()->resolveNodes($this->normalise($nodes), $organization);

        return trim(Blade::render(
            '<x-navigation.tree :items="$items" :variant="$variant" :preview="true" />',
            ['items' => $tree, 'variant' => $location === MenuLocation::FOOTER ? 'footer' : 'bar'],
        ));
    }

    /**
     * @param  array<int, int|string>  $ownIds
     * @return array<string, string>
     */
    private function validateAgainst(Organization $organization, array $drafts, array $ownIds): array
    {
        $errors = [];
        $own = array_flip(array_map('intval', $ownIds));

        foreach (array_keys($drafts) as $key) {
            if (! in_array($key, [MenuLocation::HEADER->value, MenuLocation::FOOTER->value], true)) {
                $errors[(string) $key] = 'Nieznane miejsce menu.';
            }
        }

        $refs = [];

        foreach ([MenuLocation::HEADER->value, MenuLocation::FOOTER->value] as $location) {
            if (! isset($drafts[$location]) || ! is_array($drafts[$location]) || ! array_is_list($drafts[$location])) {
                $errors[$location] = 'Brakuje listy pozycji tego miejsca menu.';

                continue;
            }

            $flat = $this->flatNodes($drafts[$location]);

            if (count($flat) > self::MAX_NODES) {
                $errors[$location] = 'Menu może mieć najwyżej '.self::MAX_NODES.' pozycji w jednym miejscu.';

                continue;
            }

            foreach ($flat as $node) {
                $ref = is_array($node) ? LinkRef::fromMixed($node['url_ref'] ?? null) : null;

                if ($ref !== null && $ref->isKnown()) {
                    $refs[] = $ref;
                }
            }
        }

        $resolver = app(LinkResolver::class);
        $resolver->allowUpTo(self::MAX_REFS);
        $resolver->warm($refs, $organization);
        // Ownership is asked of the database directly, from the pointers of THIS draft: it must not depend on
        // what the resolver happened to memoise (its per-request cap would let a late pointer through).
        $this->foreignKeys = $this->foreignKeysOf($refs, $organization);
        $seen = [];

        foreach ([MenuLocation::HEADER->value, MenuLocation::FOOTER->value] as $location) {
            if (! isset($drafts[$location]) || ! is_array($drafts[$location]) || ! array_is_list($drafts[$location])) {
                continue;
            }

            if (isset($errors[$location])) {
                continue;
            }

            foreach ($drafts[$location] as $index => $node) {
                $this->validateNode($node, "{$location}.{$index}", 1, $own, $seen, $resolver, $organization, $errors);
            }
        }

        return $errors;
    }

    /**
     * Which of these pointers lead to another organization's object (one query per kind and 100 ids; an
     * object that does not exist at all is not "foreign" - it is a deleted target, a warning not an error).
     *
     * @param  array<int, LinkRef>  $refs
     * @return array<string, true>
     */
    private function foreignKeysOf(array $refs, Organization $organization): array
    {
        $idsByType = [];

        foreach ($refs as $ref) {
            if ($ref->type !== LinkRef::CATALOGUE) {
                $idsByType[$ref->type][$ref->key()] = (int) $ref->id;
            }
        }

        $foreign = [];

        foreach ($idsByType as $type => $keyed) {
            $model = match ($type) {
                LinkRef::PAGE => Page::class,
                LinkRef::RENTAL_CATEGORY => RentalCategory::class,
                LinkRef::PRODUCT => Service::class,
                LinkRef::PROMOTION => Promotion::class,
                default => null,
            };

            if ($model === null) {
                continue;
            }

            foreach (array_chunk($keyed, 100, true) as $chunk) {
                $owners = $model::withoutGlobalScope('organization')->whereIn('id', array_values($chunk))->pluck('organization_id', 'id');

                foreach ($chunk as $key => $id) {
                    $owner = $owners->get($id);

                    if ($owner !== null && (int) $owner !== $organization->id) {
                        $foreign[$key] = true;
                    }
                }
            }
        }

        return $foreign;
    }

    /**
     * @param  array<int, int>  $own  flipped ids of the organization's rows
     * @param  array<int, true>  $seen
     * @param  array<string, string>  $errors
     */
    private function validateNode(mixed $node, string $path, int $depth, array $own, array &$seen, LinkResolver $resolver, Organization $organization, array &$errors): void
    {
        if (! is_array($node)) {
            $errors[$path] = 'Nieprawidłowa pozycja menu.';

            return;
        }

        $label = $node['label'] ?? null;

        if (! is_string($label) || trim($label) === '' || mb_strlen(trim($label)) > self::MAX_LABEL) {
            $errors["{$path}.label"] = 'Wpisz nazwę pozycji (najwyżej '.self::MAX_LABEL.' znaków).';
        }

        $kind = $node['kind'] ?? MenuItemKind::LINK->value;

        if (MenuItemKind::tryFrom(is_string($kind) ? $kind : '') === null) {
            $errors["{$path}.kind"] = 'Nieznany rodzaj pozycji.';
        }

        if (($node['id'] ?? null) !== null) {
            $id = $this->id($node['id']);

            if ($id === null || ! isset($own[$id])) {
                $errors["{$path}.id"] = 'Ta pozycja nie należy do Twojego menu.';
            } elseif (isset($seen[$id])) {
                $errors["{$path}.id"] = 'Ta pozycja występuje w menu dwa razy.';
            } else {
                $seen[$id] = true;
            }
        }

        $children = $node['children'] ?? [];

        if ($depth >= MenuItem::MAX_DEPTH) {
            if ($children !== [] && $children !== null) {
                $errors["{$path}.children"] = 'Menu ma najwyżej 2 poziomy: pozycję i jej podmenu.';
            }

            if ($kind === MenuItemKind::HEADING->value) {
                $errors["{$path}.kind"] = 'Nagłówek bez linku może być tylko na pierwszym poziomie.';
            }
        } elseif (! is_array($children) || ($children !== [] && ! array_is_list($children))) {
            $errors["{$path}.children"] = 'Podmenu musi być listą pozycji.';
        } else {
            foreach ($children as $index => $child) {
                $this->validateNode($child, "{$path}.children.{$index}", $depth + 1, $own, $seen, $resolver, $organization, $errors);
            }
        }

        if ($kind === MenuItemKind::HEADING->value) {
            return;
        }

        $this->validateTarget($node, "{$path}.url", $resolver, $organization, $errors);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, string>  $errors
     */
    private function validateTarget(array $node, string $path, LinkResolver $resolver, Organization $organization, array &$errors): void
    {
        $rawRef = $node['url_ref'] ?? null;

        if ($rawRef !== null && $rawRef !== []) {
            $ref = LinkRef::fromMixed($rawRef);

            if ($ref === null) {
                $errors[$path] = 'Wybierz cel z listy.';
            } elseif (! $ref->isKnown()) {
                $errors[$path] = 'Nieznany rodzaj celu — wybierz cel z listy.';
            } elseif (isset($this->foreignKeys[$ref->key()])) {
                // No name of the other tenant's object, no hint that it exists.
                $errors[$path] = 'Wybierz cel z listy.';
            }

            return;
        }

        $url = $node['url'] ?? null;

        if (! is_string($url) || trim($url) === '') {
            $errors[$path] = 'Wybierz cel z listy albo wpisz adres.';
        } elseif (LinkTarget::isTooLong($url)) {
            $errors[$path] = 'Adres jest za długi (najwyżej '.LinkTarget::MAX_LENGTH.' znaków).';
        } elseif (! LinkTarget::isSafe($url)) {
            $errors[$path] = 'To nie jest poprawny adres. Użyj ścieżki (/kontakt), https://…, mailto: albo tel: (bez spacji).';
        }
    }

    /**
     * Inserts or updates one row from a validated node. The location, the parent and the position come
     * from where the node stands in the draft - never from the node.
     *
     * @param  Collection<int, MenuItem>  $existing
     * @param  array<string, mixed>  $node
     */
    private function write(Organization $organization, Collection $existing, MenuLocation $location, ?int $parentId, int $position, array $node, LinkResolver $resolver): MenuItem
    {
        $id = $this->id($node['id'] ?? null);
        $row = $id !== null ? $existing->get($id) : null;
        $row ??= new MenuItem;

        $heading = ($node['kind'] ?? null) === MenuItemKind::HEADING->value;
        $ref = $heading ? null : LinkRef::fromMixed($node['url_ref'] ?? null);
        $typed = is_string($node['url'] ?? null) ? trim($node['url']) : '';

        // The stored `url` follows the pointer (a posted `url` that disagrees with it is not kept).
        $url = match (true) {
            $heading => null,
            // A typed address is kept next to a pointer only when it is itself safe: it is never rendered while the pointer
            // resolves, but it is the fallback for an unknown type and must not hold `javascript:` or 5000 characters.
            $ref !== null => $resolver->cachePath($ref, $organization) ?? ($typed !== '' && LinkTarget::isSafe($typed) ? $typed : null),
            default => $typed,
        };

        $row->fill([
            'location' => $location->value,
            'kind' => $heading ? MenuItemKind::HEADING->value : MenuItemKind::LINK->value,
            'label' => trim((string) $node['label']),
            'url' => $url,
            'url_ref' => $ref?->toArray(),
            'position' => $position,
            'is_active' => (bool) ($node['is_active'] ?? true),
        ]);
        // Not mass-assignable: the tenant and the parent are set here, from the draft's structure.
        $row->forceFill(['organization_id' => $organization->id, 'parent_id' => $parentId])->save();

        return $row;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, string>  $meta  `type:id` => the human line from {@see LinkTargetSearch::metaFor()}
     * @return array<string, mixed>
     */
    private function computed(array $node, Organization $organization, LinkResolver $resolver, bool $visible, array $meta = [], bool $parentInactive = false): array
    {
        $computed = [
            'visible' => $visible,
            'target_type' => 'Własny link',
            'target_label' => '',
            'path' => null,
            'status' => 'ok',
            'warning' => null,
            'meta' => null,
        ];

        if ($node['kind'] === MenuItemKind::HEADING->value) {
            $computed['target_type'] = 'Nagłówek';
            $computed['target_label'] = 'bez linku';
            $computed['warning'] = $visible || ! $node['is_active'] ? null : 'nie ma pod sobą żadnej dostępnej pozycji';
        } else {
            $computed = array_merge($computed, app(LinkTargetSearch::class)->describe($node['url'], $node['url_ref'], $organization));
            $ref = LinkRef::fromMixed($node['url_ref']);

            if ($ref !== null && isset($meta[$ref->key()]) && $computed['status'] !== 'missing') {
                $computed['meta'] = $meta[$ref->key()];
            }
        }

        if (! $node['is_active']) {
            $computed['status'] = 'inactive';
            $computed['warning'] = 'pozycja jest wyłączona';
        } elseif ($parentInactive) {
            // The row itself is fine, but it is not on the site: say why instead of showing a bare warning style.
            $computed['warning'] = 'Podmenu wyłączonej pozycji — nie pokaże się na stronie';
        }

        return $computed;
    }

    /**
     * The human "meta" line of every pointer in a tree, in one lookup per kind of target.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array<string, string>
     */
    private function metaOf(array $nodes, Organization $organization): array
    {
        $refs = [];

        foreach ($nodes as $node) {
            foreach ([$node, ...$node['children']] as $entry) {
                $ref = LinkRef::fromMixed($entry['url_ref']);

                if ($ref !== null && $ref->isKnown()) {
                    $refs[$ref->key()] = $ref;
                }
            }
        }

        return $refs === [] ? [] : app(LinkTargetSearch::class)->metaFor($refs, $organization);
    }

    /**
     * @param  array<int, mixed>  $children
     * @return array<string, mixed>
     */
    private function nodeOf(MenuItem $row, array $children): array
    {
        return [
            'id' => $row->id,
            'key' => 'i'.$row->id,
            'label' => $row->label,
            'kind' => $row->kind->value,
            'url' => $row->url,
            'url_ref' => $row->url_ref,
            'is_active' => $row->is_active,
            'children' => $children,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $tree
     * @return array<int, string>
     */
    private function keysOf(array $tree): array
    {
        $keys = [];

        foreach ($tree as $node) {
            $keys[] = $node['key'];

            foreach ($node['children'] as $child) {
                $keys[] = $child['key'];
            }
        }

        return $keys;
    }

    /**
     * Every node of one raw tree, top level and children, without trusting its shape.
     *
     * @param  array<int, mixed>  $nodes
     * @return array<int, mixed>
     */
    private function flatNodes(array $nodes): array
    {
        $flat = [];

        foreach ($nodes as $node) {
            $flat[] = $node;

            if (is_array($node) && is_array($node['children'] ?? null)) {
                foreach ($node['children'] as $child) {
                    $flat[] = $child;
                }
            }
        }

        return $flat;
    }

    /**
     * @param  Collection<int, MenuItem>  $rows
     */
    private function revisionOf(Collection $rows): string
    {
        return md5($rows->sortBy('id')->map(fn (MenuItem $row): string => implode('|', [
            $row->id,
            $row->location->value,
            $row->parent_id ?? '',
            $row->kind->value,
            $row->label,
            $row->url ?? '',
            json_encode($row->url_ref),
            $row->position,
            (int) $row->is_active,
        ]))->implode("\n"));
    }

    private function location(MenuLocation|string $location): MenuLocation
    {
        $location = $location instanceof MenuLocation ? $location : MenuLocation::tryFrom($location);

        if ($location === null || $location === MenuLocation::BOTH) {
            throw new InvalidArgumentException('A menu tree belongs to the header or the footer.');
        }

        return $location;
    }

    private function id(mixed $id): ?int
    {
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }

        return is_string($id) && preg_match('/\A[1-9][0-9]{0,17}\z/', $id) === 1 ? (int) $id : null;
    }

    private function navigation(): NavigationService
    {
        return app(NavigationService::class);
    }
}
