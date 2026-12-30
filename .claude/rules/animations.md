---
paths:
  - "resources/views/**"
  - "resources/css/**"
---

# Animation Rules

## CRITICAL: Movement Only Through `transform` and `opacity`

**Animate movement (position, size, appearing) only with `transform` and `opacity`** — these run at 60fps on the GPU.

**NEVER animate** (causes layout thrashing, <30fps):
`left/right/top/bottom`, `width/height`, `margin/padding`, `font-size`, `border-width`

Colour changes are already handled. `resources/css/app.css` gives every `a, button, input, select, textarea,
[role="button"], [tabindex]` a 200 ms transition of `color`, `background-color`, `border-color`, `box-shadow` and
`opacity`. Do not add `transition-colors` to them.

### TRAP: on a link or a button the Tailwind transition classes do nothing

That global rule sits outside every cascade layer, so it beats the Tailwind utilities. Measured in the browser
2026-12-30: `<button class="transition-transform duration-150">` still reports `transition-property: color,
background-color, border-color, box-shadow, opacity` at `0.2s`; the same classes on a `<div>` work. So
`hover:scale-*`, `active:scale-95` or `hover:-translate-y-1` on a link or a button jumps instead of moving, and
`duration-*` changes nothing there.

To move a link or a button, put the transform on an inner element (`group` on the button, `group-active:` on a
`<span>` inside), or on a wrapper.

## Timing Standards

| Type | Duration | Easing |
|------|----------|--------|
| Button/micro | 100–150ms | `ease-out` |
| Hover state | 150–200ms | `ease-out` |
| Modal open | 200–300ms | `ease-out` or spring |
| Modal close | 150–200ms | `ease-in` |
| Page transition | 300–500ms | `ease-in-out` |
| List stagger | 50ms delay each | `ease-out` |
| Skeleton loader | 1500ms loop | `linear` |

On a link or a button itself the global 200 ms applies (see the trap above). These timings are for inner
elements, wrappers and elements that are not interactive.

## Tailwind Patterns

```html
<!-- Hover lift -->
<div class="transition duration-200 ease-out hover:-translate-y-1 hover:shadow-xl">

<!-- Button feedback: the transform sits on an inner element, see the trap above -->
<button class="group">
  <span class="inline-block transition-transform duration-150 ease-out group-active:scale-95">…</span>
</button>
```

## Alpine.js Transitions

```html
<!-- Fade -->
x-transition:enter="transition ease-out duration-200"
x-transition:enter-start="opacity-0"
x-transition:enter-end="opacity-100 translate-y-0"

<!-- Slide dropdown -->
x-transition:enter-start="opacity-0 -translate-y-2"
x-transition:enter-end="opacity-100 translate-y-0"

<!-- Scale modal -->
x-transition:enter-start="opacity-0 scale-95"
x-transition:enter-end="opacity-100 scale-100"
```

## Reduced Motion (ALWAYS include)

```css
@media (prefers-reduced-motion: reduce) {
  *, *::before, *::after {
    animation-duration: 0.01ms !important;
    transition-duration: 0.01ms !important;
  }
}
```

Tailwind: `<div class="animate-bounce motion-reduce:animate-none">`

## GPU Acceleration (use sparingly)

```css
.gpu { will-change: transform, opacity; }
/* Remove will-change after animation ends to free memory */
```

**Never use** `filter`, `backdrop-filter`, `clip-path` during animation — static elements only.
