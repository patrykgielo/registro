<?php

declare(strict_types=1);

namespace App\Support\Auth;

use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Five codes per account in fifteen minutes, on both pages that ask at sign-in. Filament's default is five a
 * minute, which lets a script work through the code space in days.
 */
class SecondFactorLimiter extends MultiFactorChallenge
{
    private const DECAY_SECONDS = 900;

    /**
     * Counts the attempt and answers in one step. Filament asks first and counts afterwards, so
     * attempts sent at the same moment would all be let through.
     */
    public function isRateLimited(Authenticatable $user): bool
    {
        return RateLimiter::hit($this->getRateLimiterKey($user), self::DECAY_SECONDS) > $this->getMaxRateLimiterAttempts();
    }

    /** Asks without counting. */
    public function isUsedUp(Authenticatable $user): bool
    {
        return RateLimiter::tooManyAttempts($this->getRateLimiterKey($user), $this->getMaxRateLimiterAttempts());
    }

    /** Already counted by isRateLimited(), which both pages call right before this. */
    public function hitRateLimiter(Authenticatable $user): void {}

    public function clear(Authenticatable $user): void
    {
        RateLimiter::clear($this->getRateLimiterKey($user));
    }
}
