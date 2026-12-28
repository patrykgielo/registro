{{--
    The inquiry form, one source for the product modal and the "Zapytaj o sprzęt" block.
    Behaviour: resources/js/inquiry-form.js. Attributes land on the root, so a caller can call reset() on an event.

    action          endpoint; method="post" keeps the fields out of the URL if the script never ran
    titleId         id of the visible (or screen-reader) title naming the form
    productGroups   category name => [id => name]; empty = no equipment field
    successPhone    shown with the confirmation (and without JavaScript), linked to successPhoneHref
    sendAnother     offers a second message after the confirmation
--}}
@props([
    'action',
    'titleId',
    'messageRequired' => false,
    'productGroups' => [],
    'successPhone' => null,
    'successPhoneHref' => null,
    'sendAnother' => false,
])

@php
    // Several forms can share a page (modal, two blocks): no id may repeat
    $uid = 'inquiry-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(8)).'-';
    $privacyPath = app(\App\Support\Cms\LegalLinks::class)->privacyPath(request()->attributes->get('tenant'));
    $today = today()->toDateString();

    $config = [
        'prefix' => $uid,
        'form_token' => app(\App\Support\Inquiries\InquiryFormGuard::class)->token(),
        'messages' => [
            'checkFields' => __('services.inquiry.check_fields'),
            'reload' => __('services.inquiry.reload'),
            'generic' => __('services.show.error_generic'),
            'network' => __('services.inquiry.network_error'),
        ],
    ];

    // 16px on phones, or iOS zooms into the field. Border 3:1 on white (WCAG 1.4.11).
    $control = 'block w-full min-w-0 min-h-11 rounded-xl border border-text-muted/80 bg-surface-raised px-3.5 py-2.5 text-base sm:text-sm text-text-primary placeholder:text-text-muted aria-invalid:border-error focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 transition-shadow motion-reduce:transition-none';
    $label = 'mb-1.5 block text-sm font-medium text-text-primary';
    $fieldError = 'mt-1 text-sm text-badge-error';
@endphp

<div {{ $attributes }} x-data="inquiryForm(@js($config))">
    {{-- Success --}}
    <div
        x-ref="success"
        x-show="success"
        x-cloak
        tabindex="-1"
        role="status"
        class="rounded-xl border border-success/20 bg-success/5 p-4 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
    >
        <p class="font-medium text-text-primary">{{ __('services.show.inquiry_thanks') }}</p>
        @if(filled($successPhone))
            <p class="mt-1 text-text-secondary">
                {{ __('services.inquiry.call_us') }}
                <a href="{{ $successPhoneHref }}" class="inline-flex min-h-11 items-center font-semibold text-text-primary underline underline-offset-4">{{ $successPhone }}</a>
            </p>
        @endif
    </div>

    @if($sendAnother)
        <button
            type="button"
            x-show="success"
            x-cloak
            @click="sendAnother()"
            class="mt-3 inline-flex min-h-11 w-full cursor-pointer items-center justify-center rounded-xl border border-border-strong bg-surface-raised px-4 py-2.5 text-sm font-medium text-text-primary transition-colors duration-200 ease-out hover:bg-surface-sunken focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand motion-reduce:transition-none"
        >
            {{ __('services.inquiry.send_another') }}
        </button>
    @endif

    <form
        x-ref="form"
        x-show="!success"
        method="post"
        action="{{ $action }}"
        @submit.prevent="submit()"
        novalidate
        class="@container space-y-4"
        aria-labelledby="{{ $titleId }}"
    >
        {{-- Pairs follow the form's own width: the modal is too narrow for them, dates excepted --}}
        <div class="grid grid-cols-1 gap-x-3 gap-y-4 @sm:grid-cols-2">
            <div class="col-span-full @lg:col-span-1">
                <label for="{{ $uid }}name" class="{{ $label }}">
                    {{ __('services.show.full_name') }} <span class="text-badge-error" aria-hidden="true">*</span>
                </label>
                <input id="{{ $uid }}name" name="name" type="text" x-model="values.name" required aria-required="true"
                       maxlength="100" autocomplete="name" placeholder="{{ __('services.show.full_name_placeholder') }}"
                       :aria-invalid="errors.name ? 'true' : 'false'" aria-describedby="{{ $uid }}name-error" class="{{ $control }}">
                <p id="{{ $uid }}name-error" x-show="errors.name" x-text="errors.name" x-cloak class="{{ $fieldError }}"></p>
            </div>

            <div class="col-span-full @lg:col-span-1">
                <label for="{{ $uid }}email" class="{{ $label }}">
                    {{ __('services.show.email') }} <span class="text-badge-error" aria-hidden="true">*</span>
                </label>
                <input id="{{ $uid }}email" name="email" type="email" x-model="values.email" required aria-required="true"
                       maxlength="255" autocomplete="email" placeholder="{{ __('services.show.email_placeholder') }}"
                       :aria-invalid="errors.email ? 'true' : 'false'" aria-describedby="{{ $uid }}email-error" class="{{ $control }}">
                <p id="{{ $uid }}email-error" x-show="errors.email" x-text="errors.email" x-cloak class="{{ $fieldError }}"></p>
            </div>

            <div class="{{ empty($productGroups) ? 'col-span-full' : 'col-span-full @lg:col-span-1' }}">
                <label for="{{ $uid }}phone" class="{{ $label }}">{{ __('services.inquiry.phone_optional') }}</label>
                <input id="{{ $uid }}phone" name="phone" type="tel" x-model="values.phone" maxlength="20" autocomplete="tel"
                       placeholder="+48 600 000 000"
                       :aria-invalid="errors.phone ? 'true' : 'false'" aria-describedby="{{ $uid }}phone-error" class="{{ $control }}">
                <p id="{{ $uid }}phone-error" x-show="errors.phone" x-text="errors.phone" x-cloak class="{{ $fieldError }}"></p>
            </div>

            @if(!empty($productGroups))
                <div class="col-span-full @lg:col-span-1">
                    <label for="{{ $uid }}service_id" class="{{ $label }}">{{ __('services.inquiry.equipment') }}</label>
                    <select id="{{ $uid }}service_id" name="service_id" x-model="values.service_id"
                            :aria-invalid="errors.service_id ? 'true' : 'false'" aria-describedby="{{ $uid }}service_id-error" class="{{ $control }} cursor-pointer">
                        <option value="">{{ __('services.inquiry.any_equipment') }}</option>
                        @foreach($productGroups as $category => $products)
                            <optgroup label="{{ $category }}">
                                @foreach($products as $id => $productName)
                                    <option value="{{ $id }}">{{ $productName }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <p id="{{ $uid }}service_id-error" x-show="errors.service_id" x-text="errors.service_id" x-cloak class="{{ $fieldError }}"></p>
                </div>
            @endif

            @foreach(['date_from' => __('services.inquiry.date_from'), 'date_to' => __('services.inquiry.date_to')] as $date => $dateLabel)
                <div class="min-w-0">
                    <label for="{{ $uid.$date }}" class="{{ $label }}">{{ $dateLabel }}</label>
                    <input id="{{ $uid.$date }}" name="{{ $date }}" type="date" x-model="values.{{ $date }}" min="{{ $today }}"
                           :aria-invalid="errors.{{ $date }} ? 'true' : 'false'" aria-describedby="{{ $uid.$date }}-error" class="{{ $control }}">
                    <p id="{{ $uid.$date }}-error" x-show="errors.{{ $date }}" x-text="errors.{{ $date }}" x-cloak class="{{ $fieldError }}"></p>
                </div>
            @endforeach
        </div>

        <div>
            <label for="{{ $uid }}message" class="{{ $label }}">
                {{ __('services.show.message') }}
                @if($messageRequired)
                    <span class="text-badge-error" aria-hidden="true">*</span>
                @endif
            </label>
            <textarea id="{{ $uid }}message" name="message" x-model="values.message" rows="3" maxlength="1000"
                      @if($messageRequired) required aria-required="true" @endif
                      placeholder="{{ __('services.show.message_placeholder') }}"
                      :aria-invalid="errors.message ? 'true' : 'false'" aria-describedby="{{ $uid }}message-error" class="{{ $control }} resize-y"></textarea>
            <p id="{{ $uid }}message-error" x-show="errors.message" x-text="errors.message" x-cloak class="{{ $fieldError }}"></p>
        </div>

        {{-- Honeypot: people never see or reach it --}}
        <div class="sr-only" aria-hidden="true">
            <label for="{{ $uid }}confirm">{{ __('services.inquiry.leave_empty') }}</label>
            <input id="{{ $uid }}confirm" type="text" x-model="values.contact_confirm_url" tabindex="-1" autocomplete="off">
        </div>

        <p class="text-xs text-text-secondary">
            {{ __('services.inquiry.privacy_notice') }}
            @if($privacyPath)
                <a href="{{ $privacyPath }}" target="_blank" rel="noopener" class="text-text-primary underline underline-offset-2">{{ __('services.inquiry.privacy_link') }}</a>
            @endif
        </p>

        <div x-show="error" x-text="error" x-cloak role="alert" class="text-sm text-badge-error"></div>

        <noscript>
            <p class="text-sm text-text-secondary">
                {{ __('services.inquiry.needs_javascript') }}
                @if(filled($successPhone))
                    {{ __('services.inquiry.call_us') }}
                    <a href="{{ $successPhoneHref }}" class="inline-flex min-h-11 items-center font-semibold text-text-primary underline underline-offset-4">{{ $successPhone }}</a>
                @endif
            </p>
        </noscript>

        {{-- Disabled until Alpine runs: a plain post would end on a 419 page and lose the text --}}
        <button
            type="submit"
            disabled
            :disabled="loading"
            :aria-busy="loading"
            class="inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-xl bg-(--brand-fill,var(--color-brand)) px-6 py-3 text-base font-medium text-(--brand-on-fill,var(--color-text-inverse)) transition duration-200 ease-out hover:brightness-90 active:scale-[0.98] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 motion-reduce:transition-none motion-reduce:active:scale-100"
        >
            <span x-show="!loading">{{ __('services.show.send_inquiry') }}</span>
            <span x-show="loading" x-cloak class="flex items-center gap-2">
                <svg class="h-4 w-4 animate-spin motion-reduce:animate-none" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
                {{ __('services.show.sending') }}
            </span>
        </button>
    </form>
</div>
