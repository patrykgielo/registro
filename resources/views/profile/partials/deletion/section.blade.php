{{-- Account deletion on the security page. $deletion['state']: available | pending | blocked | business. --}}
<div id="usuniecie-konta" class="scroll-mt-4 bg-white rounded-lg shadow-md p-6 border-2 border-red-100">
    <h2 class="text-lg font-semibold text-red-600 mb-4">{{ __('profile.deletion.title') }}</h2>

    {{-- A refused request whose dialog is no longer on the page (the state changed meanwhile). --}}
    @if($deletion['state'] !== 'available' && $errors->deleteAccount->any())
        <p role="alert" class="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $errors->deleteAccount->first() }}</p>
    @endif

    @switch($deletion['state'])
        @case('available')
            <p class="text-gray-600 mb-4">{{ __('profile.deletion.intro') }}</p>

            @include('profile.partials.deletion.facts', ['level' => 'h3', 'sharedAccount' => $deletion['other_companies']])

            <p class="mt-3 text-sm text-gray-700">{{ __('profile.deletion.mail_notice') }}</p>

            <p class="mt-3 text-sm text-gray-600">
                <a href="#pobierz-dane"
                   class="inline-block min-h-11 py-3 font-medium text-(--brand-ink,var(--color-brand)) underline underline-offset-2 rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">{{ __('profile.deletion.download_first') }}</a>
                <span class="block">{{ __('profile.deletion.download_hint') }}</span>
            </p>

            <button type="button" id="delete-account-trigger" aria-haspopup="dialog"
                    x-data x-on:click="$el.focus(); $dispatch('open-delete-account')"
                    class="mt-4 min-h-11 px-4 py-2 bg-red-600 text-white font-medium rounded-lg hover:bg-red-700 active:bg-red-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-700">
                {{ __('profile.deletion.open') }}
            </button>
            @break

        @case('pending')
            <div class="space-y-2 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                <p class="font-medium">{!! __('profile.deletion.pending.sent', ['email' => '<strong class="break-words">'.e($user->email).'</strong>']) !!}</p>
                <p>
                    {{ $deletion['expires_at']
                        ? __('profile.deletion.pending.valid_until', ['date' => $deletion['expires_at']->format('d.m.Y H:i')])
                        : __('profile.deletion.pending.valid_hours') }}
                </p>
                <p>{{ __('profile.deletion.pending.nothing_yet') }}</p>
                <p>{{ __('profile.deletion.pending.resend') }}</p>
            </div>

            @if($deletion['other_companies'])
                <div class="mt-3">@include('profile.partials.deletion.shared-account')</div>
            @endif

            <div class="mt-4">
                @include('profile.partials.deletion.cancel-form', ['label' => __('profile.deletion.pending.cancel')])
            </div>
            @break

        @case('blocked')
            @include('profile.partials.deletion.blockers', ['level' => 'h3'])

            @if($deletion['other_companies'])
                <div class="mt-3">@include('profile.partials.deletion.shared-account')</div>
            @endif
            @break

        @case('business')
            <p class="rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700">{{ __('profile.deletion.business') }}</p>
            @break
    @endswitch

    {{-- A request made before the account became blocked can still be withdrawn. --}}
    @if(in_array($deletion['state'], ['blocked', 'business'], true) && $user->hasPendingDeletion())
        <div class="mt-4 space-y-2">
            <p class="text-sm text-gray-700">{{ __('profile.deletion.pending.still_active') }}</p>
            @include('profile.partials.deletion.cancel-form', ['label' => __('profile.deletion.pending.cancel')])
        </div>
    @endif
</div>
