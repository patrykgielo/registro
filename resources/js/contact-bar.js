/*
 * The contact bar (<x-nav.contact-bar>): the hours panel under its button on a computer, the bottom sheet on a phone,
 * and which branch both of them show. Looking at a branch changes nothing; choosing one is a form submit.
 */
export function contactBar(viewing) {
    return {
        open: false,
        sheet: false,
        viewing,

        init() {
            // Neither may stay open on the other side of the breakpoint: the sheet would keep the page locked
            this.wide = window.matchMedia('(min-width: 48rem)');
            this.onWidth = () => {
                this.open = false;
                this.$dispatch('close-contact-sheet');
            };
            this.wide.addEventListener('change', this.onWidth);
        },

        destroy() {
            this.wide?.removeEventListener('change', this.onWidth);
        },

        // Escape and click outside. The focus goes back to the button unless the click put it somewhere else.
        close() {
            if (!this.open) {
                return;
            }

            const active = document.activeElement;
            const stayed = !active || active === document.body || this.$refs.pop.contains(active);
            this.open = false;

            if (stayed || active === this.$refs.trigger) {
                this.$refs.trigger.focus({ preventScroll: true });
            }
        },

        // Tab out of the panel closes it. No relatedTarget = a click on plain text, handled by "click outside".
        leave(event) {
            if (event.relatedTarget && !event.currentTarget.contains(event.relatedTarget)) {
                this.open = false;
            }
        },

        openSheet(button) {
            // Safari does not focus a tapped button, and the focus trap returns to whatever had the focus
            button.focus({ preventScroll: true });
            this.$dispatch('open-contact-sheet');
        },
    };
}
