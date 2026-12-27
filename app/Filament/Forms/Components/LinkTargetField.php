<?php

declare(strict_types=1);

namespace App\Filament\Forms\Components;

use App\Support\Cms\LinkFields;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkResolver;
use App\Support\Cms\LinkStatus;
use App\Support\Cms\LinkTarget;
use App\Support\Cms\LinkTargetSearch;
use App\Support\TenantFeature;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Support\Components\Attributes\Exposed;
use Livewire\Attributes\Renderless;

/**
 * The visible half of the link field (offer phase 2, step 2.7): ONE control that asks "Dokąd prowadzi ...?".
 *
 * Its state is the pointer (`<name>_ref`, the string `type:id`); the address (`<name>`) is a sibling `Hidden`
 * field that {@see LinkPicker} puts next to it, so the stored shape - `url` + `url_ref` - is unchanged and
 * every validation error still lands on `...url` / `...url_ref`.
 *
 * Search (grouped suggestions), picking a target and "use my own address" are three exposed methods the
 * Alpine component (`resources/js/link-target.js`) calls; the card that describes the current choice
 * ("Kategoria: Nagrzewnice olejowe - adres: /wypozyczalnia/...") is rendered here, from the same
 * `LinkTargetSearch::describe()` the menu editor uses.
 */
final class LinkTargetField extends Field
{
    protected string $view = 'filament.forms.components.link-target';

    protected string $addressName = 'url';

    protected string|Closure|null $consequence = null;

    protected string|Closure|null $addressHelper = null;

    /** Short chip text per kind of target (aria-hidden: the kind is always written out next to it). */
    private const CHIPS = [
        LinkRef::PAGE => 'STR',
        LinkRef::CATALOGUE => 'KTG',
        LinkRef::RENTAL_CATEGORY => 'KAT',
        LinkRef::PRODUCT => 'PRD',
        LinkRef::PROMOTION => 'PRO',
    ];

    /**
     * The three-letter chip of a kind of target ("KAT", "PRO", ...); decoration only, never the only cue.
     */
    public static function chipFor(string $type): string
    {
        return self::CHIPS[$type] ?? 'CEL';
    }

    public function addressName(string $name): static
    {
        $this->addressName = $name;

        return $this;
    }

    /**
     * What happens when the target is unavailable ("przycisk jest teraz ukryty na stronie").
     */
    public function consequence(string|Closure|null $consequence): static
    {
        $this->consequence = $consequence;

        return $this;
    }

    /**
     * The sentence under the control while no site target is picked (what an own address may look like).
     */
    public function addressHelper(string|Closure|null $helper): static
    {
        $this->addressHelper = $helper;

        return $this;
    }

    public function getConsequence(): string
    {
        return (string) ($this->evaluate($this->consequence) ?? 'przycisk jest teraz ukryty na stronie');
    }

    public function getAddressHelper(): ?string
    {
        return $this->evaluate($this->addressHelper);
    }

    /**
     * State path of the sibling address field: the pointer's path with its last segment swapped.
     */
    public function urlStatePath(): string
    {
        $refKey = LinkFields::refKey($this->addressName);
        $path = $this->getStatePath();

        return str_ends_with($path, $refKey) ? substr($path, 0, -strlen($refKey)).$this->addressName : $this->addressName;
    }

    /**
     * What the field holds right now, for the card; null while nothing is chosen (the search box shows).
     *
     * @return array{chip: string, type_label: string, name: string, meta: string|null, path: string|null, status: string, warning: string|null, openable: bool}|null
     */
    public function summary(): ?array
    {
        $organization = TenantFeature::currentTenant();
        $livewire = $this->getLivewire();
        $ref = LinkRef::fromKey($this->getState());
        $url = data_get($livewire, $this->urlStatePath());
        $url = is_string($url) ? $url : null;

        if ($organization === null || ($ref === null && trim((string) $url) === '')) {
            return null;
        }

        LinkPicker::warm($livewire);

        $described = app(LinkTargetSearch::class)->describe($url, $ref?->toArray(), $organization);
        $path = $described['path'];

        return [
            'chip' => $ref !== null && $ref->isKnown() ? self::chipFor($ref->type) : 'URL',
            'type_label' => $described['target_type'],
            'name' => $described['target_label'],
            // "5 produktów", "80 zł / doba": loaded in one go for the whole form (LinkPicker::warm()).
            'meta' => $ref !== null && $ref->isKnown() && $described['status'] !== 'missing' ? LinkPicker::metaFor($ref, $organization) : null,
            'path' => $path,
            'status' => $described['status'],
            'warning' => $described['warning'],
            'openable' => $described['status'] === 'ok' && $path !== null && ! str_starts_with($path, '#'),
        ];
    }

    /**
     * Grouped suggestions for the text typed so far (empty text = the default list).
     *
     * @return array<int, array{label: string, items: array<int, array<string, mixed>>}>
     */
    #[Exposed]
    #[Renderless]
    public function getLinkResults(string $search = ''): array
    {
        $organization = TenantFeature::currentTenant();

        if ($organization === null) {
            return [];
        }

        $groups = [];

        foreach (app(LinkTargetSearch::class)->results($search, $organization) as $label => $items) {
            $groups[] = ['label' => $label, 'items' => array_map(
                fn (array $item): array => $item + ['chip' => self::chipFor($item['type'])],
                $items,
            )];
        }

        return $groups;
    }

    /**
     * The owner picked a suggestion: store the pointer and its current path (the same pair the server
     * recomputes on save). A target that does not exist for this tenant is refused, never named.
     *
     * @return array{ok: bool, message: string|null}
     */
    #[Exposed]
    public function pick(string $key): array
    {
        $organization = TenantFeature::currentTenant();
        $ref = LinkRef::fromKey($key);

        if ($organization === null || $ref === null || ! $ref->isKnown()) {
            return ['ok' => false, 'message' => 'Nie udało się wybrać tego celu. Wybierz go jeszcze raz z listy.'];
        }

        $resolver = app(LinkResolver::class);

        if ($resolver->resolve($ref, $organization)->status === LinkStatus::Missing) {
            return ['ok' => false, 'message' => 'Tego celu już nie ma. Wybierz inny z listy.'];
        }

        $this->write($this->getStatePath(), $ref->key());
        $this->write($this->urlStatePath(), $resolver->cachePath($ref, $organization) ?? '');

        return ['ok' => true, 'message' => null];
    }

    /**
     * "Użyj własnego adresu": a page outside the site, a phone, an e-mail, an anchor. The pointer is dropped.
     *
     * @return array{ok: bool, message: string|null}
     */
    #[Exposed]
    public function useOwnAddress(string $address): array
    {
        $address = self::normaliseAddress($address);

        if ($address === '') {
            return ['ok' => false, 'message' => 'Wpisz adres.'];
        }

        if (LinkTarget::isTooLong($address)) {
            return ['ok' => false, 'message' => 'Adres jest za długi.'];
        }

        if (! LinkTarget::isSafe($address)) {
            return ['ok' => false, 'message' => 'To nie jest poprawny adres. Użyj https://…, ścieżki (/kontakt), mailto: albo tel: (bez spacji).'];
        }

        $this->write($this->getStatePath(), null);
        $this->write($this->urlStatePath(), $address);

        return ['ok' => true, 'message' => null];
    }

    /**
     * Turns what a person types into the address form the site understands: an e-mail gets `mailto:`, a
     * phone number `tel:`, a bare domain `https://`. Anything else is left exactly as typed.
     */
    public static function normaliseAddress(string $typed): string
    {
        $typed = trim($typed);

        if ($typed === '' || preg_match('/\s/', $typed) === 1 && preg_match('/\A\+?[\d\s().\-]{7,}\z/', $typed) !== 1) {
            return $typed;
        }

        return match (true) {
            preg_match('/\A[^\s@\/:]+@[^\s@\/:]+\.[^\s@\/:]+\z/', $typed) === 1 => 'mailto:'.$typed,
            preg_match('/\A\+?[\d\s().\-]{7,}\z/', $typed) === 1 => 'tel:'.preg_replace('/[^\d+]/', '', $typed),
            preg_match('/\A(www\.)?[a-z0-9][a-z0-9-]*(\.[a-z0-9-]+)+(\/\S*)?\z/i', $typed) === 1 => 'https://'.$typed,
            default => $typed,
        };
    }

    private function write(string $statePath, mixed $value): void
    {
        $livewire = $this->getLivewire();

        data_set($livewire, $statePath, $value);
    }
}
