// Link field (offer phase 2, 2.7): search with grouped suggestions, pick, "use my own address".
// The three server calls are exposed methods of App\Filament\Forms\Components\LinkTargetField.
// Registered in resources/js/filament-admin.js; markup in views/filament/forms/components/link-target.blade.php.

export function linkTarget({ componentKey, idBase, ref, url }) {
    return {
        componentKey,
        idBase,
        ref,
        url,
        changing: false,
        open: false,
        term: '',
        loading: false,
        busy: false,
        groups: [],
        flat: [],
        active: null,
        error: '',
        status: '',
        timer: null,
        requestId: 0,

        init() {
            this.$watch('term', () => {
                this.error = ''
            })
        },

        get hasValue() {
            return Boolean(this.ref) || Boolean(this.url && String(this.url).trim() !== '')
        },

        startChange() {
            this.changing = true
            this.$nextTick(() => {
                this.$refs.input?.focus()
                this.openList()
            })
        },

        // Tab (or a click) moving on to something outside the field closes the list; Escape and a click
        // outside close it too (markup).
        closeOnFocusOut(event) {
            if (!this.$el.contains(event.relatedTarget)) {
                this.open = false
            }
        },

        cancel() {
            if (!this.open && !this.changing) {
                return
            }

            this.open = false
            this.error = ''

            if (this.changing) {
                this.changing = false
                this.term = ''
                this.$nextTick(() => this.$refs.change?.focus())
            }
        },

        onInput() {
            this.open = true
            clearTimeout(this.timer)
            this.timer = setTimeout(() => this.fetchResults(), 220)
        },

        openList() {
            this.open = true

            if (this.groups.length === 0) {
                this.fetchResults()
            }
        },

        async fetchResults() {
            const id = ++this.requestId
            this.loading = true

            try {
                const groups = await this.$wire.callSchemaComponentMethod(this.componentKey, 'getLinkResults', { search: this.term })

                if (id !== this.requestId) {
                    return
                }

                this.groups = Array.isArray(groups) ? groups : []
                this.flat = this.groups.flatMap((group) => group.items)
                this.active = this.flat.length > 0 ? this.flat[0].key : null
                this.status = this.flat.length === 0 ? 'Brak podpowiedzi.' : `Podpowiedzi: ${this.flat.length}.`
            } finally {
                if (id === this.requestId) {
                    this.loading = false
                }
            }
        },

        ownItem() {
            return { key: 'own', own: true }
        },

        entries() {
            return this.term.trim() === '' ? this.flat : [...this.flat, this.ownItem()]
        },

        optionId(item) {
            return `${this.idBase}-opt-${String(item.key).replace(/[^a-z0-9]/gi, '-')}`
        },

        ownId() {
            return `${this.idBase}-opt-own`
        },

        activeId() {
            if (!this.open || this.active === null) {
                return null
            }

            return this.active === 'own' ? this.ownId() : this.optionId({ key: this.active })
        },

        isActive(item) {
            return this.active === item.key
        },

        hover(item) {
            this.active = item.key
        },

        move(step) {
            const entries = this.entries()

            if (entries.length === 0) {
                return
            }

            this.open = true
            const index = entries.findIndex((entry) => entry.key === this.active)
            const next = (index + step + entries.length) % entries.length
            this.active = entries[next].key
            this.$nextTick(() => document.getElementById(this.activeId())?.scrollIntoView({ block: 'nearest' }))
        },

        activate() {
            const entry = this.entries().find((candidate) => candidate.key === this.active)

            if (entry) {
                this.choose(entry)
            } else if (this.term.trim() !== '') {
                this.choose(this.ownItem())
            }
        },

        async choose(item) {
            if (this.busy) {
                return
            }

            this.busy = true
            this.error = ''

            try {
                const result = item.own
                    ? await this.$wire.callSchemaComponentMethod(this.componentKey, 'useOwnAddress', { address: this.term })
                    : await this.$wire.callSchemaComponentMethod(this.componentKey, 'pick', { key: item.key })

                if (result && result.ok === false) {
                    this.error = result.message || 'Nie udało się zapisać wyboru.'

                    return
                }

                this.open = false
                this.term = ''
                this.groups = []
                this.flat = []
                this.changing = false
                this.$nextTick(() => this.$refs.change?.focus())
            } finally {
                this.busy = false
            }
        },
    }
}
