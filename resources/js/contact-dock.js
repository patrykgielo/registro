/*
 * The phone's contact dock (<x-nav.contact-dock>): "Zapytaj" opens the page's dialog or leads to its inquiry block.
 */
export function contactDock() {
    return {
        openDialog(button) {
            // Safari does not focus a tapped button, and the focus trap returns to whatever had the focus
            button.focus({ preventScroll: true });
            this.$dispatch('open-inquiry-modal');
        },

        toForm(id) {
            const block = document.getElementById(id);

            if (!block) {
                return;
            }

            const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            block.scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' });

            // First field on screen; after a sent message the form is hidden and the confirmation takes the focus.
            // Synchronous, or a phone would not open the keyboard.
            [...block.querySelectorAll('[role="status"], input:not([tabindex="-1"]), select, textarea')]
                .find((element) => element.offsetParent !== null)
                ?.focus({ preventScroll: true });
        },
    };
}
