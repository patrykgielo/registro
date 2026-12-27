{{-- Delete Account Modal --}}
@php
    $passwordError = $errors->deleteAccount->first('password');
    $confirmationError = $errors->deleteAccount->first('confirmation');
@endphp

@component('profile.modals.dialog', [
    'id' => 'delete-account-dialog',
    'title' => __('Usunięcie konta'),
    'titleClass' => 'text-red-600',
    'triggerId' => 'delete-account-trigger',
    'openEvent' => 'open-delete-account',
    'startOpen' => $errors->deleteAccount->any(),
])
    <div class="mb-4 p-4 bg-red-50 border border-red-200 rounded-lg">
        <p class="text-red-700 font-medium mb-2">{{ __('Uwaga! Ta operacja jest nieodwracalna.') }}</p>
        <ul class="text-sm text-red-600 list-disc list-inside space-y-1">
            <li>{{ __('Wszystkie Twoje dane osobowe zostaną zanonimizowane') }}</li>
            <li>{{ __('Zapisane pojazdy i adresy zostaną usunięte') }}</li>
            <li>{{ __('Nie będziesz mógł się zalogować') }}</li>
            <li>{{ __('Historia wizyt zostanie zachowana bez powiązania z Twoimi danymi') }}</li>
        </ul>
    </div>

    <form action="{{ route('profile.delete.request') }}" method="POST">
        @csrf

        <div class="space-y-4">
            <div>
                <label for="delete_password" class="block text-sm font-medium text-gray-700 mb-1">
                    {{ __('Twoje hasło (potwierdzenie)') }} <span class="text-red-500">*</span>
                </label>
                <input type="password" name="password" id="delete_password" autocomplete="current-password"
                       class="w-full min-h-11 px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-red-500 focus:border-red-500"
                       @if($passwordError) aria-invalid="true" aria-describedby="delete_password-error" @endif
                       @if($passwordError || ! $confirmationError) autofocus @endif
                       required>
                @if($passwordError)
                    <p id="delete_password-error" class="mt-1 text-sm text-red-600">{{ $passwordError }}</p>
                @endif
            </div>

            <div>
                <label class="flex min-h-11 items-center gap-3 cursor-pointer">
                    <input type="checkbox" name="confirmation" value="1" id="delete_confirmation"
                           class="h-5 w-5 shrink-0 text-red-600 border-gray-300 rounded focus:ring-red-500"
                           @if($confirmationError) aria-invalid="true" aria-describedby="delete_confirmation-error" @endif
                           @if($confirmationError && ! $passwordError) autofocus @endif
                           required>
                    <span class="text-sm text-gray-700">
                        {{ __('Rozumiem konsekwencje i chcę usunąć moje konto') }}
                    </span>
                </label>
                @if($confirmationError)
                    <p id="delete_confirmation-error" class="mt-1 text-sm text-red-600">{{ $confirmationError }}</p>
                @endif
            </div>
        </div>

        <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
            <button type="button" x-on:click="close()"
                    class="min-h-11 px-4 py-2 text-gray-700 font-medium rounded-lg hover:bg-gray-100 focus-visible:outline-2 focus-visible:outline-brand">
                {{ __('Anuluj') }}
            </button>
            <button type="submit"
                    class="min-h-11 px-6 py-2 bg-red-600 text-white font-medium rounded-lg hover:bg-red-700 focus:outline-none focus:ring-2 focus:ring-red-500 focus:ring-offset-2">
                {{ __('Usuń moje konto') }}
            </button>
        </div>
    </form>
@endcomponent
