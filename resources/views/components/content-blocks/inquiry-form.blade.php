{{--
    Block "Zapytaj o sprzęt": the inquiry form with the contact card beside it. Everything it prints comes
    from InquiryFormBlock; null = nothing to show. Form and card carry their own light surface, so they read
    on any section background.
--}}
@props(['data' => []])

@php
    $block = \App\Support\Storefront\InquiryFormBlock::fromData($data);
@endphp

@if($block !== null)
    @php
        $uid = 'inquiry-block-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(8));
        // ContactDetails is null without a phone and an e-mail, and gives a ready tel: link
        $contact = $block->showContact ? $block->contact : null;
        $phone = $contact?->phone;
        $phoneHref = $contact?->phoneHref;

        $hours = $contact?->hours ?? [];
        $upcoming = $contact?->upcoming ?? [];
        $titleLevel = filled($block->heading) ? 'h3' : 'h2';

        // The contact dock's "Zapytaj" leads to the first block of the page instead of opening a dialog
        if (! request()->attributes->has('storefront.inquiry_block')) {
            request()->attributes->set('storefront.inquiry_block', $uid.'-form');
        }
    @endphp

    <x-blocks.partials.section-wrapper :data="$block->tone->data" class="inquiry-section">
        <x-blocks.partials.section-heading
            :heading="$block->heading"
            :subheading="$block->subheading"
            :heading-class="$block->tone->contrastHeadingClass().' break-words max-sm:text-[length:clamp(2rem,10vw,3rem)]'"
            :subheading-class="$block->tone->contrastSubheadingClass().' break-words'"
            :surface="$block->tone->textSurface"
        />

        {{-- Columns follow the block's width, not the screen's: posts print it in a narrow column --}}
        <div class="not-prose @container">
            <div @class([
                'mx-auto grid grid-cols-1 gap-4',
                'max-w-5xl @3xl:grid-cols-[minmax(0,1fr)_20rem] @3xl:items-start @3xl:gap-6' => $contact !== null,
                'max-w-[680px]' => $contact === null,
            ])>
                <div id="{{ $uid }}-form" class="min-w-0 rounded-2xl border border-border bg-surface-raised p-5 text-left text-text-primary shadow-sm sm:p-8">
                    <{{ $titleLevel }} id="{{ $uid }}-form-title" class="sr-only">{{ __('services.inquiry.form_title') }}</{{ $titleLevel }}>

                    <x-inquiry.form
                        :action="route('inquiry.store')"
                        :title-id="$uid.'-form-title'"
                        :product-groups="$block->productGroups"
                        :message-required="true"
                        :success-phone="$phone"
                        :success-phone-href="$phoneHref"
                        :send-another="true"
                    />
                </div>

                @if($contact !== null)
                    <aside class="min-w-0 rounded-2xl border border-border bg-surface-raised p-6 text-left text-text-primary shadow-sm [overflow-wrap:anywhere]" aria-labelledby="{{ $uid }}-contact-title">
                        <{{ $titleLevel }} id="{{ $uid }}-contact-title" class="text-base font-semibold text-text-primary">
                            {{ $phone !== null ? __('services.inquiry.card_call') : __('services.inquiry.card_contact') }}
                        </{{ $titleLevel }}>

                        @if($phone !== null)
                            <a href="{{ $phoneHref }}" class="mt-1 inline-flex min-h-11 items-center rounded-lg text-2xl font-bold tracking-tight text-(--brand-ink,var(--color-brand)) underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">{{ $phone }}</a>
                        @endif

                        @if(filled($contact->branchName) || filled($contact->address))
                            <address class="mt-3 text-sm not-italic">
                                @if(filled($contact->branchName))
                                    <span class="block font-medium text-text-primary">{{ $contact->branchName }}</span>
                                @endif
                                @if(filled($contact->address))
                                    <span class="block text-text-secondary">{{ $contact->address }}</span>
                                @endif
                            </address>
                        @endif

                        {{-- Above the weekly list: on a holiday the list alone would contradict the bar --}}
                        @if(filled($contact->today))
                            <p class="mt-4 flex items-start gap-2 border-t border-border pt-4 text-sm font-semibold text-text-primary">
                                <x-heroicon-m-clock class="mt-0.5 h-4 w-4 shrink-0 text-text-muted" aria-hidden="true" />
                                <span class="min-w-0">{{ $contact->today }}</span>
                            </p>
                        @endif

                        @if($hours !== [])
                            <p class="sr-only">{{ __('services.inquiry.hours') }}</p>
                            <dl @class(['space-y-1.5 text-sm', 'mt-2' => filled($contact->today), 'mt-4 border-t border-border pt-4' => blank($contact->today)])>
                                @foreach($hours as $row)
                                    <div class="flex flex-wrap justify-between gap-x-3">
                                        <dt class="min-w-0 text-text-secondary">{{ $row['label'] }}</dt>
                                        <dd class="min-w-0 font-medium text-text-primary">{{ $row['hours'] }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        @endif

                        <x-storefront.opening-exceptions :upcoming="$upcoming" class="mt-3 text-sm" />

                        @if(filled($contact->note))
                            <p class="mt-3 whitespace-pre-line text-sm text-text-secondary">{{ $contact->note }}</p>
                        @endif

                        @if(filled($contact->email))
                            <div class="mt-4 border-t border-border pt-2">
                                <a href="{{ \App\Support\Storefront\ContactDetails::mailHref($contact->email) }}" class="inline-flex min-h-11 max-w-full items-center rounded-lg text-sm font-medium text-text-primary underline underline-offset-4 hover:text-(--brand-ink,var(--color-brand)) focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">{{ $contact->email }}</a>
                            </div>
                        @endif
                    </aside>
                @endif
            </div>
        </div>
    </x-blocks.partials.section-wrapper>
@endif
