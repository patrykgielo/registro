/*
 * [data-sticky-follow]: a sticky column that can be taller than the screen (the pricing card on the product page).
 * The element keeps `position: sticky` and its CSS `top` under the header, which is all it has without JS. Its parent
 * must be taller than it, or there is nowhere to travel.
 *
 * From lg, when it does not fit under the header, an inline `top` follows the scroll: down until the bottom edge is
 * 1rem above the viewport's, up until the top is back under the header. Keyboard focus needs nothing extra: the browser
 * scrolls the page to the focused control and the card moves with it.
 *
 * In print the element is `print:static` (in the view), so the inline `top` left by the script has no effect.
 */
const wide = window.matchMedia('(min-width: 64rem)'); // Tailwind's lg

function follow(element) {
    let top = null; // null = it fits, the CSS alone places it
    let highest = 0; // the CSS `top`
    let lowest = 0; // the `top` that puts the bottom edge 1rem above the viewport's
    let scrolled = 0;
    let furthest = 0; // the last scroll position inside the page
    let observer = null;
    let pageObserver = null;

    const move = (wanted) => {
        const next = Math.min(highest, Math.max(lowest, wanted));

        if (next !== top) {
            top = next;
            element.style.top = `${next}px`;
        }
    };

    const readScrollRange = () => {
        const page = document.documentElement;
        furthest = page.scrollHeight - page.clientHeight;
    };

    // Elastic overscroll (Safari) reports positions outside the page
    const position = () => Math.min(furthest, Math.max(0, window.scrollY));

    // Sizes are read here and in readScrollRange() only, never while scrolling
    const measure = () => {
        const previous = top;
        const wasAtTop = previous === null || previous >= highest;
        const wasAtBottom = !wasAtTop && previous <= lowest;
        readScrollRange();

        // Back to the CSS value: it knows the header's height (--header-offset in app.css)
        element.style.top = '';
        top = null;
        highest = parseFloat(getComputedStyle(element).top);
        const gap = parseFloat(getComputedStyle(document.documentElement).fontSize); // 1rem
        lowest = document.documentElement.clientHeight - element.offsetHeight - gap;

        if (lowest < highest) {
            // Resting on the bottom edge, it stays there as it grows: the calendar below the new price breakdown
            // does not move away from under the pointer
            move(wasAtTop ? highest : wasAtBottom ? lowest : previous);
        }
    };

    const onScroll = () => {
        const delta = position() - scrolled;
        scrolled += delta;

        if (top !== null) {
            move(top - delta);
        }
    };

    const start = () => {
        readScrollRange();
        scrolled = position();
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', measure);
        observer = new ResizeObserver(measure);
        observer.observe(element); // calls measure() straight away, then on every change of height
        // The page can grow or shrink while the card does not (late images, opened sections)
        pageObserver = new ResizeObserver(readScrollRange);
        pageObserver.observe(document.body);
    };

    const stop = () => {
        window.removeEventListener('scroll', onScroll);
        window.removeEventListener('resize', measure);
        observer?.disconnect();
        pageObserver?.disconnect();
        top = null;
        element.style.top = '';
    };

    wide.addEventListener('change', () => (wide.matches ? start() : stop()));

    if (wide.matches) {
        start();
    }
}

document.querySelectorAll('[data-sticky-follow]').forEach(follow);
