/*
 * The section library (resources/views/filament/sections/library.blade.php) and the reveal of a section
 * that was just added from it (App\Filament\Forms\Components\SectionBuilder dispatches `section-added`).
 */

// Same folding as SectionPreset::searchText(): lower case, no Polish diacritics. NFD does not split "ł".
const fold = (text) => text.toLocaleLowerCase('pl').replace(/ł/g, 'l').normalize('NFD').replace(/[\u0300-\u036f]/g, '')

export const sectionLibrary = () => ({
    query: '',

    cards: [],

    init() {
        this.cards = Array.from(this.$root.querySelectorAll('[data-search]'), (card) => card.dataset.search)

        // Not on a touch screen: the keyboard would cover the cards. The delay lets the slide-over appear.
        if (!window.matchMedia('(pointer: coarse)').matches) {
            setTimeout(() => this.$refs.search?.focus({ preventScroll: true }), 150)
        }
    },

    matches(searchText) {
        return fold(this.query).split(/\s+/).filter(Boolean).every((word) => searchText.includes(word))
    },

    hasMatch(searchTexts) {
        return searchTexts.some((searchText) => this.matches(searchText))
    },

    get total() {
        return this.cards.filter((searchText) => this.matches(searchText)).length
    },

    reset() {
        this.query = ''
        this.$refs.search.focus({ preventScroll: true })
    },

    jump(group) {
        const target = this.$refs.body.querySelector(`[data-group="${group}"]`)

        if (!target) {
            return
        }

        this.$refs.body.scrollTop += target.getBoundingClientRect().top - this.$refs.body.getBoundingClientRect().top
        target.querySelector('button')?.focus({ preventScroll: true })
    },
})

const firstField = (item) =>
    Array.from(
        item.querySelectorAll(
            '.fi-fo-builder-item-content :is(input:not([type="hidden"], [type="file"], [type="checkbox"], [type="radio"]), textarea, select, [contenteditable="true"])',
        ),
    ).find((field) => field.offsetParent !== null)

// Rich editors and selects load late, so look a few times before giving up.
const focusFirstField = (item, attempts) => {
    const field = firstField(item)

    if (field) {
        field.focus({ preventScroll: true })
    } else if (attempts > 0) {
        setTimeout(() => focusFirstField(item, attempts - 1), 100)
    }
}

const reveal = ({ builder, statePath, item }, attempts = 30) => {
    const element = document.getElementById(builder)?.querySelector(`li[x-sortable-item="${CSS.escape(item)}"]`)

    if (!element) {
        if (attempts > 0) {
            setTimeout(() => reveal({ builder, statePath, item }, attempts - 1), 100)
        }

        return
    }

    // After the slide-over has closed and put the focus back on the button that opened it.
    setTimeout(() => {
        window.dispatchEvent(new CustomEvent('builder-collapse', { detail: statePath }))
        element.dispatchEvent(new CustomEvent('expand'))

        setTimeout(() => {
            const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches

            element.scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' })
            focusFirstField(element, 20)
        }, 100)
    }, 350)
}

// "Rozwiń" and "Zwiń" are two buttons on one spot and only one is visible, so the pressed one disappears.
// Focus moves to the one that took its place. Capture phase: Filament stops the click on its way up.
const keepFocusOnToggle = (event) => {
    const button = event.target.closest?.('.sb .fi-fo-builder-item-header-collapsible-actions button')

    if (!button || document.activeElement !== button) {
        return
    }

    const item = button.closest('.fi-fo-builder-item')

    setTimeout(() => {
        const side = item.classList.contains('fi-collapsed') ? 'expand' : 'collapse'

        item.querySelector(`:scope > .fi-fo-builder-item-header .fi-fo-builder-item-header-${side}-action button`)?.focus({ preventScroll: true })
    })
}

export const registerSectionList = () => {
    window.addEventListener('section-added', (event) => reveal(event.detail))
    document.addEventListener('click', keepFocusOnToggle, true)
}
