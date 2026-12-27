{{--
    One entry of the menu tree (and, recursively, its submenu) for filament/pages/menu-editor.blade.php.
    Admin panel text (Polish on purpose). The row never shows a raw path as its main text: it says what the
    entry is ("Kategoria: Nagrzewnice olejowe"); an entry that does not show on the site carries a chip that
    says why. Every button has its own label with the entry's name, so a screen reader hears what it moves.

    @var array<string, mixed> $node
    @var string $location        header | footer
    @var int $index              position among the siblings
    @var int|null $childIndex    null for a first-level entry; then $index is the entry's own index
    @var int $count              number of siblings
--}}
@php
    use Illuminate\Support\Js;

    $isChild = $childIndex !== null;
    $position = $isChild ? $childIndex : $index;
    $parentIndex = $index;
    $key = $node['key'];
    $label = $node['label'] !== '' ? $node['label'] : '(bez nazwy)';
    $isHeading = $node['kind'] === 'heading';
    $ref = \App\Support\Cms\LinkRef::fromMixed($node['url_ref'] ?? null);
    $chip = $isHeading ? 'NAG' : ($ref !== null && $ref->isKnown() ? \App\Filament\Forms\Components\LinkTargetField::chipFor($ref->type) : 'URL');
    $rowErrors = $this->errorsOf($location, $parentIndex, $isChild ? $position : null);
    $hidden = ! $node['visible'];
    $hasChildren = ! $isChild && $node['children'] !== [];

    $nestDisabled = $isChild ? false : ($position === 0 || $isHeading || $hasChildren);
    $nestReason = match (true) {
        $isChild => 'Wyciągnij z podmenu',
        $position === 0 => 'Pierwsza pozycja nie ma poprzedniej',
        $isHeading => 'Nagłówek zostaje na pierwszym poziomie',
        $hasChildren => 'Pozycja z własnym podmenu nie może wejść do podmenu (najwyżej 2 poziomy)',
        default => 'Zrób podmenu poprzedniej pozycji',
    };
    $meta = $node['meta'] ?? null;
    $showMeta = $meta !== null && ! in_array($node['target_type'], ['Własny link', 'Nagłówek'], true)
        && mb_strtolower($meta) !== mb_strtolower($node['target_type']);
    $keyArgument = Js::from($key);
    $keyArguments = Js::from(['key' => $key]);
@endphp

<li
    class="me-item"
    wire:key="menu-node-{{ $key }}"
    x-sortable-item="{{ $key }}"
    data-node="{{ $key }}"
    data-kind="{{ $node['kind'] }}"
    data-has-children="{{ $hasChildren ? 'true' : 'false' }}"
>
    <div class="me-row {{ $hidden ? 'me-row--warn' : '' }} {{ $rowErrors !== [] ? 'me-row--error' : '' }}">
        <span class="me-handle" x-sortable-handle aria-hidden="true" title="Przeciągnij, aby przenieść">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><circle cx="9" cy="6" r="1.6"/><circle cx="15" cy="6" r="1.6"/><circle cx="9" cy="12" r="1.6"/><circle cx="15" cy="12" r="1.6"/><circle cx="9" cy="18" r="1.6"/><circle cx="15" cy="18" r="1.6"/></svg>
        </span>

        <span class="me-chip me-chip--{{ strtolower($chip) }}" aria-hidden="true">{{ $chip }}</span>

        <div class="me-text">
            <span class="me-label">{{ $label }}</span>
            <span class="me-meta">{{ $node['target_type'] }}: {{ $node['target_label'] }}{{ $showMeta ? ' · '.$meta : '' }}</span>
        </div>

        @if ($node['warning'] !== null)
            <span class="me-flag {{ $hidden ? 'me-flag--warn' : 'me-flag--info' }}" data-testid="menu-node-warning">
                <x-filament::icon icon="heroicon-m-exclamation-triangle" class="me-flag-icon" aria-hidden="true" />
                {{ $hidden ? 'Ukryta na stronie' : 'Tylko napis, bez linku' }}: {{ $node['warning'] }}
            </span>
        @endif

        <div class="me-actions" role="group" aria-label="Działania: {{ $label }}">
            <x-filament::icon-button
                icon="heroicon-m-arrow-up"
                color="gray"
                :label="'W górę: '.$label"
                tooltip="W górę"
                :disabled="$position === 0"
                data-action="up"
                wire:click="moveUp({{ $keyArgument }})"
            />
            <x-filament::icon-button
                icon="heroicon-m-arrow-down"
                color="gray"
                :label="'W dół: '.$label"
                tooltip="W dół"
                :disabled="$position === $count - 1"
                data-action="down"
                wire:click="moveDown({{ $keyArgument }})"
            />
            <x-filament::icon-button
                :icon="$isChild ? 'heroicon-m-arrow-left' : 'heroicon-m-arrow-right'"
                color="gray"
                :label="$nestReason.': '.$label"
                :tooltip="$nestReason"
                :disabled="$nestDisabled"
                data-action="nest"
                wire:click="{{ $isChild ? 'outdent' : 'indent' }}({{ $keyArgument }})"
            />
            <x-filament::icon-button
                icon="heroicon-m-pencil-square"
                color="gray"
                :label="'Edytuj: '.$label"
                tooltip="Edytuj"
                data-action="edit"
                wire:click="mountAction('editNode', {{ $keyArguments }})"
            />
            <x-filament::icon-button
                icon="heroicon-m-trash"
                color="danger"
                :label="'Usuń z menu: '.$label"
                tooltip="Usuń z menu"
                data-action="delete"
                wire:click="mountAction('deleteNode', {{ $keyArguments }})"
            />
        </div>
    </div>

    @if ($rowErrors !== [])
        <ul class="me-errors" role="alert">
            @foreach ($rowErrors as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @endif

    @unless ($isChild)
        <ul
            class="me-list me-children"
            x-sortable
            x-sortable-group="menu-{{ $location }}"
            data-level="1"
            aria-label="Podmenu: {{ $label }}"
        >
            @foreach ($node['children'] as $childPosition => $child)
                @include('filament.pages.menu-editor-row', ['node' => $child, 'location' => $location, 'index' => $parentIndex, 'childIndex' => $childPosition, 'count' => count($node['children'])])
            @endforeach
        </ul>
    @endunless
</li>
