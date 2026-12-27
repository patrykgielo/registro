<?php

declare(strict_types=1);

namespace App\Filament\Forms\Components;

use App\Filament\Sections\SectionEditor;
use App\Filament\Sections\SectionGroup;
use App\Filament\Sections\SectionGuard;
use App\Filament\Sections\SectionLibrary;
use App\Filament\Sections\SectionPreset;
use App\Filament\Support\BuilderBlockSummary;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\VerticalAlignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Filament's Builder as the list of "sections" of a page, post, promotion, portfolio entry or product.
 *
 * A thin layer: the native type picker is hidden, "Dodaj sekcję" / "Dodaj niżej" open the section library
 * ({@see SectionLibrary}) in a slide-over, sections start collapsed and every header action has a visible
 * label. What a section SAVES is exactly what BuilderBlocks defines.
 *
 * The preset key and the item uuid come from the browser: both are checked against what this editor offers
 * and what is in the state right now; anything else changes nothing.
 */
class SectionBuilder extends Builder
{
    public const ADD_ACTION = 'addSection';

    public const INSERT_ACTION = 'insertSection';

    protected SectionEditor $editor = SectionEditor::Page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->collapsible()
            ->collapsed()
            ->cloneable()
            ->reorderable()
            ->reorderableWithButtons()
            ->blockNumbers(false)
            ->truncateBlockLabel(false)
            ->addActionLabel('Dodaj sekcję')
            ->extraAttributes(['class' => 'sb-builder'])
            // The server side of the hidden blocks (custom HTML): the list actions below are only the UI one.
            ->rule(fn (SectionBuilder $component): SectionGuard => new SectionGuard($component))
            // A grip: the default two arrows look like a third move button next to the real ones.
            ->reorderAction(fn (Action $action): Action => $action
                ->icon(Heroicon::EllipsisVertical)
                ->label('Przeciągnij')
                ->action(fn (array $arguments, SectionBuilder $component) => $component->reorderSections($arguments['items'] ?? null)))
            // Filament's own move and delete actions act on the raw state, so they also reach a section this
            // user does not see. These only touch the rendered ones and leave the others where they are.
            ->moveUpAction(fn (Action $action): Action => $action
                ->action(fn (array $arguments, SectionBuilder $component) => $component->moveSection($arguments['item'] ?? null, -1)))
            ->moveDownAction(fn (Action $action): Action => $action
                ->action(fn (array $arguments, SectionBuilder $component) => $component->moveSection($arguments['item'] ?? null, 1)))
            // Adding goes through the library only.
            ->addAction(fn (Action $action): Action => $action->visible(false))
            ->addBetweenAction(fn (Action $action): Action => $action->visible(false))
            ->cloneAction(fn (Action $action): Action => $this->labelledAction($action, 'Duplikuj')
                ->action(fn (array $arguments, SectionBuilder $component) => $component->duplicateSection($arguments['item'] ?? null)))
            ->deleteAction(fn (Action $action): Action => $this->labelledAction($action, 'Usuń')
                ->action(fn (array $arguments, SectionBuilder $component) => $component->deleteSection($arguments['item'] ?? null))
                ->requiresConfirmation()
                ->modalHeading('Usunąć sekcję?')
                ->modalDescription(fn (array $arguments, SectionBuilder $component): string => '„'.$component->sectionName($arguments['item'] ?? null).'” zniknie ze strony po zapisaniu.')
                ->modalSubmitActionLabel('Usuń sekcję')
                ->modalCancelActionLabel('Zostaw')
                ->modalIconColor('danger')
                // The header button is gray; the confirming one must not be. Filament injects the submit
                // button by the parameter NAME `$action` - any other name gets the parent action instead.
                ->modalSubmitAction(fn (Action $action): Action => $action->color('danger')))
            ->collapseAction(fn (Action $action): Action => $action
                ->label('Zwiń')
                ->link()
                ->extraAttributes(['class' => 'sb-act', 'x-bind:aria-expanded' => '! isCollapsed']))
            ->expandAction(fn (Action $action): Action => $action
                ->label('Rozwiń')
                ->link()
                ->extraAttributes(['class' => 'sb-act', 'x-bind:aria-expanded' => '! isCollapsed']));

        $this->registerActions([
            fn (SectionBuilder $component): Action => $component->getAddSectionAction(),
        ]);

        $this->extraItemActions([
            $this->makeInsertSectionAction(),
        ]);
    }

    public function editor(SectionEditor $editor): static
    {
        $this->editor = $editor;

        return $this;
    }

    public function getEditor(): SectionEditor
    {
        return $this->editor;
    }

    /**
     * @param  array<Block | array<Block>> | Closure  $blocks
     */
    public function blocks(array|Closure $blocks): static
    {
        return parent::blocks(is_array($blocks) ? BuilderBlockSummary::apply($blocks) : $blocks);
    }

    /** What decides which types the public page prints: the product's type. */
    public function getVariant(): ?string
    {
        $value = $this->editor === SectionEditor::Product
            ? $this->evaluate(fn (Get $get, ?Model $record): mixed => $record?->getAttribute('service_type') ?? $get('service_type'))
            : null;

        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        return is_string($value) ? $value : null;
    }

    /** @return array<string, SectionPreset> */
    public function availablePresets(): array
    {
        return SectionLibrary::available($this->editor, $this->getVariant());
    }

    // ---------------------------------------------------------------------------------------------
    // Changing the list
    // ---------------------------------------------------------------------------------------------

    /**
     * @param  mixed  $key  card key, from the browser
     * @param  mixed  $afterItem  uuid to insert after, from the browser; null appends
     */
    public function addSectionFromLibrary(mixed $key, mixed $afterItem = null): void
    {
        if (! $this->isAddable() || ! is_string($key)) {
            return;
        }

        $preset = $this->availablePresets()[$key] ?? null;

        if ($preset === null || ($afterItem !== null && ! $this->isRenderedItem($afterItem))) {
            return;
        }

        $uuid = $this->generateUuid() ?? (string) Str::uuid();

        $this->putItem($uuid, ['type' => $preset->type, 'data' => []], $afterItem);

        // `fill()` first (the block's own defaults), THEN the card's values on top: `fill()` with data
        // would not apply the defaults.
        $schema = $this->getChildSchema($uuid);
        $schema->fill();
        $schema->rawState([...$schema->getRawState(), ...$preset->state]);

        // Only the item rendered now is affected: the others keep the state the browser holds.
        $this->collapsed(false, shouldMakeComponentCollapsible: false);

        $this->afterListChanged();

        $this->getLivewire()->dispatch('section-added', builder: $this->getId(), statePath: $this->getStatePath(), item: $uuid);

        Notification::make()->title("Dodano sekcję „{$preset->label}”.")->success()->send();
    }

    /** The copy goes right under the original (Filament's own clone appends it at the end). */
    public function duplicateSection(mixed $item): void
    {
        if (! $this->isCloneable() || ! $this->isRenderedItem($item)) {
            return;
        }

        $source = $this->getRawState()[$item];
        $pending = Arr::first(Arr::dot($source), fn (mixed $value): bool => $value instanceof TemporaryUploadedFile) !== null;

        $this->putItem($this->generateUuid() ?? (string) Str::uuid(), $this->withOwnUploads($source), $item);

        $this->afterListChanged();

        // The upload field of the copy stays empty until the save: the browser never held those files.
        Notification::make()
            ->title('Zduplikowano')
            ->body('Kopia jest pod oryginałem.'.($pending ? ' Jej zdjęcia zobaczysz po zapisaniu.' : ''))
            ->success()
            ->send();
    }

    public function moveSection(mixed $item, int $step): void
    {
        if (! $this->isReorderable() || ! $this->isRenderedItem($item)) {
            return;
        }

        $order = $this->renderedKeys();
        $from = (int) array_search($item, $order, true);
        $to = $from + $step;

        if (! isset($order[$to])) {
            return;
        }

        [$order[$from], $order[$to]] = [$order[$to], $order[$from]];

        $this->reorderRendered($order);
    }

    /** @param  mixed  $order  uuids in their new order, from the browser */
    public function reorderSections(mixed $order): void
    {
        if (! $this->isReorderableWithDragAndDrop() || ! is_array($order)) {
            return;
        }

        $order = array_values($order);
        $rendered = $this->renderedKeys();

        // Exactly the rendered sections, each once: anything else is not the list the user dragged.
        if (array_filter($order, is_string(...)) !== $order || count($order) !== count($rendered) || array_diff($rendered, $order) !== []) {
            return;
        }

        $this->reorderRendered($order);
    }

    public function deleteSection(mixed $item): void
    {
        if (! $this->isDeletable() || ! $this->isRenderedItem($item)) {
            return;
        }

        $items = $this->getRawState();
        unset($items[$item]);

        $this->rawState($items);
        $this->afterListChanged();
    }

    /**
     * Whether the browser may act on this uuid: only on a section the list renders. A section of a block type
     * hidden from this user (custom HTML) stays in the state but is refused here.
     */
    private function isRenderedItem(mixed $item): bool
    {
        return is_string($item) && array_key_exists($item, $this->getItems());
    }

    /** @return array<int, string> uuids of the rendered sections, in state order */
    private function renderedKeys(): array
    {
        return array_map(strval(...), array_keys($this->getItems()));
    }

    /**
     * The rendered sections take the new order within the places rendered sections already hold; a section
     * that is not rendered keeps its place.
     *
     * @param  array<int, string>  $order
     */
    private function reorderRendered(array $order): void
    {
        $items = $this->getRawState();
        $rendered = array_flip($this->renderedKeys());
        $result = [];

        foreach ($items as $key => $entry) {
            if (isset($rendered[$key])) {
                $next = array_shift($order);
                $result[$next] = $items[$next];
            } else {
                $result[$key] = $entry;
            }
        }

        $this->rawState($result);
        $this->afterListChanged();
    }

    /**
     * A not-yet-saved upload is one temporary file, deleted once it is stored. Two sections pointing at it
     * would save one picture and `null` for the other, so the copy gets temporary files of its own. Nothing
     * is stored here: the copy is validated and saved with the form like the original.
     */
    private function withOwnUploads(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->withOwnUploads(...), $value);
        }

        if (! $value instanceof TemporaryUploadedFile) {
            return $value;
        }

        $name = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded($value);

        $copied = FileUploadConfiguration::storage()->copy(
            FileUploadConfiguration::path($value->getFilename(), false),
            FileUploadConfiguration::path($name, false),
        );

        // Without a source file there is nothing to copy; the original cannot be saved either.
        return $copied ? TemporaryUploadedFile::createFromLivewire($name) : $value;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function putItem(string $uuid, array $entry, ?string $after): void
    {
        $items = [];

        foreach ($this->getRawState() ?? [] as $key => $item) {
            $items[$key] = $item;

            if ($after !== null && (string) $key === $after) {
                $items[$uuid] = $entry;
            }
        }

        $items[$uuid] ??= $entry;

        $this->rawState($items);
    }

    private function afterListChanged(): void
    {
        $this->callAfterStateUpdated();

        if ($this->shouldPartiallyRenderAfterActionsCalled()) {
            $this->partiallyRender();
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Actions and markup
    // ---------------------------------------------------------------------------------------------

    /** Name of a section as the list shows it ("Nowości — Świeżo w ofercie"), for confirmations and aria. */
    public function sectionName(mixed $item): string
    {
        $state = is_string($item) ? ($this->getRawState()[$item] ?? null) : null;
        $block = is_array($state) ? $this->getBlock((string) ($state['type'] ?? '')) : null;

        if ($block === null) {
            return 'Sekcja';
        }

        return BuilderBlockSummary::plain($block->getName(), (string) $block->getLabel(), $state['data'] ?? []);
    }

    public function getAddSectionAction(): Action
    {
        return $this->libraryAction(self::ADD_ACTION)
            ->label($this->getAddActionLabel())
            ->icon(Heroicon::Plus)
            ->extraAttributes(['class' => 'sb-add', 'aria-haspopup' => 'dialog'])
            ->visible(fn (SectionBuilder $component): bool => $component->isAddable());
    }

    private function makeInsertSectionAction(): Action
    {
        return $this->labelledAction($this->libraryAction(self::INSERT_ACTION), 'Dodaj niżej')
            ->icon(Heroicon::Plus)
            ->extraAttributes(['aria-haspopup' => 'dialog'], merge: true)
            ->visible(fn (SectionBuilder $component): bool => $component->isAddable());
    }

    /** A header action with a visible label; the accessible name adds the section it acts on. */
    private function labelledAction(Action $action, string $label): Action
    {
        return $action
            ->label($label)
            ->link()
            ->color('gray')
            ->extraAttributes(fn (array $arguments, SectionBuilder $component): array => [
                'class' => 'sb-act',
                // Filament merges extra attributes unescaped, and a section title is user text.
                'aria-label' => e($label.': '.$component->sectionName($arguments['item'] ?? null)),
            ]);
    }

    private function libraryAction(string $name): Action
    {
        return Action::make($name)
            ->slideOver()
            ->modalWidth(Width::FourExtraLarge)
            ->modalHeading('Dodaj sekcję')
            ->modalDescription(fn (array $arguments, SectionBuilder $component): string => isset($arguments['item'])
                ? 'Pojawi się pod „'.$component->sectionName($arguments['item']).'”.'
                : 'Pojawi się na końcu strony.')
            ->modalContent(fn (SectionBuilder $component): View => view('filament.sections.library', [
                'groups' => $component->libraryGroups(),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            ->modalAutofocus(false)
            ->extraModalWindowAttributes(['class' => 'sb-lib-window'])
            ->action(function (array $arguments, SectionBuilder $component) use ($name): void {
                $component->addSectionFromLibrary(
                    $arguments['preset'] ?? null,
                    // Inserting without an item must not silently become appending.
                    $name === self::INSERT_ACTION ? ($arguments['item'] ?? false) : null,
                );
            });
    }

    /**
     * @return array<int, array{group: SectionGroup, presets: array<int, SectionPreset>}> groups with cards only
     */
    public function libraryGroups(): array
    {
        $presets = $this->availablePresets();

        return array_values(array_filter(array_map(fn (SectionGroup $group): array => [
            'group' => $group,
            'presets' => array_values(array_filter($presets, fn (SectionPreset $preset): bool => $preset->group === $group)),
        ], SectionGroup::cases()), fn (array $entry): bool => $entry['presets'] !== []));
    }

    /** True when the last validation failed on a field of this section. */
    public function sectionHasErrors(string $item): bool
    {
        $path = "{$this->getStatePath()}.{$item}.data";

        foreach ($this->getLivewire()->getErrorBag()->keys() as $key) {
            if ($key === $path || str_starts_with($key, "{$path}.")) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> names of the block types this user sees */
    public function offeredTypes(): array
    {
        return array_values(array_map(fn (Block $block): string => $block->getName(), $this->getBlocks()));
    }

    /** Stored sections of a block type this user does not see. They are part of the page all the same. */
    private function hiddenSectionCount(): int
    {
        $hiddenTypes = array_diff(
            array_map(fn (Block $block): string => $block->getName(), $this->getChildSchema()->getComponents(withHidden: true)),
            $this->offeredTypes(),
        );

        return count(array_filter(
            $this->getRawState() ?? [],
            fn (mixed $entry): bool => in_array($entry['type'] ?? null, $hiddenTypes, true),
        ));
    }

    private function summaryLine(): string
    {
        $count = count($this->getItems());
        $hidden = $this->hiddenSectionCount();

        $sections = fn (int $number): string => $number.' '.BuilderBlockSummary::plural($number, 'sekcja', 'sekcje', 'sekcji');
        $adminOnly = fn (string $also): string => 'Na stronie '.BuilderBlockSummary::plural($hidden, 'jest', 'są', 'jest').$also.' '.$sections($hidden)
            .', '.BuilderBlockSummary::plural($hidden, 'którą', 'które', 'które').' zmienia tylko administrator platformy.';

        if ($count === 0) {
            return $hidden === 0
                ? '<p class="sb-empty">Nie ma tu jeszcze żadnej sekcji. Dodaj pierwszą przyciskiem poniżej.</p>'
                : '<p class="sb-count">'.e($adminOnly('')).'</p>';
        }

        $line = $sections($count).', w kolejności jak na stronie';

        return '<p class="sb-count">'.e($hidden === 0 ? $line : $line.'. '.$adminOnly(' też')).'</p>';
    }

    /** The count line above the list and "Dodaj sekcję" under it, inside the field's own wrapper. */
    public function wrapEmbeddedHtml(
        string $html,
        array $extraWrapperAttributes = [],
        ?VerticalAlignment $inlineLabelVerticalAlignment = null,
        string|Htmlable|null $labelPrefix = null,
        string|Htmlable|null $labelSuffix = null,
        string $labelTag = 'label',
    ): string {
        $summary = $this->summaryLine();

        $addAction = $this->getAction(self::ADD_ACTION);
        $add = $addAction?->isVisible() ? '<div class="sb-add-row">'.$addAction->toHtml().'</div>' : '';

        return parent::wrapEmbeddedHtml(
            '<div class="sb">'.$summary.$html.$add.'</div>',
            $extraWrapperAttributes,
            $inlineLabelVerticalAlignment,
            $labelPrefix,
            $labelSuffix,
            $labelTag,
        );
    }
}
