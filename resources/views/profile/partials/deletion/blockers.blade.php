{{--
    Why the account cannot be deleted yet, and how to reach the rental company.
    $deletion: see pages/security. $level: heading tag (h2 or h3).
--}}
@php
    $phone = trim((string) ($deletion['contact']['phone'] ?? ''));
    $email = trim((string) ($deletion['contact']['email'] ?? ''));
@endphp

<div class="space-y-4">
    <div class="rounded-lg border border-yellow-200 bg-yellow-50 p-4 text-yellow-800">
        <{{ $level }} class="font-semibold mb-1">{{ __('profile.deletion.blocked.heading') }}</{{ $level }}>
        <p class="text-sm">{{ __('profile.deletion.blocked.intro') }}</p>
        <ul class="mt-2 list-disc pl-5 space-y-1 text-sm">
            @foreach($deletion['blockers'] as $blocker)
                <li class="break-words">
                    @if(! empty($blocker['url']))
                        <a href="{{ $blocker['url'] }}"
                           class="block min-h-11 py-3 font-medium underline underline-offset-2 rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-yellow-800">{{ $blocker['label'] }}</a>
                    @else
                        {{ $blocker['label'] }}
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    <div class="text-sm text-gray-700">
        <{{ $level }} class="font-semibold text-gray-800 mb-1">{{ __('profile.deletion.blocked.contact_heading') }}</{{ $level }}>
        @if($phone !== '')
            <a href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}"
               class="flex min-h-11 flex-wrap items-center gap-x-1 rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">
                <span>{{ __('profile.deletion.blocked.phone') }}</span>
                <span class="min-w-0 break-words font-medium text-gray-900 underline underline-offset-2">{{ $phone }}</span>
            </a>
        @endif
        @if($email !== '')
            <a href="mailto:{{ $email }}"
               class="flex min-h-11 flex-wrap items-center gap-x-1 rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">
                <span>{{ __('profile.deletion.blocked.email') }}</span>
                <span class="min-w-0 break-words font-medium text-gray-900 underline underline-offset-2">{{ $email }}</span>
            </a>
        @endif
        @if($phone === '' && $email === '')
            <p>{{ __('profile.deletion.blocked.contact_missing') }}</p>
        @endif
    </div>
</div>
