{{-- Change Email Modal --}}
@php
    $emailError = $errors->changeEmail->first('email');
    $passwordError = $errors->changeEmail->first('password');
@endphp

@component('profile.modals.dialog', [
    'id' => 'change-email-dialog',
    'title' => __('Zmiana adresu email'),
    'titleClass' => 'text-gray-800',
    'triggerId' => 'change-email-trigger',
    'openEvent' => 'open-change-email',
    'startOpen' => $errors->changeEmail->any(),
])
    <form action="{{ route('profile.email.change') }}" method="POST">
        @csrf

        <div class="space-y-4">
            <div>
                <label for="modal_email" class="block text-sm font-medium text-gray-700 mb-1">
                    {{ __('Nowy adres email') }} <span class="text-red-500">*</span>
                </label>
                <input type="email" name="email" id="modal_email" value="{{ old('email') }}" autocomplete="email"
                       class="w-full min-h-11 px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand focus:border-brand"
                       @if($emailError) aria-invalid="true" aria-describedby="modal_email-error" @endif
                       @if($emailError || ! $passwordError) autofocus @endif
                       required>
                @if($emailError)
                    <p id="modal_email-error" class="mt-1 text-sm text-red-600">{{ $emailError }}</p>
                @endif
            </div>

            <div>
                <label for="modal_password" class="block text-sm font-medium text-gray-700 mb-1">
                    {{ __('Twoje hasło (potwierdzenie)') }} <span class="text-red-500">*</span>
                </label>
                <input type="password" name="password" id="modal_password" autocomplete="current-password"
                       class="w-full min-h-11 px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand focus:border-brand"
                       @if($passwordError) aria-invalid="true" aria-describedby="modal_password-error" @endif
                       @if($passwordError && ! $emailError) autofocus @endif
                       required>
                @if($passwordError)
                    <p id="modal_password-error" class="mt-1 text-sm text-red-600">{{ $passwordError }}</p>
                @endif
            </div>

            <div class="p-3 bg-brand-subtle rounded-lg">
                <p class="text-sm text-(--brand-ink,var(--color-brand))">
                    <svg class="w-4 h-4 inline-block mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    {{ __('Na nowy adres email zostanie wysłany link weryfikacyjny. Obecny email pozostanie aktywny do momentu potwierdzenia zmiany.') }}
                </p>
            </div>
        </div>

        <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
            <button type="button" x-on:click="close()"
                    class="min-h-11 px-4 py-2 text-gray-700 font-medium rounded-lg hover:bg-gray-100 focus-visible:outline-2 focus-visible:outline-brand">
                {{ __('Anuluj') }}
            </button>
            <button type="submit"
                    class="min-h-11 px-6 py-2 bg-(--brand-fill,var(--color-brand)) text-(--brand-on-fill,var(--color-text-inverse)) font-medium rounded-lg hover:shadow-lg focus:outline-none focus:ring-2 focus:ring-brand focus:ring-offset-2">
                {{ __('Wyślij link weryfikacyjny') }}
            </button>
        </div>
    </form>
@endcomponent
