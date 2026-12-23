@extends('layouts.app')

@section('content')

{{-- Hero --}}
<x-layout.section spacing="lg" class="bg-surface-sunken">
    <div class="max-w-3xl mx-auto text-center">
        <h1 class="text-4xl md:text-5xl font-bold text-text-primary tracking-tight mb-4">
            {{ __('services.index.title') }}
        </h1>
        <p class="text-lg md:text-xl text-text-secondary mb-8">
            {{ __('services.index.subtitle') }}
        </p>

        @auth
            @if($bookingEnabled)
                <x-ui.button href="{{ route('booking.step', ['step' => 1]) }}" size="lg" icon-right="arrow-right">
                    {{ __('services.index.book') }}
                </x-ui.button>
            @endif
        @else
            <div class="flex flex-col sm:flex-row gap-3 justify-center">
                @if($registrationEnabled)
                    <x-ui.button href="{{ route('customer.register') }}" size="lg">{{ __('services.index.get_started') }}</x-ui.button>
                @endif
                <x-ui.button variant="secondary" href="{{ route('login') }}" size="lg">{{ __('services.index.login') }}</x-ui.button>
            </div>
        @endauth
    </div>
</x-layout.section>

{{-- Services Grid --}}
<x-layout.section>
    @if($services->count() > 0)
        <x-product-grid :services="$services" :availability="$locationAvailability" heading-level="h2" :animate="80" />
    @else
        <div class="max-w-md mx-auto text-center py-16">
            <x-heroicon-o-cube class="h-16 w-16 text-text-muted mx-auto mb-4" />
            <h3 class="text-xl font-semibold text-text-primary mb-2">{{ __('services.index.empty_title') }}</h3>
            <p class="text-text-secondary">{{ __('services.index.empty_text') }}</p>
        </div>
    @endif

    @if($services->hasPages())
        <div class="mt-12 flex justify-center">
            {{ $services->links() }}
        </div>
    @endif
</x-layout.section>

{{-- CTA --}}
<x-layout.section dark>
    <div class="max-w-2xl mx-auto text-center">
        <h2 class="text-3xl font-bold text-dark-text mb-4">{{ __('services.index.cta_title') }}</h2>
        <p class="text-dark-text-muted text-lg mb-8">
            @if($bookingEnabled)
                {{ __('services.index.cta_book') }}
            @else
                {{ __('services.index.cta_contact') }}
            @endif
        </p>
        @auth
            @if($bookingEnabled)
                <x-ui.button href="{{ route('booking.step', ['step' => 1]) }}" size="lg" icon-right="arrow-right" class="bg-surface-raised text-text-primary hover:bg-surface">
                    {{ __('services.index.book_now') }}
                </x-ui.button>
            @endif
        @else
            <div class="flex flex-col sm:flex-row gap-3 justify-center">
                @if($registrationEnabled)
                    <x-ui.button href="{{ route('customer.register') }}" size="lg" class="bg-surface-raised text-text-primary hover:bg-surface">{{ __('services.index.sign_up') }}</x-ui.button>
                @endif
                <x-ui.button variant="ghost" href="{{ route('login') }}" size="lg" class="text-dark-text hover:text-dark-text">{{ __('services.index.have_account') }}</x-ui.button>
            </div>
        @endauth
    </div>
</x-layout.section>

@endsection
