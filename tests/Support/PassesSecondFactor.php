<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Support\Auth\SecondFactor;

/**
 * For tests about something else that open a panel over HTTP as a super-admin: signs them in
 * with the phone code set up and already answered in this session. How the code itself works is
 * tested in tests/Feature/Auth/SuperAdminSecondFactorTest.php.
 */
trait PassesSecondFactor
{
    protected const SECOND_FACTOR_SECRET = 'JBSWY3DPEHPK3PXP';

    protected function setUpSecondFactorFor(User $user): User
    {
        $user->forceFill([
            'app_authentication_secret' => self::SECOND_FACTOR_SECRET,
            'app_authentication_recovery_codes' => $user->getAppAuthenticationRecoveryCodes() ?? [],
        ])->save();

        return $user;
    }

    protected function actingAsVerifiedSuperAdmin(User $user): static
    {
        $this->setUpSecondFactorFor($user);

        return $this->actingAs($user)->withSession([
            SecondFactor::SESSION_KEY => SecondFactor::markerFor($user),
        ]);
    }
}
