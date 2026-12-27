{{--
    Shared shell of the profile dialogs. Used with @component:
    id, title, titleClass, triggerId (gets focus back on close), openEvent (window event), startOpen (after a failed submit).
    x-trap (Alpine Focus) keeps the focus inside; the field with `autofocus` in the slot receives it.
--}}
<div x-data="{
        open: @js($startOpen),
        close() {
            this.open = false;
            this.$nextTick(() => document.getElementById(@js($triggerId))?.focus());
        },
     }"
     x-on:{{ $openEvent }}.window="open = true"
     x-on:keydown.escape.window="open && close()"
     x-show="open"
     x-trap.inert.noscroll="open"
     x-cloak
     class="fixed inset-0 z-[var(--z-modal)] overflow-y-auto bg-black/50">
    <div class="flex min-h-full items-center justify-center p-4" x-on:click.self="close()">
        <div id="{{ $id }}" role="dialog" aria-modal="true" aria-labelledby="{{ $id }}-title"
             class="w-full max-w-md rounded-lg bg-white p-6 shadow-xl">
            <div class="flex items-center justify-between gap-2 mb-4">
                <h2 id="{{ $id }}-title" class="text-lg font-semibold {{ $titleClass }}">{{ $title }}</h2>
                <button type="button" x-on:click="close()" aria-label="{{ __('profile.dialog.close') }}"
                        class="-mr-2 inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-700 focus-visible:outline-2 focus-visible:outline-brand">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>

            {{ $slot }}
        </div>
    </div>
</div>
