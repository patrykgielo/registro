<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile\Concerns;

use Illuminate\Contracts\Validation\Validator;

/**
 * Tells the 'profile-password-check' limiter that this request guessed the current password wrong.
 */
trait FlagsFailedPasswordCheck
{
    protected function failedValidation(Validator $validator): void
    {
        foreach ($validator->failed() as $rules) {
            if (array_key_exists('CurrentPassword', $rules)) {
                // request(), not $this: a FormRequest is a copy with its own attribute bag, and
                // the limiter reads the original request.
                request()->attributes->set('profile_password_check_failed', true);
            }
        }

        parent::failedValidation($validator);
    }
}
