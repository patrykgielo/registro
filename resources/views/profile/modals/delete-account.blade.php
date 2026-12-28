{{-- Delete Account Modal: asks for the password, then a confirmation link goes out by email. --}}
@php
    $passwordError = $errors->deleteAccount->first('password');
    $confirmationError = $errors->deleteAccount->first('confirmation');
@endphp

@component('profile.modals.dialog', [
    'id' => 'delete-account-dialog',
    'title' => __('profile.deletion.title'),
    'titleClass' => 'text-red-600',
    'triggerId' => 'delete-account-trigger',
    'openEvent' => 'open-delete-account',
    'startOpen' => $errors->deleteAccount->any(),
])
    @include('profile.partials.deletion.facts', ['level' => 'h3', 'sharedAccount' => $deletion['other_companies']])

    <p class="mt-3 mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ __('profile.deletion.mail_notice') }}</p>

    {{-- The button is disabled only by script, so a submit without JavaScript still works. --}}
    <form action="{{ route('profile.delete.request') }}" method="POST"
          x-data="{ busy: false }" x-on:submit="busy = true" x-on:pageshow.window="busy = false">
        @csrf

        <div class="space-y-4">
            {{-- No autofocus until there is an error: it would scroll past what is about to be deleted. --}}
            <div>
                <label for="delete_password" class="block text-sm font-medium text-gray-700 mb-1">
                    {{ __('Twoje hasło (potwierdzenie)') }} <span class="text-red-500" aria-hidden="true">*</span>
                </label>
                <input type="password" name="password" id="delete_password" autocomplete="current-password"
                       class="w-full min-h-11 px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-red-500 focus:border-red-500"
                       @if($passwordError) aria-invalid="true" aria-describedby="delete_password-error" autofocus @endif
                       required>
                @if($passwordError)
                    <p id="delete_password-error" class="mt-1 text-sm text-red-700">{{ $passwordError }}</p>
                @endif
            </div>

            <div>
                <label class="flex min-h-11 items-center gap-3 cursor-pointer">
                    <input type="checkbox" name="confirmation" value="1" id="delete_confirmation"
                           class="h-5 w-5 shrink-0 text-red-600 border-gray-300 rounded focus:ring-red-500"
                           @if($confirmationError) aria-invalid="true" aria-describedby="delete_confirmation-error" @endif
                           @if($confirmationError && ! $passwordError) autofocus @endif
                           required>
                    <span class="text-sm text-gray-700">{{ __('profile.deletion.modal.confirmation') }}</span>
                </label>
                @if($confirmationError)
                    <p id="delete_confirmation-error" class="mt-1 text-sm text-red-700">{{ $confirmationError }}</p>
                @endif
            </div>
        </div>

        <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
            <button type="button" x-on:click="close()"
                    class="min-h-11 px-4 py-2 text-gray-700 font-medium rounded-lg hover:bg-gray-100 focus-visible:outline-2 focus-visible:outline-brand">
                {{ __('Anuluj') }}
            </button>
            <button type="submit" x-bind:disabled="busy" x-bind:aria-busy="busy"
                    class="min-h-11 px-6 py-2 bg-red-600 text-white font-medium rounded-lg hover:bg-red-700 active:bg-red-800 disabled:cursor-wait disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-700">
                {{ __('profile.deletion.modal.submit') }}
            </button>
        </div>
    </form>
@endcomponent
