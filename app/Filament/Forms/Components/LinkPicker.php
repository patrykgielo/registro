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
use App\Support\Cms\LinkStatus;
use App\Support\Cms\LinkTargetSearch;
use App\Support\TenantFeature;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * The link field of the CMS blocks and of menu items: one place where the owner types a name
 * ("Wyp...") and picks a page / catalogue / category / product / promotion, or writes an address.
 *
 * It is two real fields that sit as SIBLINGS in the parent's state (the Group has no state path):
 *   - `<name>_ref`  a Select (value `type:id`, stored as `{type, id}` JSON) - the pointer;
 *   - `<name>`      a text input - the address. Picking a target writes its current path here (the cache
 *                   the renderers fall back on); typing an address by hand is just typing here. While a
 *                   pointer is set the input is read-only, with an action to drop the pointer.
 *
 * Shape on purpose: an old block has only `<name>` and opens exactly as before; `<name>_ref` is not
 * written into the JSON while it is empty (no diff on an untouched block). The server recomputes the
 * address from the pointer on save, so a tampered Livewire payload cannot store a mismatch.
 * Validation lives on the real fields: `SafeLinkTarget` on the address, `LinkRefBelongsToTenant` on
 * the pointer (Filament validates fields that are not dehydrated too - checked in vendor, see the
 * phase 2 spec).
 */
final class LinkPicker
{
    public const DEFAULT_HELPER = 'Albo wpisz własny adres: https://…, ścieżkę (/kontakt), #kotwica, mailto: lub tel: (bez spacji).';

    public static function make(string $name, string $label, bool $required = false, ?string $helperText = null, bool $live = false): Group
    {
        $refKey = LinkFields::refKey($name);

        $pointer = Select::make($refKey)
            ->label('Znajdź w serwisie')
            ->placeholder('Wpisz nazwę strony, kategorii, produktu lub promocji…')
            ->searchPrompt('Zacznij pisać nazwę, aby zawęzić listę')
            ->searchingMessage('Szukam…')
            ->noSearchResultsMessage('Nic nie znaleziono. Spróbuj innej nazwy albo wpisz własny adres poniżej.')
            ->searchable()
            ->preload()
            ->options(fn (): array => self::search(''))
            ->getSearchResultsUsing(fn (string $search): array => self::search($search))
            ->getOptionLabelUsing(function (mixed $value, mixed $livewire): string {
                self::warm($livewire);

                return self::optionLabel($value);
            })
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
            })
            ->helperText(function (Get $get, mixed $livewire) use ($refKey): Htmlable|string|null {
                self::warm($livewire);

                return self::pointerHint($get($refKey));
            });

        $address = TextInput::make($name)
            ->label($label)
            ->type('text')
            ->inputMode('url')
            ->rule(new SafeLinkTarget)
            ->maxLength(2048)
            ->required($required)
            ->live(onBlur: true, condition: $live)
            ->placeholder('/wypozyczalnia lub https://…')
            ->readOnly(fn (Get $get): bool => filled($get($refKey)))
            ->prefixIcon(fn (Get $get): ?Heroicon => filled($get($refKey)) ? Heroicon::Link : null)
            ->helperText(fn (Get $get): string => filled($get($refKey))
                ? 'Uzupełnione automatycznie z wyboru powyżej — zmieni się razem z tą pozycją. Potrzebujesz innego adresu? Kliknij „Wpisz własny adres”.'
                : ($helperText ?? self::DEFAULT_HELPER))
            ->dehydrateStateUsing(function (mixed $state, Get $get, mixed $livewire) use ($refKey): mixed {
                self::warm($livewire);

                return self::addressToStore($state, $get($refKey));
            })
            ->afterLabel([
                Action::make($name.'UseOwnAddress')
                    ->label('Wpisz własny adres')
                    ->icon('heroicon-m-pencil-square')
                    ->link()
                    ->visible(fn (Get $get): bool => filled($get($refKey)))
                    ->action(fn (Set $set) => $set($refKey, null)),
            ]);

        return Group::make([$pointer, $address]);
    }

    /**
     * Loads every pointer of the form in one go (one query per pointer type), so the pickers, their hints,
     * the validation rule and the save do not each resolve their own - a page with a dozen links would
     * otherwise cost a dozen times the queries on open and several times that on save. Reads the form
     * state (`content` blocks, or a top-level `url_ref` of a plain resource); the resolver memoises, so
     * calling this from every closure costs one array walk after the first.
     */
    private static function warm(mixed $livewire): void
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

        app(LinkResolver::class)->warm(array_filter($refs, fn (LinkRef $r): bool => $r->isKnown()), $organization);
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

    /**
     * @return array<string, array<string, string>>
     */
    private static function search(string $term): array
    {
        $organization = self::tenant();

        return $organization === null ? [] : app(LinkTargetSearch::class)->search($term, $organization);
    }

    private static function optionLabel(mixed $value): string
    {
        $ref = LinkRef::fromKey($value);
        $organization = self::tenant();

        if ($ref === null || $organization === null) {
            return 'Cel niedostępny';
        }

        return app(LinkTargetSearch::class)->label($ref, $organization);
    }

    /**
     * What the owner is told under the pointer field. A pointer whose target is not reachable gets the
     * reason in red: the public site renders NO element for it (the same classification as the render).
     */
    private static function pointerHint(mixed $state): Htmlable|string|null
    {
        $ref = LinkRef::fromKey($state);

        if ($ref === null) {
            return 'Wybierz z listy — adres uzupełni się sam i nie zepsuje się po zmianie domeny.';
        }

        if (! $ref->isKnown()) {
            return 'Nieznany rodzaj celu — strona użyje zapisanego adresu.';
        }

        $organization = self::tenant();
        $resolution = $organization === null ? null : app(LinkResolver::class)->resolve($ref, $organization);

        if ($resolution === null || $resolution->status === LinkStatus::Ok) {
            return 'Link jest powiązany z tym elementem i zmieni się razem z jego adresem.';
        }

        $reason = $resolution->reason ?? 'cel jest niedostępny';

        // Filament's own coloured text: follows the panel's light and dark mode, and the icon plus the
        // sentence carry the meaning, not the colour alone.
        return new HtmlString(
            Text::make('Ten link nie wyświetla się teraz na stronie: '.$reason.'.')
                ->color('danger')
                ->icon(Heroicon::ExclamationTriangle)
                ->toEmbeddedHtml()
        );
    }

    private static function tenant(): ?Organization
    {
        return TenantFeature::currentTenant();
    }
}
