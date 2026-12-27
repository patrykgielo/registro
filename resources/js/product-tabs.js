/**
 * Tabs of the "Produkty w zakładkach" block. Plain DOM, so it needs neither Alpine nor Livewire.
 * The server prints every category under its own heading; this turns that list into tabs.
 */
// The bar scrolls sideways on a phone: a tab cut off by its edge is brought in whole
const reveal = (tab) => tab.scrollIntoView({ block: 'nearest', inline: 'nearest' });

function enhance(root) {
    const list = root.querySelector('[role="tablist"]');
    const tabs = [...list.querySelectorAll('[role="tab"]')];
    const panels = tabs.map((tab) => document.getElementById(tab.getAttribute('aria-controls')));

    const select = (index) => {
        tabs.forEach((tab, i) => {
            const selected = i === index;
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
            panels[i].hidden = !selected;
        });
    };

    panels.forEach((panel, i) => {
        panel.setAttribute('role', 'tabpanel');
        panel.setAttribute('aria-labelledby', tabs[i].id);
    });

    list.addEventListener('click', (event) => {
        const index = tabs.indexOf(event.target.closest('[role="tab"]'));
        if (index < 0) return;

        select(index);
        reveal(tabs[index]);
    });

    list.addEventListener('keydown', (event) => {
        const current = tabs.indexOf(event.target);
        const next = { ArrowRight: current + 1, ArrowLeft: current - 1, Home: 0, End: tabs.length - 1 }[event.key];
        // Alt+Left is "back" in the browser, not the previous tab
        if (current < 0 || next === undefined || event.altKey || event.ctrlKey || event.metaKey) return;

        event.preventDefault();
        const index = (next + tabs.length) % tabs.length;
        select(index);
        tabs[index].focus();
        reveal(tabs[index]);
    });

    select(0);
    root.classList.add('product-tabs--ready');
}

document.querySelectorAll('[data-product-tabs]').forEach(enhance);

// Slider (x-product-grid mobile="slider"): on focus the browser may leave a tile half visible, so bring the
// whole tile in. Next frame: the browser's own scroll comes after the focus event.
document.addEventListener('focusin', (event) => {
    const cell = event.target.closest('.product-grid--slider .product-grid__list > *');
    if (!cell || !event.target.matches(':focus-visible')) return;

    requestAnimationFrame(() => {
        const list = cell.parentElement;
        const inset = parseFloat(getComputedStyle(list).paddingLeft);
        const { left, right } = cell.getBoundingClientRect();
        const box = list.getBoundingClientRect();

        if (left < box.left + inset - 1 || right > box.right - inset + 1) {
            list.scrollBy({ left: left - box.left - inset });
        }
    });
});
