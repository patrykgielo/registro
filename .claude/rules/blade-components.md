---
paths:
  - "resources/views/components/**"
  - "resources/views/livewire/**"
---

# Blade Components Rules

## Component Structure

### Anonymous Components
```blade
{{-- resources/views/components/button.blade.php --}}
@props([
    'variant' => 'primary',
    'size' => 'md',
    'disabled' => false,
])

@php
$classes = match($variant) {
    'primary' => 'bg-brand text-text-inverse',
    'secondary' => 'bg-surface-raised text-text-primary',
    default => 'bg-brand text-text-inverse',
};
@endphp

<button {{ $attributes->merge(['class' => $classes]) }} @disabled($disabled)>
    {{ $slot }}
</button>
```

## Livewire Compatibility

Always support Livewire directives:
- `wire:model` - Two-way data binding
- `wire:click` - Action triggers
- `wire:loading` - Loading state management

```blade
<input
    {{ $attributes->whereStartsWith('wire:model') }}
    {{ $attributes->merge(['class' => 'input-base']) }}
    type="text" />
```

## Touch Targets (Mobile-First)

- Minimum touch target: 44x44px (iOS standard)
- Use `min-h-[44px] min-w-[44px]` for interactive elements

## Design Tokens

Reference semantic tokens from `resources/css/design-tokens.css` (`design-system.json` is legacy):
- Colors: `text-text-primary`, `bg-surface`, `bg-brand`, `border-border`
- Spacing: Use Tailwind spacing scale
- Typography: Use configured font families

## SettingsManager — KRYTYCZNE (Blade + PHP)

**NIE ISTNIEJE `settings()` helper ani `app('settings')` alias!**

```blade
{{-- ✅ Blade — pełna FQCN --}}
app(\App\Support\Settings\SettingsManager::class)->vatRate()
app(\App\Support\Settings\SettingsManager::class)->nettoPrice($price)

{{-- ❌ BŁĄD — BindingResolutionException: Target class [settings] does not exist --}}
app('settings')->vatRate()
```

```php
// ✅ PHP (controller, service) — inject lub app()
use App\Support\Settings\SettingsManager;

$settings = app(SettingsManager::class);
$value = $settings->get('checkout.inquiry_email');

// ❌ BŁĄD — Call to undefined function settings()
settings('checkout.inquiry_email')
```

`SettingsManager` rejestrowany wyłącznie jako `app(SettingsManager::class)`. Nie ma helpera `settings()`, nie ma aliasu `'settings'`.

Incydenty 2026-03-31:
- `frontend-ui-architect` użył `app('settings')` w 3 widokach Blade → BindingResolutionException
- `ServiceInquiryController` użył `settings()` helper → Call to undefined function

---

## Kafelek produktu — jeden komponent

Lista produktów (katalog, `/uslugi`, siatka CMS, krok 1 rezerwacji) = `<x-product-grid :services="$services"
:availability="$ids">`. Nie pisz własnego kafelka w widoku (do 2026-12 były dwa i pokazywały różne rzeczy).
**Wyjątek:** „podobne produkty” w `services/show.blade.php` (dwa bloki) mają jeszcze własny markup.

- Dane tylko z `ProductCardData::fromService()`; w Blade ani w karcie **żadnych zapytań** (karta renderuje się raz na
  produkt = N+1). Kategorię dociągnij `with()`, dostępność policz zbiorczo.
- **Slot renderuje się PRZED widokiem komponentu, który go otacza**: wartość policzona w siatce nie dotrze przez
  `@aware` do kart w slocie, tylko atrybuty podane wprost. Dlatego siatka sama renderuje karty z `:services`.
- Nowy styl = case w `ProductCardStyle` + modyfikator w `product-card.css`; nazwę klasy bierz z enuma, nigdy z danych bloku.
- Zdjęcia na białym tle rozpoznaje `CutoutDetector` przy zapisie; nie czytaj plików podczas renderowania.

## price_on_request — WSZYSTKIE miejsca wyświetlania cen

**Flaga `price_on_request=true` musi być obsługiwana w KAŻDYM szablonie wyświetlającym cenę.**

Gdy `$service->price_on_request === true`:
- ❌ NIE wyświetlaj ceny
- ✅ Pokaż "Cena do potwierdzenia" (lub odpowiednik)

Miejsca do sprawdzenia przy każdej nowej lokalizacji cen:

| Plik | Co sprawdzić |
|------|-------------|
| `services/show.blade.php` | Kafelki cenowe + widget koszyka + **dwa bloki podobnych produktów** (własny markup) |
| `App\Support\Storefront\ProductCardData` | Cena na kafelku `x-product-card` |
| `cart/show.blade.php` | (nowy nie wejdzie: `Service::isOrderableOnline()`; przełączony później zostaje z notką „usuń z koszyka") |

**Wzorzec:**
```blade
@if($service->service_type === \App\Enums\ServiceType::ItemRental && $service->price_on_request)
    <span class="...italic">Cena do potwierdzenia</span>
@elseif($service->price_per_day)
    <span ...>{{ number_format($service->price_per_day, 0, ',', ' ') }} zł/dzień</span>
@endif
```

Incydent 2026-03-31: Po naprawieniu `show.blade.php`, kafelki na stronie głównej i liście nadal pokazywały cenę (naprawione w `service-card.blade.php` + `index.blade.php`).

---

## CMS Page Architecture (CRITICAL)

**The homepage (`/`) uses CMS system - there is NO `home.blade.php` file!**

### Routing Flow

```
/ (homepage) → routes/web.php → CMS check:
  ├─ If homepage_page_id set → pages.show (CMS page)
  │   └─ Uses cms/layouts/home.blade.php
  │       └─ Renders content blocks (hero, content_grid, etc.)
  └─ If not set → home-fallback.blade.php (placeholder)
```

### Content Blocks Location

CMS content blocks are in `resources/views/components/content-blocks/`:
- `hero.blade.php` - Hero sections
- `content-grid.blade.php` - Service/post/portfolio grids
- `feature-list.blade.php` - Feature lists
- `cta-banner.blade.php` - CTA sections

### Modifying Homepage Appearance

**CORRECT approaches:**
1. Edit `content-blocks/*.blade.php` components (code changes)
2. Update CMS block settings in admin panel (content changes)
3. Edit `cms/layouts/home.blade.php` (layout structure)

### content-grid Component

The `content-grid` component's dark variant depends on CMS block settings:

```php
$backgroundColor = $data['background_color'] ?? $defaultBg;
$isDark = $backgroundColor === 'dark';
```

For services content type, default is now `'dark'`. For other types (posts, portfolio), default is `'white'`.

### content-grid: id picked by hand ≠ visible (ClickUp 123k99cu26t)

A block that stores ids chosen in the admin must filter at **render** with the scope the item's own public route
already enforces — never `whereIn('id', $ids)` alone. Single definition: `ContentGridResolver::visibleQuery()`
(per-type table; the picker offers everything of the tenant, not-visible ones marked `NOT_VISIBLE_SUFFIX` — editors prepare pages in advance, and Filament's `in` rule needs stored ids among the options): `app/docs/features/content-grid-visibility.md`.
Nothing visible → the block renders **nothing** (no heading, no warning box). Never blanket `is_active`: Post / Portfolio
use `published_at`, Promotion adds a date window, Service depends on `service_type`. A new content type = new arm in
`visibleQuery()` + a case in `ContentGridVisibilityTest`.

### `<x-dynamic-component>`: the name is validated (since Laravel 12.73)

`:component=` must match `/^[\w\-:.]+$/`, otherwise Blade throws `InvalidArgumentException` — a **500 on a public
page**, not a missing icon. We build names from stored data (`'heroicon-o-' . strtolower($feature['icon'])`, rentals,
`components/ios/*`), so any field that feeds an icon name must be a `Select`/`Rule::in()` over Heroicon slugs, never free
text. An empty/unknown slug still fails as before with `SvgNotFound`. Background: `app/docs/features/package-upgrades.md`.

## `@include` w widoku z `@extends` tylko wewnątrz `@section`

Wszystko poza sekcją drukuje się PRZED layoutem, czyli przed `<!DOCTYPE html>`, i przeglądarka przechodzi w tryb zgodności.
Strona wygląda „prawie dobrze”, więc nikt tego nie zgłasza (2026-12-28, okna na stronie Bezpieczeństwo).

## Handler w `onclick` musi istnieć na tej samej stronie

`onclick="openX()"` bez definicji nie daje błędu w testach ani na ekranie, przycisk po prostu nic nie robi. Gdy przycisk
tylko prowadzi pod adres, użyj `<a href>`.

## Tekst z HTML-a edytora

Tekst z HTML-a edytora (karta, meta opis, skrót) bierz z `App\Support\Cms\PlainText::fromHtml($html, $limit)`,
nigdy z gołego `strip_tags()` ani `Str::limit($html)`: pierwsze zostawia encje i skleja akapity, drugie
wypisuje klientowi „<p>…” (karty promocji, 2026-12-30). Wynik to surowy tekst, więc zawsze przez `{{ }}`.
