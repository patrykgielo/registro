<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\MenuItemKind;
use App\Enums\MenuLocation;
use App\Filament\Forms\Components\LinkPicker;
use App\Models\Organization;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkResolver;
use App\Support\Cms\LinkStatus;
use App\Support\Cms\LinkTargetSearch;
use App\Support\Cms\MenuTree;
use App\Support\Settings\SettingsManager;
use App\Support\TenantFeature;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Vite;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;
use UnitEnum;

/**
 * "Menu strony" (Treść -> Menu): the editor of the header and footer menu as a tree (offer phase 2, 2.6).
 *
 * The draft lives in this Livewire component (`MenuTree::loadAll()`), every button changes it in memory
 * and re-describes it, and "Zapisz menu" writes both trees in one transaction (`MenuTree::save()` with the
 * revision taken at load time, so a menu changed meanwhile is refused instead of silently overwritten).
 * Drag and drop and the arrow buttons end in the same few methods, so the keyboard path does exactly what
 * the mouse path does (WCAG 2.2 SC 2.5.7). All structure rules - two levels, headings only on the first
 * level, ownership of every pointer - live in MenuTree; the Livewire payload is never trusted.
 *
 * Replaces the flat MenuItemResource list.
 */
class MenuEditor extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBars3;

    protected static string|UnitEnum|null $navigationGroup = 'content';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Menu';

    protected static ?string $title = 'Menu strony';

    protected static ?string $slug = 'menu';

    protected string $view = 'filament.pages.menu-editor';

    /** Number of suggestions per group while nothing is typed. */
    private const DEFAULT_SUGGESTIONS = 5;

    /**
     * The draft: `['header' => list<node>, 'footer' => list<node>]` (see MenuTree for the node shape).
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    // Locked: every button is a server action; a browser that could write the draft could send a node without its
    // computed keys (the row view reads them) or an uncapped tree for `describe()`. MenuTree still validates on save.
    #[Locked]
    public array $draft = ['header' => [], 'footer' => []];

    /** Fingerprint of the stored menu when it was loaded; handed back to MenuTree::save(). */
    #[Locked]
    public string $revision = '';

    /** Fingerprint of the loaded draft, to tell whether anything changed. */
    #[Locked]
    public string $baseline = '';

    #[Locked]
    public bool $dirty = false;

    /** The menu was changed by somebody else since it was opened. */
    #[Locked]
    public bool $stale = false;

    #[Locked]
    public string $tab = 'header';

    public string $search = '';

    /** `page` = the suggestions are limited to pages ("+ Strona…"). */
    #[Locked]
    public ?string $scope = null;

    /** Bumped on every structural change: the tree is rebuilt, so the drag and drop lists start clean. */
    #[Locked]
    public int $treeVersion = 0;

    /** Read out by screen readers after a button moved something (a polite live region). */
    #[Locked]
    public string $announcement = '';

    /**
     * Validation messages of the last failed save, `header.2.label => message`.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $nodeErrors = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->hasAnyRole(['admin', 'super-admin']) ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        $tenant = TenantFeature::currentTenant();

        return $tenant === null || $tenant->hasModule('website');
    }

    public function getHeading(): string
    {
        return 'Menu strony';
    }

    public function getSubheading(): ?string
    {
        return 'Ułóż, co klienci zobaczą w nagłówku i w stopce. Przeciągnij pozycję albo użyj strzałek; wcięcie robi z pozycji podmenu.';
    }

    public function mount(): void
    {
        $this->reload();
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('discard')
                ->label('Odrzuć')
                ->color('gray')
                ->visible(fn (): bool => $this->dirty)
                ->requiresConfirmation()
                ->modalHeading('Odrzucić niezapisane zmiany?')
                ->modalDescription('Menu wróci do ostatnio zapisanego układu.')
                ->modalSubmitActionLabel('Odrzuć zmiany')
                ->action(fn () => $this->discard()),

            Action::make('saveMenu')
                ->label('Zapisz menu')
                ->icon(Heroicon::OutlinedCheck)
                ->disabled(fn (): bool => ! $this->dirty)
                ->action(fn () => $this->save()),
        ];
    }

    // ---------------------------------------------------------------- load / save

    /**
     * (Re)loads both trees and the revision from the database; this is also "Odrzuć" and the answer to a
     * menu that changed meanwhile.
     */
    public function reload(): void
    {
        $organization = $this->organization();

        if ($organization === null) {
            $this->draft = ['header' => [], 'footer' => []];
            $this->revision = '';
        } else {
            $this->draft = $this->tree()->loadAll($organization);
            $this->revision = $this->tree()->revision($organization);
        }

        $this->baseline = $this->fingerprint();
        $this->dirty = false;
        $this->stale = false;
        $this->nodeErrors = [];
        $this->treeVersion++;
    }

    public function discard(): void
    {
        $this->reload();
        $this->announcement = 'Odrzucono niezapisane zmiany.';

        Notification::make()->title('Odrzucono zmiany')->body('Menu wróciło do ostatnio zapisanego układu.')->send();
    }

    public function save(): void
    {
        $organization = $this->organization();

        if ($organization === null) {
            return;
        }

        try {
            $stored = $this->tree()->save($organization, $this->draft, $this->revision);
        } catch (ValidationException $exception) {
            $this->failSave($exception);

            return;
        }

        $this->draft = $stored;
        $this->revision = $this->tree()->revision($organization);
        $this->baseline = $this->fingerprint();
        $this->dirty = false;
        $this->stale = false;
        $this->nodeErrors = [];
        $this->treeVersion++;
        $this->announcement = 'Menu zapisane.';

        Notification::make()->title('Menu zapisane')->body('Zmiany są już widoczne na stronie.')->success()->send();
    }

    private function failSave(ValidationException $exception): void
    {
        $errors = collect($exception->errors())->map(fn (array $messages): string => (string) ($messages[0] ?? ''))->all();

        if (isset($errors['revision'])) {
            $this->stale = true;
            $this->announcement = 'Nie zapisano: menu zostało zmienione w międzyczasie.';

            Notification::make()
                ->title('Nie zapisano — menu zostało zmienione')
                ->body('Ktoś zapisał menu albo zmieniono ustawienie „Pokaż w menu” przy stronie, odkąd je otworzyłeś. Wczytaj aktualne menu i ponów zmiany.')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $this->nodeErrors = $errors;
        $firstLocation = (string) strtok((string) array_key_first($errors), '.');

        if (in_array($firstLocation, ['header', 'footer'], true)) {
            $this->tab = $firstLocation;
        }

        $this->treeVersion++;
        $this->announcement = 'Nie zapisano. Popraw zaznaczone pozycje: '.count($errors).'.';

        Notification::make()
            ->title('Menu nie zostało zapisane')
            ->body('Popraw zaznaczone pozycje ('.count($errors).') i zapisz jeszcze raz.')
            ->danger()
            ->send();
    }

    // ---------------------------------------------------------------- tabs, search

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['header', 'footer'], true)) {
            $this->tab = $tab;
        }
    }

    /** "+ Strona…": the suggestions show pages only, and the search box takes focus. */
    public function showPages(): void
    {
        $this->scope = 'page';
        $this->search = '';
        $this->dispatch('menu-editor-focus-search');
    }

    public function resetScope(): void
    {
        $this->scope = null;
    }

    /**
     * What the "Dodaj do menu" panel offers for the text typed so far.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function suggestions(): array
    {
        $organization = $this->organization();

        if ($organization === null) {
            return [];
        }

        $groups = app(LinkTargetSearch::class)->results(trim($this->search), $organization);

        if ($this->scope === 'page') {
            $groups = array_intersect_key($groups, [LinkTargetSearch::GROUP_PAGES => true]);
        }

        if (trim($this->search) === '') {
            $groups = array_map(fn (array $items): array => array_slice($items, 0, self::DEFAULT_SUGGESTIONS), $groups);
        }

        return $groups;
    }

    // ---------------------------------------------------------------- moving things

    public function moveUp(string $key): void
    {
        $this->shift($key, -1);
    }

    public function moveDown(string $key): void
    {
        $this->shift($key, 1);
    }

    /**
     * One step among the siblings (the same parent).
     */
    private function shift(string $key, int $step): void
    {
        $found = $this->locate($key);

        if ($found === null) {
            return;
        }

        [$location, $index, $childIndex] = $found;
        $label = $this->nodeAt($location, $index, $childIndex)['label'];
        $siblings = $childIndex === null ? $this->draft[$location] : $this->draft[$location][$index]['children'];
        $from = $childIndex ?? $index;
        $to = $from + $step;

        if (! isset($siblings[$to])) {
            $this->announcement = '„'.$label.'” jest już '.($step < 0 ? 'na samej górze' : 'na samym dole').'.';

            return;
        }

        [$siblings[$from], $siblings[$to]] = [$siblings[$to], $siblings[$from]];

        if ($childIndex === null) {
            $this->draft[$location] = $siblings;
        } else {
            $this->draft[$location][$index]['children'] = $siblings;
        }

        $this->changed('Przesunięto „'.$label.'” '.($step < 0 ? 'w górę' : 'w dół').'. Pozycja '.($to + 1).' z '.count($siblings).'.', $key, $step < 0 ? 'up' : 'down');
    }

    /**
     * "Zrób podmenu poprzedniej pozycji": the entry becomes the last child of the entry above it.
     */
    public function indent(string $key): void
    {
        $found = $this->locate($key);

        if ($found === null || $found[2] !== null) {
            return;
        }

        [$location, $index] = $found;
        $node = $this->draft[$location][$index];

        if ($index === 0) {
            $this->announcement = 'Pierwsza pozycja nie ma poprzedniej, więc nie może wejść do podmenu.';

            return;
        }

        if ($node['kind'] === MenuItemKind::HEADING->value) {
            $this->announcement = 'Nagłówek zostaje na pierwszym poziomie.';

            return;
        }

        if ($node['children'] !== []) {
            $this->announcement = '„'.$node['label'].'” ma własne podmenu — menu ma najwyżej 2 poziomy.';

            return;
        }

        array_splice($this->draft[$location], $index, 1);
        $this->draft[$location][$index - 1]['children'][] = $node;

        $this->changed('„'.$node['label'].'” jest teraz w podmenu pozycji „'.$this->draft[$location][$index - 1]['label'].'”.', $key, 'nest');
    }

    /**
     * "Wyciągnij z podmenu": the entry goes to the first level, right after its former parent.
     */
    public function outdent(string $key): void
    {
        $found = $this->locate($key);

        if ($found === null || $found[2] === null) {
            return;
        }

        [$location, $index, $childIndex] = $found;
        $node = $this->draft[$location][$index]['children'][$childIndex];

        array_splice($this->draft[$location][$index]['children'], $childIndex, 1);
        array_splice($this->draft[$location], $index + 1, 0, [$node]);

        $this->changed('„'.$node['label'].'” jest teraz na pierwszym poziomie menu.', $key, 'nest');
    }

    /**
     * Drag and drop: the browser reports the order it ended up with - `[{key, children: [key, ...]}, ...]` for
     * one tree - and the draft is rebuilt from it. Every key must be a node of that tree, exactly once, and
     * the two-level rules still hold (a node with a submenu, or a heading, cannot become a child).
     *
     * @param  array<int, mixed>  $structure
     */
    public function applyStructure(string $location, array $structure): void
    {
        if (! in_array($location, ['header', 'footer'], true)) {
            return;
        }

        $byKey = [];

        foreach ($this->draft[$location] as $node) {
            $byKey[$node['key']] = $node;

            foreach ($node['children'] as $child) {
                $byKey[$child['key']] = $child;
            }
        }

        $seen = [];
        $rebuilt = [];
        $problem = null;

        foreach ($structure as $entry) {
            $key = is_array($entry) ? ($entry['key'] ?? null) : null;

            if (! is_string($key) || ! isset($byKey[$key]) || isset($seen[$key])) {
                $problem = 'Nie udało się przenieść pozycji. Spróbuj jeszcze raz.';

                break;
            }

            $seen[$key] = true;
            $node = $byKey[$key];
            $children = [];

            foreach (is_array($entry['children'] ?? null) ? $entry['children'] : [] as $childKey) {
                $child = is_string($childKey) ? ($byKey[$childKey] ?? null) : null;

                if ($child === null || isset($seen[$childKey])) {
                    $problem = 'Nie udało się przenieść pozycji. Spróbuj jeszcze raz.';

                    break 2;
                }

                if ($child['kind'] === MenuItemKind::HEADING->value || $child['children'] !== []) {
                    $problem = '„'.$child['label'].'” nie może trafić do podmenu: nagłówek i pozycja z własnym podmenu zostają na pierwszym poziomie.';

                    break 2;
                }

                $seen[$childKey] = true;
                $children[] = $child;
            }

            $node['children'] = $children;
            $rebuilt[] = $node;
        }

        if ($problem === null && count($seen) !== count($byKey)) {
            $problem = 'Nie udało się przenieść pozycji. Spróbuj jeszcze raz.';
        }

        if ($problem !== null) {
            // The browser's DOM is ahead of the draft: rebuild it from the draft.
            $this->treeVersion++;
            $this->announcement = $problem;

            Notification::make()->title('Nie przeniesiono pozycji')->body($problem)->warning()->send();

            return;
        }

        $this->draft[$location] = $rebuilt;
        $this->changed('Zmieniono kolejność pozycji menu.');
    }

    // ---------------------------------------------------------------- adding

    /** "Dodaj" next to a suggestion: a new top-level entry at the end of the open tree. */
    public function addTarget(string $key): void
    {
        $organization = $this->organization();
        $ref = LinkRef::fromKey($key);

        if ($organization === null || $ref === null || ! $ref->isKnown()
            || app(LinkResolver::class)->resolve($ref, $organization)->status === LinkStatus::Missing) {
            Notification::make()->title('Nie znaleziono tego celu')->body('Wyszukaj go jeszcze raz.')->warning()->send();

            return;
        }

        $this->append($this->tree()->newNode($organization, MenuItemKind::LINK, $ref));
    }

    /**
     * "+ Katalog wypożyczalni" / "+ Wszystkie produkty".
     */
    public function addShortcut(string $which): void
    {
        $organization = $this->organization();

        if ($organization === null || ! in_array($which, LinkRef::CATALOGUES, true)) {
            return;
        }

        // The same rule as the suggestions: a catalogue this business has no use for is not offered.
        if (($which === LinkRef::CATALOGUE_RENTALS && ! $organization->supportsRentals())
            || ($which === LinkRef::CATALOGUE_SERVICES && ! $organization->supportsAppointments())) {
            return;
        }

        $this->addTarget(LinkRef::catalogue($which)->key());
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function append(array $node): void
    {
        $this->draft[$this->tab][] = $node;

        $this->changed('Dodano „'.$node['label'].'” na końcu menu.', $node['key'], 'edit');
    }

    public function addCustomAction(): Action
    {
        return Action::make('addCustom')
            ->label('Własny link')
            ->modalHeading('Dodaj własny link do menu')
            ->modalDescription('Strona spoza serwisu, numer telefonu albo e-mail — albo wybierz coś z serwisu.')
            ->modalSubmitActionLabel('Dodaj do menu')
            ->modalWidth('lg')
            ->schema([
                TextInput::make('label')
                    ->label('Tekst w menu')
                    ->helperText('Krótko, np. „Kontakt” albo „Blog”.')
                    ->required()
                    ->maxLength(MenuTree::MAX_LABEL),

                LinkPicker::make('url', 'Dokąd prowadzi pozycja', required: true, consequence: 'pozycja jest teraz ukryta w menu'),
            ])
            ->action(function (array $data): void {
                $organization = $this->organization();

                if ($organization === null) {
                    return;
                }

                $this->append($this->tree()->newNode(
                    $organization,
                    MenuItemKind::LINK,
                    LinkRef::fromMixed($data['url_ref'] ?? null),
                    is_string($data['url'] ?? null) ? $data['url'] : null,
                    (string) $data['label'],
                ));
            });
    }

    public function addHeadingAction(): Action
    {
        return Action::make('addHeading')
            ->label('Nagłówek bez linku')
            ->modalHeading('Dodaj nagłówek bez linku')
            ->modalDescription('W nagłówku strony to rozwijane menu, w stopce — tytuł kolumny. Pozycje wkładasz pod nagłówek przyciskiem „Zrób podmenu poprzedniej pozycji”.')
            ->modalSubmitActionLabel('Dodaj do menu')
            ->modalWidth('lg')
            ->schema([
                TextInput::make('label')
                    ->label('Tekst nagłówka')
                    ->helperText('Np. „Oferta” albo „Informacje”.')
                    ->required()
                    ->maxLength(MenuTree::MAX_LABEL),
            ])
            ->action(function (array $data): void {
                $organization = $this->organization();

                if ($organization === null) {
                    return;
                }

                $this->append($this->tree()->newNode($organization, MenuItemKind::HEADING, label: (string) $data['label']));
            });
    }

    // ---------------------------------------------------------------- editing, removing

    public function editNodeAction(): Action
    {
        return Action::make('editNode')
            ->label('Edytuj')
            ->modalHeading(fn (array $arguments): string => 'Edytuj: '.($this->nodeByKey((string) ($arguments['key'] ?? ''))['label'] ?? 'pozycja menu'))
            ->modalSubmitActionLabel('Zastosuj')
            ->modalWidth('lg')
            ->fillForm(function (array $arguments): array {
                $found = $this->locate((string) ($arguments['key'] ?? ''));
                $node = $found === null ? null : $this->nodeAt(...$found);

                return $node === null ? [] : [
                    'label' => $node['label'],
                    'url' => $node['url'],
                    'url_ref' => $node['url_ref'],
                    'location' => $found[0],
                    'is_active' => $node['is_active'],
                ];
            })
            ->schema(function (array $arguments): array {
                $found = $this->locate((string) ($arguments['key'] ?? ''));
                $node = $found === null ? null : $this->nodeAt(...$found);
                $isHeading = ($node['kind'] ?? null) === MenuItemKind::HEADING->value;

                return array_values(array_filter([
                    TextInput::make('label')
                        ->label('Tekst w menu')
                        ->helperText($isHeading ? 'Tytuł rozwijanego menu (nagłówek) albo kolumny (stopka).' : 'Napis, który zobaczą klienci. Cel linku zmieniasz poniżej.')
                        ->required()
                        ->maxLength(MenuTree::MAX_LABEL),

                    $isHeading ? null : LinkPicker::make('url', 'Dokąd prowadzi pozycja', required: true, consequence: 'pozycja jest teraz ukryta w menu'),

                    $found !== null && $found[2] === null
                        ? Select::make('location')
                            ->label('Gdzie pokazać')
                            ->options(self::locationOptions())
                            ->selectablePlaceholder(false)
                            ->required()
                        : null,

                    Toggle::make('is_active')
                        ->label('Pokazuj w menu')
                        ->helperText('Wyłączona pozycja zostaje na liście, ale klienci jej nie widzą.'),
                ]));
            })
            ->action(function (array $data, array $arguments): void {
                $this->applyEdit((string) ($arguments['key'] ?? ''), $data);
            });
    }

    public function deleteNodeAction(): Action
    {
        return Action::make('deleteNode')
            ->label('Usuń z menu')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Usunąć „'.($this->nodeByKey((string) ($arguments['key'] ?? ''))['label'] ?? 'tę pozycję').'” z menu?')
            ->modalDescription(function (array $arguments): string {
                $children = count($this->nodeByKey((string) ($arguments['key'] ?? ''))['children'] ?? []);

                return $children > 0
                    ? 'Razem z nią zniknie jej podmenu ('.$children.' '.($children === 1 ? 'pozycja' : 'pozycji').'). Zmiana wejdzie w życie dopiero po „Zapisz menu” — do tego czasu możesz ją odrzucić.'
                    : 'Zmiana wejdzie w życie dopiero po „Zapisz menu” — do tego czasu możesz ją odrzucić.';
            })
            ->modalSubmitActionLabel('Usuń z menu')
            ->action(function (array $arguments): void {
                $this->removeNode((string) ($arguments['key'] ?? ''));
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyEdit(string $key, array $data): void
    {
        $found = $this->locate($key);

        if ($found === null) {
            return;
        }

        [$location, $index, $childIndex] = $found;
        $node = $this->nodeAt($location, $index, $childIndex);

        $node['label'] = trim((string) ($data['label'] ?? $node['label']));
        $node['is_active'] = (bool) ($data['is_active'] ?? true);

        if ($node['kind'] === MenuItemKind::LINK->value) {
            $node['url_ref'] = LinkRef::fromMixed($data['url_ref'] ?? null)?->toArray();
            $node['url'] = is_string($data['url'] ?? null) ? $data['url'] : null;
        }

        $target = $data['location'] ?? $location;

        if ($childIndex === null && in_array($target, ['header', 'footer'], true) && $target !== $location) {
            array_splice($this->draft[$location], $index, 1);
            $this->draft[$target][] = $node;
            $this->tab = $target;
        } elseif ($childIndex === null) {
            $this->draft[$location][$index] = $node;
        } else {
            $this->draft[$location][$index]['children'][$childIndex] = $node;
        }

        $this->changed('Zmieniono pozycję „'.$node['label'].'”.', $node['key'], 'edit');
    }

    private function removeNode(string $key): void
    {
        $found = $this->locate($key);

        if ($found === null) {
            return;
        }

        [$location, $index, $childIndex] = $found;
        $label = $this->nodeAt($location, $index, $childIndex)['label'];

        // Where focus goes once the row is gone: the next row, else the previous one, else the parent.
        $siblings = $childIndex === null ? $this->draft[$location] : $this->draft[$location][$index]['children'];
        $at = $childIndex ?? $index;
        $neighbour = ($siblings[$at + 1] ?? $siblings[$at - 1] ?? ($childIndex !== null ? $this->draft[$location][$index] : null))['key'] ?? null;

        if ($childIndex === null) {
            array_splice($this->draft[$location], $index, 1);
        } else {
            array_splice($this->draft[$location][$index]['children'], $childIndex, 1);
        }

        $this->changed('Usunięto „'.$label.'” z menu (do zapisu).', $neighbour);

        if ($neighbour === null) {
            $this->dispatch('menu-editor-focus-search');
        }
    }

    // ---------------------------------------------------------------- view helpers

    /**
     * The HTML document shown in the preview frame: the storefront header (brand, the menu, a cart / account
     * stub) or footer around the SAME component the public site renders for the menu (MenuTree::preview),
     * with the storefront stylesheet. The frame is sandboxed (no scripts) and its links are inert - it is a
     * picture of the menu, not a second site. A location with nothing to show says so inside the picture.
     */
    public function previewDocument(): string
    {
        $organization = $this->organization();

        if ($organization === null) {
            return '';
        }

        try {
            $css = Vite::asset('resources/css/app.css');
        } catch (Throwable) {
            $css = '';
        }

        $nodes = $this->draft[$this->tab] ?? [];
        $shown = array_filter($nodes, fn (array $node): bool => (bool) ($node['visible'] ?? false));
        $isFooter = $this->tab === 'footer';
        $brand = $this->previewBrand($isFooter);
        $menu = $shown === [] ? '' : $this->tree()->preview($organization, $this->tab, $nodes);
        $emptyText = $nodes === []
            ? 'Menu jest puste — pozycje, które dodasz, pojawią się tutaj.'
            : 'Żadna pozycja nie jest teraz widoczna na stronie.';

        $page = $isFooter
            ? '<footer class="bg-dark-bg text-dark-text"><div class="px-6 py-8"><h3 class="mb-4 text-lg font-semibold">'.$brand.'</h3>'
                .($shown === [] ? '<p class="text-sm text-dark-text-muted">'.e($emptyText).'</p>' : $menu)
                .'</div></footer>'
            : '<header class="border-b border-border bg-surface-raised"><div class="flex h-16 items-center justify-between gap-6 px-6">'
                .'<span class="shrink-0">'.$brand.'</span>'
                .'<div class="min-w-0">'.($shown === [] ? '<span class="text-sm text-text-muted">'.e($emptyText).'</span>' : $menu).'</div>'
                .'<span class="shrink-0 text-sm text-text-secondary">Koszyk · Konto</span>'
                .'</div></header>';

        return '<!doctype html><html lang="pl"><head><meta charset="utf-8">'
            .($css !== '' ? '<link rel="stylesheet" href="'.e($css).'">' : '')
            // The room for an open dropdown is the frame's height (previewHeight), not padding under the bar.
            .'<style>html,body{margin:0}a{pointer-events:none}nav.pb-40{padding-bottom:0}</style>'
            .'</head><body class="bg-surface text-text-primary">'.$page.'</body></html>';
    }

    /**
     * Height of the preview frame in pixels, estimated from the draft (the frame has no scripts, so it cannot
     * measure itself): the header bar plus the longest open dropdown, or the footer's columns.
     */
    public function previewHeight(): int
    {
        $shown = array_values(array_filter($this->draft[$this->tab] ?? [], fn (array $node): bool => (bool) ($node['visible'] ?? false)));
        $kids = fn (array $node): int => count(array_filter($node['children'] ?? [], fn (array $child): bool => (bool) ($child['visible'] ?? false)));

        if ($this->tab === 'header') {
            $longest = $shown === [] ? 0 : max(array_map($kids, $shown));

            // The bar is 64px (+ border); a dropdown starts about 56px down and takes 38px per link.
            return max(66, $longest > 0 ? 56 + 10 + $longest * 38 + 12 : 0);
        }

        $columns = [];
        $loose = 0;

        foreach ($shown as $node) {
            $kids($node) > 0 ? $columns[] = $kids($node) : $loose++;
        }

        if ($loose > 0) {
            $columns[] = $loose;
        }

        if ($columns === []) {
            return 128;
        }

        // Two columns to a row (the frame is narrower than the storefront's three-column breakpoint).
        $rows = array_chunk($columns, count($columns) >= 3 ? 2 : count($columns));
        $height = array_sum(array_map(fn (array $row): int => 36 + max($row) * 32, $rows)) + (count($rows) - 1) * 32;

        // Footer padding, the brand line and the columns' own box.
        return 64 + 48 + 48 + $height + 16;
    }

    /**
     * The brand as the storefront shows it: the header logo when there is one, otherwise the name.
     */
    private function previewBrand(bool $footer): string
    {
        $settings = app(SettingsManager::class);
        $logo = $footer ? null : $settings->headerLogo();

        return $logo
            ? '<img src="'.e($logo).'" alt="'.e($settings->logoAlt()).'" class="h-9 w-auto max-w-[160px] object-contain">'
            : '<span class="'.($footer ? '' : 'text-lg font-semibold tracking-tight text-text-primary').'">'.e($settings->brandName()).'</span>';
    }

    /**
     * Number of problems of the last failed save, per tree (for the tab badges).
     *
     * @return array<string, int>
     */
    public function errorCounts(): array
    {
        $counts = ['header' => 0, 'footer' => 0];

        foreach (array_keys($this->nodeErrors) as $path) {
            $location = strtok((string) $path, '.');

            if (isset($counts[$location])) {
                $counts[$location]++;
            }
        }

        return $counts;
    }

    /**
     * What is wrong with one entry, from the last failed save: the messages of its own fields (not its
     * children's).
     *
     * @return array<int, string>
     */
    public function errorsOf(string $location, int $index, ?int $childIndex): array
    {
        $prefix = $location.'.'.$index.($childIndex === null ? '' : '.children.'.$childIndex).'.';
        $messages = [];

        foreach ($this->nodeErrors as $path => $message) {
            if (str_starts_with((string) $path, $prefix) && ! str_contains(substr((string) $path, strlen($prefix)), 'children')) {
                $messages[] = $message;
            }
        }

        return array_values(array_unique($messages));
    }

    /**
     * @return array<string, string>
     */
    public static function locationOptions(): array
    {
        return [
            MenuLocation::HEADER->value => 'Nagłówek (góra strony)',
            MenuLocation::FOOTER->value => 'Stopka (dół strony)',
        ];
    }

    /**
     * Whether the shortcut for a catalogue makes sense for this tenant ("Katalog wypożyczalni" needs rentals).
     */
    public function supportsRentals(): bool
    {
        return $this->organization()?->supportsRentals() ?? false;
    }

    /**
     * Whether "Katalog usług" makes sense (a rental-only business has one catalogue).
     */
    public function supportsAppointments(): bool
    {
        return $this->organization()?->supportsAppointments() ?? false;
    }

    // ---------------------------------------------------------------- internals

    /**
     * Where a node sits: `[location, index, childIndex|null]`.
     *
     * @return array{0: string, 1: int, 2: int|null}|null
     */
    private function locate(string $key): ?array
    {
        foreach (['header', 'footer'] as $location) {
            foreach ($this->draft[$location] ?? [] as $index => $node) {
                if (($node['key'] ?? null) === $key) {
                    return [$location, $index, null];
                }

                foreach ($node['children'] ?? [] as $childIndex => $child) {
                    if (($child['key'] ?? null) === $key) {
                        return [$location, $index, $childIndex];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function nodeAt(string $location, int $index, ?int $childIndex): array
    {
        return $childIndex === null ? $this->draft[$location][$index] : $this->draft[$location][$index]['children'][$childIndex];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nodeByKey(string $key): ?array
    {
        $found = $this->locate($key);

        return $found === null ? null : $this->nodeAt(...$found);
    }

    /**
     * After any change: describe both trees again (visibility, warnings), rebuild the tree on the page,
     * update the "unsaved changes" flag, tell screen readers what happened and where focus should land.
     */
    private function changed(string $announcement, ?string $focusKey = null, string $focusAction = 'edit'): void
    {
        $organization = $this->organization();

        if ($organization !== null) {
            foreach (['header', 'footer'] as $location) {
                $this->draft[$location] = $this->tree()->describe($organization, $this->draft[$location]);
            }
        }

        $this->nodeErrors = [];
        $this->treeVersion++;
        $this->dirty = $this->fingerprint() !== $this->baseline;
        $this->announcement = $announcement;

        if ($focusKey !== null) {
            $this->dispatch('menu-editor-focus', key: $focusKey, action: $focusAction);
        }
    }

    /**
     * Identity of what would be saved: every field the editor can change, none of the computed ones.
     */
    private function fingerprint(): string
    {
        $strip = function (array $nodes) use (&$strip): array {
            return array_map(fn (array $node): array => [
                $node['id'] ?? null,
                $node['label'] ?? '',
                $node['kind'] ?? '',
                $node['url'] ?? null,
                $node['url_ref'] ?? null,
                (bool) ($node['is_active'] ?? true),
                $strip($node['children'] ?? []),
            ], $nodes);
        };

        return md5((string) json_encode([$strip($this->draft['header'] ?? []), $strip($this->draft['footer'] ?? [])]));
    }

    private function organization(): ?Organization
    {
        return TenantFeature::currentTenant();
    }

    private function tree(): MenuTree
    {
        return app(MenuTree::class);
    }
}
