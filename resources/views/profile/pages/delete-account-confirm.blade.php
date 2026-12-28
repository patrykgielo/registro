@extends('profile.layout')

{{--
    Opened from the link in the email. Viewing it changes nothing (mail scanners open links):
    the account goes only with the POST behind the red button.
--}}
@section('profile-content')
    @php($deletable = ! in_array($deletion['state'], ['blocked', 'business'], true))

    <div class="bg-white rounded-lg shadow-md p-6 border-2 border-red-100">
        <h1 class="text-xl font-semibold text-gray-900 mb-2">{{ __('profile.deletion.confirm_page.title') }}</h1>
        <p class="mb-4 text-gray-700">{!! __('profile.deletion.confirm_page.account', ['email' => '<strong class="break-words">'.e($user->email).'</strong>']) !!}</p>

        @if($errors->deleteAccount->any())
            <p role="alert" class="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $errors->deleteAccount->first() }}</p>
        @endif

        @if($deletion['state'] === 'blocked')
            @include('profile.partials.deletion.blockers', ['level' => 'h2'])
        @elseif($deletion['state'] === 'business')
            <p class="rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700">{{ __('profile.deletion.business') }}</p>
        @else
            @include('profile.partials.deletion.facts', ['level' => 'h2', 'sharedAccount' => $deletion['other_companies']])

            {{-- No `download` attribute: over the limit the route redirects, and that page must be shown, not saved. --}}
            <p class="mt-3 text-sm text-gray-600">
                <a href="{{ route('profile.data.export') }}"
                   class="inline-block min-h-11 py-3 font-medium text-(--brand-ink,var(--color-brand)) underline underline-offset-2 rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">{{ __('profile.deletion.download_first') }}</a>
                <span class="block">{{ __('profile.deletion.download_hint') }}</span>
            </p>
        @endif

        <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:flex-wrap sm:items-center">
            @include('profile.partials.deletion.cancel-form', ['label' => __('profile.deletion.confirm_page.keep')])

            @if($deletable)
                {{-- The button is disabled only by script, so a submit without JavaScript still works. --}}
                <form action="{{ route('profile.delete.perform') }}" method="POST"
                      x-data="{ busy: false }" x-on:submit="busy = true" x-on:pageshow.window="busy = false">
                    @csrf
                    <button type="submit" x-bind:disabled="busy" x-bind:aria-busy="busy"
                            class="min-h-11 w-full sm:w-auto px-6 py-2 bg-red-600 text-white font-medium rounded-lg hover:bg-red-700 active:bg-red-800 disabled:cursor-wait disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-700">
                        {{ __('profile.deletion.confirm_page.submit') }}
                    </button>
                </form>
            @endif
        </div>

        <p class="mt-3">
            <a href="{{ route('profile.security') }}"
               class="inline-block min-h-11 py-3 text-sm text-gray-700 underline underline-offset-2 rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">{{ __('profile.deletion.confirm_page.back') }}</a>
        </p>
    </div>
@endsection
