@props([
    'contact' => [],
])

@inject('navigation', 'App\Services\NavigationService')

@php
    $isTenantDomain = !is_null(request()->attributes->get('tenant'));
    $brandName = app(\App\Support\Settings\SettingsManager::class)->brandName();

    // contact.address was never a real setting key (Contact tab writes
    // address_line/city/postal_code — see SystemSettings.php) so it never
    // rendered even for a tenant who filled the form in. Assemble it here
    // from the keys that actually exist.
    $phone = $contact['phone'] ?? null;
    // The field may hold two numbers: the link dials the first, the text stays as typed
    $phoneHref = $phone ? \App\Support\Storefront\ContactDetails::dialHref((string) $phone) : null;
    $email = $contact['email'] ?? null;
    $cityLine = trim(collect([$contact['postal_code'] ?? null, $contact['city'] ?? null])->filter()->implode(' '));
    $address = collect([$contact['address_line'] ?? null, $cityLine ?: null])->filter()->implode(', ') ?: null;
    $hasContact = (bool) ($phone || $email || $address);

    // The footer menu is a tree: a top-level entry with children is a column of its own, links without
    // children share one (see NavigationService::footerColumns()).
    $footerColumns = $navigation->footerColumns($navigation->getMenuTree('footer'), __('storefront.footer.navigation'));
    $hasFooterNav = $footerColumns !== [];
    $multiColumnNav = count($footerColumns) > 1;

    // A column with an empty body under a heading reads as broken, not
    // minimal — render only the columns that have content, and resize the
    // grid so the remaining ones don't leave a lopsided gap.
    // Several navigation columns do not fit in one grid cell: they get a full-width row of their own
    // below the brand and contact cells (further down), so only a single column counts here.
    $extraColumns = ($hasFooterNav && ! $multiColumnNav ? 1 : 0) + ($hasContact ? 1 : 0);
    $gridColsClass = match ($extraColumns) {
        2 => 'md:grid-cols-4',
        1 => 'md:grid-cols-2',
        default => 'md:grid-cols-1',
    };
    $brandColSpanClass = $extraColumns === 2 ? 'md:col-span-2' : '';

    // Privacy policy / terms: only the current tenant's chosen, publicly reachable pages.
    $tenant = request()->attributes->get('tenant');
    $legalLinks = $tenant instanceof \App\Models\Organization
        ? app(\App\Support\Cms\LegalLinks::class)->footer($tenant)
        : [];
@endphp

<footer class="bg-dark-bg text-dark-text mt-auto">
    <x-layout.container>
        <div class="py-16">
            <div class="grid grid-cols-1 {{ $gridColsClass }} gap-12">

                {{-- Brand --}}
                <div class="{{ $brandColSpanClass }}">
                    <h3 class="text-lg font-semibold mb-4">{{ $brandName }}</h3>
                    @unless($isTenantDomain)
                        <p class="text-dark-text-muted text-sm leading-relaxed max-w-md">
                            {{ __('storefront.footer.tagline') }}
                        </p>
                    @endunless
                </div>

                {{-- Navigation: one column --}}
                @if($hasFooterNav && ! $multiColumnNav)
                <div>
                    <x-navigation.footer-columns :columns="$footerColumns" />
                </div>
                @endif

                {{-- Contact --}}
                @if($hasContact)
                <div>
                    <h4 class="text-sm font-semibold uppercase tracking-wider text-dark-text-muted mb-4">{{ __('storefront.footer.contact') }}</h4>
                    <div class="space-y-3 text-sm">
                        @if($phone && $phoneHref)
                            <a href="{{ $phoneHref }}" class="flex items-center gap-2 text-dark-text-muted hover:text-dark-text transition-colors">
                                <x-heroicon-m-phone class="h-4 w-4 shrink-0" />
                                {{ $phone }}
                            </a>
                        @elseif($phone)
                            <p class="flex items-center gap-2 text-dark-text-muted">
                                <x-heroicon-m-phone class="h-4 w-4 shrink-0" />
                                {{ $phone }}
                            </p>
                        @endif
                        @if($email)
                            <a href="mailto:{{ $email }}" class="flex items-center gap-2 text-dark-text-muted hover:text-dark-text transition-colors">
                                <x-heroicon-m-envelope class="h-4 w-4 shrink-0" />
                                {{ $email }}
                            </a>
                        @endif
                        @if($address)
                            <p class="flex items-start gap-2 text-dark-text-muted">
                                <x-heroicon-m-map-pin class="h-4 w-4 shrink-0 mt-0.5" />
                                {{ $address }}
                            </p>
                        @endif
                    </div>
                </div>
                @endif

                {{-- Navigation: several columns, one full-width row --}}
                @if($multiColumnNav)
                <div class="md:col-span-full">
                    <x-navigation.footer-columns :columns="$footerColumns" />
                </div>
                @endif
            </div>
        </div>

        {{-- Bottom bar --}}
        <div class="border-t border-white/10 py-6 flex flex-col md:flex-row items-center justify-between gap-4">
            <p class="text-sm text-dark-text-muted">
                {!! __('storefront.footer.rights', ['year' => date('Y'), 'brand' => e($brandName)]) !!}
            </p>
            @if($legalLinks !== [])
                <div class="flex items-center gap-6 text-sm">
                    @foreach($legalLinks as $link)
                        <a href="{{ $link['href'] }}" class="text-dark-text-muted hover:text-dark-text transition-colors">{{ $link['label'] }}</a>
                    @endforeach
                </div>
            @endif
        </div>
    </x-layout.container>
</footer>
