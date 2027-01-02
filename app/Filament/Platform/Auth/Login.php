<?php

declare(strict_types=1);

namespace App\Filament\Platform\Auth;

use App\Filament\Auth\SecondFactorChallenge;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Auth\SecondFactor;
use App\Support\Auth\SecondFactorLimiter;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * Filament's login, which already asks for the code, plus remembering that it was answered.
 */
class Login extends BaseLogin
{
    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $undertaking = $this->getUserUndertakingMultiFactorAuthentication();

        try {
            $response = parent::authenticate();
        } catch (ValidationException $exception) {
            // By the failed field, not by isSubmittingMultiFactorChallenge(): that one says no as
            // soon as anything else in the form changed, while the code is checked all the same.
            if ($undertaking instanceof User && $this->isAboutTheCode($exception)) {
                SecondFactor::audit(AuditLog::EVENT_SECOND_FACTOR_FAILED, $undertaking);
            }

            throw $exception;
        }

        $user = Filament::auth()->user();

        // Still filled only when the code was checked in this very request; an account without
        // a code is signed in with the property emptied.
        if ($response !== null && $user instanceof User && filled($this->userUndertakingMultiFactorAuthentication)) {
            SecondFactor::markPassed($user);
            app(SecondFactorLimiter::class)->clear($user);
        }

        return $response;
    }

    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        return $this->isAskingForCode() ? __('platform.second_factor.heading') : parent::getHeading();
    }

    #[Unexposed]
    public function getSubheading(): string|Htmlable|null
    {
        return $this->isAskingForCode() ? __('platform.second_factor.subheading') : parent::getSubheading();
    }

    protected function getMultiFactorAuthenticateFormAction(): Action
    {
        return parent::getMultiFactorAuthenticateFormAction()->label(__('platform.second_factor.submit'));
    }

    protected function getRateLimitedNotification(TooManyRequestsException $exception): ?Notification
    {
        $user = $this->getUserUndertakingMultiFactorAuthentication();
        $limiter = app(SecondFactorLimiter::class);

        // Filament also stops five answers within a minute and says so first, in seconds, while
        // the codes of this account are refused for longer. Name the wait that really applies.
        return $user !== null && $limiter->isUsedUp($user)
            ? SecondFactorChallenge::tooManyCodes($limiter->getRateLimiterAvailableInSeconds($user))
            : parent::getRateLimitedNotification($exception);
    }

    private function isAskingForCode(): bool
    {
        return filled($this->userUndertakingMultiFactorAuthentication);
    }

    private function isAboutTheCode(ValidationException $exception): bool
    {
        return collect($exception->errors())->keys()->contains(fn (string $field): bool => str_starts_with($field, 'data.multiFactor.'));
    }

    protected function getMultiFactorChallenge(): MultiFactorChallenge
    {
        return app(SecondFactorLimiter::class);
    }
}
