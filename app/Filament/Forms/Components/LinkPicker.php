<?php

declare(strict_types=1);

namespace App\Filament\Forms\Components;

use App\Filament\Forms\StateCasts\LinkRefStateCast;
use App\Models\Organization;
use App\Rules\LinkRefBelongsToTenant;
use App\Rules\SafeLinkTarget;
use App\Support\Cms\LinkFields;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkResolver;
use App\Support\Cms\LinkTargetSearch;
use App\Support\TenantFeature;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use WeakMap;

/**
 * The link field of the CMS blocks and of the menu editor: ONE control that asks "Dokąd prowadzi ...?"
 * (offer phase 2, step 2.7). The owner searches by name ("nagrz") and picks a page / catalogue / category /
 * product / promotion - the field then says where the link goes ("Kategoria: Nagrzewnice olejowe"), the
 * address only as a small note - or chooses "Użyj własnego adresu" for an outside page, a phone or an e-mail.
 *
 * It is still two real fields that sit as SIBLINGS in the parent's state (the Group has no state path), so
 * the stored shape is exactly what it was:
 *   - `<name>_ref`  {@see LinkTargetField}, the visible control (value `type:id`, stored as `{type, id}`);
 *   - `<name>`      a `Hidden` field with the address. Picking a target writes its current path here (the
 *                   cache the renderers fall back on); "own address" writes what was typed.
 *
 * Shape on purpose: an old block has only `<name>` and opens exactly as before; `<name>_ref` is not
 * written into the JSON while it is empty (no diff on an untouched block). The server recomputes the
 * address from the pointer on save, so a tampered Livewire payload cannot store a mismatch.
 * Validation lives on the real fields: `SafeLinkTarget` on the address (errors keep the `...url` path; the
 * control prints them), `LinkRefBelongsToTenant` on the pointer.
 */
final class LinkPicker
{
    /**
     * @param  string|null  $helperText  the sentence under the search box (what an own address may look like)
     * @param  string|null  $consequence  what an unavailable target does here ("przycisk jest teraz ukryty na stronie")
     * @param  Closure|null  $belowContent  extra content under the control (Filament's `belowContent`), e.g. an editor hint
     */
    public static function make(string $name, string $label, bool $required = false, ?string $helperText = null, bool $live = false, ?string $consequence = null, ?Closure $belowContent = null): Group
    {
        $refKey = LinkFields::refKey($name);

        $pointer = LinkTargetField::make($refKey)
            ->label($label)
            ->addressName($name)
            ->addressHelper($helperText)
            ->consequence($consequence)
            ->markAsRequired($required)
            ->stateCast(new LinkRefStateCast)
            ->dehydrated(fn (mixed $state): bool => LinkRef::fromKey($state) !== null)
            ->dehydrateStateUsing(fn (mixed $state): ?array => LinkRef::fromKey($state)?->toArray())
            ->rule(function (mixed $livewire): LinkRefBelongsToTenant {
                self::warm($livewire);

                return new LinkRefBelongsToTenant;
            })
            ->live()
            ->afterStateUpdated(function (mixed $state, Set $set) use ($name): void {
                $ref = LinkRef::fromKey($state);
                $organization = self::tenant();

                // Cleared: keep whatever address is there. Picked: write the target's current path.
                if ($ref === null || $organization === null) {
                    return;
                }

                $path = app(LinkResolver::class)->cachePath($ref, $organization);

                if ($path !== null) {
                    $set($name, $path);
                }
            });

        if ($belowContent !== null) {
            $pointer->belowContent($belowContent);
        }

        $address = Hidden::make($name)
            ->validationAttribute(mb_strtolower($label))
            ->rule(new SafeLinkTarget)
            ->required($required)
            ->live(condition: $live)
            ->dehydrateStateUsing(function (mixed $state, Get $get, mixed $livewire) use ($refKey): mixed {
                self::warm($livewire);

                return self::addressToStore($state, $get($refKey));
            });

        return Group::make([$pointer, $address]);
    }

    /**
     * Loads every pointer of the form in one go (one query per pointer type), so the pickers, their hints,
     * the validation rule and the save do not each resolve their own - a page with a dozen links would
     * otherwise cost a dozen times the queries on open and several times that on save. Reads the form
     * state (`content` blocks, or a top-level `url_ref` of a plain resource); the resolver memoises, so
     * calling this from every closure costs one array walk after the first.
     */
    public static function warm(mixed $livewire): void
    {
        $organization = self::tenant();
        $data = is_object($livewire) && isset($livewire->data) && is_array($livewire->data) ? $livewire->data : [];

        if ($organization === null || $data === []) {
            return;
        }

        $refs = is_array($data['content'] ?? null) ? LinkFields::refs($data['content']) : [];

        $own = $data['url_ref'] ?? null;
        $ref = LinkRef::fromMixed($own) ?? LinkRef::fromKey($own);

        if ($ref !== null) {
            $refs[] = $ref;
        }

        $known = array_filter($refs, fn (LinkRef $r): bool => $r->isKnown());

        app(LinkResolver::class)->warm($known, $organization);
        self::loadMeta($known, $organization);
    }

    /**
     * The human line under a target's name ("5 produktów", "80 zł / doba") for the card of the link field.
     * Loaded for the whole form in {@see warm()} (one lookup per kind of target); a field outside a Builder
     * form (a dialog) falls back to a single lookup. Kept per request, like the resolver it sits next to.
     */
    public static function metaFor(LinkRef $ref, Organization $organization): ?string
    {
        self::loadMeta([$ref], $organization);

        return self::metaStore()[$organization->id.':'.$ref->key()] ?? null;
    }

    /**
     * @param  iterable<LinkRef>  $refs
     */
    private static function loadMeta(iterable $refs, Organization $organization): void
    {
        $store = self::metaStore();
        $missing = [];

        foreach ($refs as $ref) {
            if (! array_key_exists($organization->id.':'.$ref->key(), $store)) {
                $missing[$ref->key()] = $ref;
            }
        }

        if ($missing === []) {
            return;
        }

        $found = app(LinkTargetSearch::class)->metaFor($missing, $organization);

        foreach ($missing as $key => $ref) {
            $store[$organization->id.':'.$key] = $found[$key] ?? null;
        }

        self::metaMap()[app(LinkResolver::class)] = $store;
    }

    /**
     * @return array<string, string|null>
     */
    private static function metaStore(): array
    {
        return self::metaMap()[app(LinkResolver::class)] ?? [];
    }

    /**
     * Keyed by the (request-scoped) resolver instance: when the resolver is dropped, so is what was loaded.
     *
     * @return WeakMap<LinkResolver, array<string, string|null>>
     */
    private static function metaMap(): WeakMap
    {
        static $map = null;

        return $map ??= new WeakMap;
    }

    /**
     * The address to store: the pointer's current path whenever a pointer is set (the server decides,
     * not the payload), otherwise exactly what was typed.
     */
    private static function addressToStore(mixed $typed, mixed $pointerKey): mixed
    {
        $ref = LinkRef::fromKey($pointerKey);
        $organization = self::tenant();

        if ($ref === null || ! $ref->isKnown() || $organization === null) {
            return $typed;
        }

        return app(LinkResolver::class)->cachePath($ref, $organization) ?? $typed;
    }

    private static function tenant(): ?Organization
    {
        return TenantFeature::currentTenant();
    }
}
