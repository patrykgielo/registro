{{--
    Search, sort and "available today" for one category list. A plain GET form: it works without JavaScript.

    With JavaScript the address is rebuilt without empty and default values, and a pointer change of the
    select or the checkbox submits at once. Keyboard changes do not (arrowing through a closed select fires
    `change` on every step, WCAG 3.2.2): the submit button is always there.

    Props: category (RentalCategory), listing (CategoryListing).
--}}
@props([
    'category',
    'listing',
])

@php
    $sortLabels = [
        'manual' => __('rentals.category.sort.manual'),
        'popular' => __('rentals.category.sort.popular'),
        'price_asc' => __('rentals.category.sort.price_asc'),
        'price_desc' => __('rentals.category.sort.price_desc'),
        'newest' => __('rentals.category.sort.newest'),
    ];
@endphp

<form
    method="get"
    action="{{ route('rental.category', $category) }}"
    role="search"
    aria-label="{{ __('rentals.category.toolbar_label') }}"
    autocomplete="off"
    x-data="{
        byPointer: false,
        send(form) {
            const params = new URLSearchParams(new FormData(form));
            if (! (params.get('q') || '').trim()) params.delete('q');
            if (params.get('sort') === 'manual') params.delete('sort');
            const query = params.toString();
            window.location.assign(query ? `${form.action}?${query}` : form.action);
        },
        changed(form) {
            if (this.byPointer) form.requestSubmit();
        },
    }"
    x-on:submit.prevent="send($el)"
    x-on:pointerdown="byPointer = true"
    x-on:keydown="byPointer = false"
    x-on:pageshow.window="if ($event.persisted) $el.reset()"
    {{ $attributes->class([
        'grid grid-cols-[minmax(0,1fr)_auto] items-end gap-x-4 gap-y-3 border-y border-border py-4',
        'sm:grid-cols-[minmax(0,1fr)_14rem] xl:grid-cols-[minmax(0,1fr)_14rem_auto_auto]',
    ]) }}
>
    <x-ui.input
        type="search"
        name="q"
        id="category-search"
        icon="magnifying-glass"
        maxlength="80"
        enterkeyhint="search"
        :value="$listing->search"
        :label="__('rentals.category.search_label')"
        class="col-span-2 sm:col-span-1 [&_input]:h-11"
    />

    {{-- Not x-ui.select: its arrow data URI holds double quotes that cut the class attribute short --}}
    <div class="col-span-2 space-y-1.5 sm:col-span-1">
        <label for="category-sort" class="block text-sm font-medium text-text-primary">{{ __('rentals.category.sort_label') }}</label>
        <select
            id="category-sort"
            name="sort"
            x-bind:aria-describedby="'category-auto-submit'"
            x-on:change="changed($el.form)"
            class="block h-11 w-full cursor-pointer rounded-lg border border-border bg-surface-raised px-3 py-2.5 text-sm text-text-primary hover:border-border-strong"
        >
            @foreach($listing::SORTS as $value)
                <option value="{{ $value }}" @selected($listing->sort === $value)>{{ $sortLabels[$value] }}</option>
            @endforeach
        </select>
    </div>

    <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 justify-self-start text-sm font-medium text-text-primary">
        <input
            type="checkbox"
            name="available"
            value="1"
            @checked($listing->onlyAvailable)
            x-bind:aria-describedby="'category-auto-submit'"
            x-on:change="changed($el.form)"
            class="h-5 w-5 min-h-0! shrink-0 cursor-pointer rounded border-border accent-brand"
        >
        {{ __('rentals.category.available_today') }}
    </label>

    <x-ui.button type="submit" class="justify-self-end">
        {{ __('rentals.category.submit') }}
    </x-ui.button>

    {{-- Without JavaScript nothing submits by itself: the hint stays hidden and no control points at it --}}
    <p id="category-auto-submit" class="sr-only" x-cloak>{{ __('rentals.category.auto_submit_hint') }}</p>
</form>
