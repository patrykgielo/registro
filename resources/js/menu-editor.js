// "Menu strony" editor (offer phase 2, 2.6): the small bit of browser behaviour around the Livewire page.
//   - drag and drop: Filament's own `x-sortable` directive (SortableJS) is on every list; when a drag ends we
//     read the order from the DOM and hand it to PHP (`applyStructure`), which validates it and rebuilds the
//     tree. Nothing here decides what is allowed beyond keeping a heading / an entry with a submenu out of
//     the submenu lists while dragging; the server checks again.
//   - the arrow buttons are plain Livewire calls (the keyboard alternative to dragging, WCAG 2.2 SC 2.5.7);
//     after one the tree is rebuilt, so this component puts focus back on the button that was used.
//   - a warning before leaving the page with unsaved changes.
// Registered in resources/js/filament-admin.js; markup in views/filament/pages/menu-editor*.blade.php.

export function menuEditor() {
    return {
        bindSortables(root) {
            this.$nextTick(() => {
                root.querySelectorAll('[x-sortable]').forEach((list) => {
                    if (!list.sortable) {
                        return
                    }

                    list.sortable.option('emptyInsertThreshold', 28)

                    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                        list.sortable.option('animation', 0)
                    }

                    list.sortable.option('onMove', (event) => this.canDrop(event))
                })
            })
        },

        // Two levels at most: only a plain link without a submenu may go into a submenu list, and nothing
        // goes into a list that sits inside itself.
        canDrop(event) {
            const into = event.to
            const item = event.dragged

            if (item.contains(into)) {
                return false
            }

            if (into.dataset.level === '1') {
                return item.dataset.kind !== 'heading' && item.dataset.hasChildren !== 'true'
            }

            return true
        },

        structure(root) {
            const top = root.querySelector(':scope > [x-sortable]')

            if (!top) {
                return []
            }

            return [...top.querySelectorAll(':scope > [x-sortable-item]')].map((item) => ({
                key: item.getAttribute('x-sortable-item'),
                children: [...item.querySelectorAll(':scope > [x-sortable] > [x-sortable-item]')].map((child) => child.getAttribute('x-sortable-item')),
            }))
        },

        onEnd(event, location) {
            if (!event.item) {
                return
            }

            if (event.from === event.to && event.oldDraggableIndex === event.newDraggableIndex) {
                return
            }

            this.$wire.applyStructure(location, this.structure(event.currentTarget ?? this.$root.querySelector('[data-testid="menu-tree"]')))
        },

        // After a button moved something the tree is re-created; find the same entry and the same button
        // (or, when that button is no longer available, the first one that is).
        focusRow({ key, action }) {
            setTimeout(() => {
                const row = this.$root.querySelector(`[data-node="${CSS.escape(key)}"]`)

                if (!row) {
                    return
                }

                const buttons = row.querySelector(':scope > .me-row')
                const wanted = buttons?.querySelector(`[data-action="${action}"]:not([disabled])`)
                const target = wanted ?? buttons?.querySelector('[data-action]:not([disabled])')

                target?.focus()
            }, 120)
        },

        focusSearch() {
            setTimeout(() => this.$refs.search?.focus(), 60)
        },

        warnBeforeLeaving(event) {
            if (this.$wire.dirty) {
                event.preventDefault()
                event.returnValue = ''
            }
        },
    }
}
