<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Has THIS session answered the one-time code, not merely "does the account have one".
 *
 * Filament asks for the code only on a panel's own login page. A session opened elsewhere (the
 * public /login, a "remember me" cookie, another panel) is an ordinary signed-in session and its
 * middleware checks only that the code is set up. So the answer is remembered per session here,
 * and both panels, Horizon, the company data export and the order protocols ask isSatisfiedFor().
 * Passing the public maintenance page does not: it shows nothing a visitor would not see later.
 */
final class SecondFactor
{
    public const SESSION_KEY = 'second_factor_passed';

    /**
     * Super-admins of a shared installation. A dedicated stack (TENANT_SLUG) has no platform
     * panel, so there is nowhere to set the code up and nothing it would protect.
     */
    public static function isRequiredFor(?Authenticatable $user): bool
    {
        return blank(config('app.tenant_slug'))
            && $user instanceof User
            && $user->hasRole('super-admin');
    }

    public static function isSatisfiedFor(?Authenticatable $user): bool
    {
        return ! self::isRequiredFor($user) || ($user instanceof User && self::isPassedBy($user));
    }

    public static function isSetUpFor(User $user): bool
    {
        return filled($user->getAppAuthenticationSecret());
    }

    public static function isPassedBy(User $user): bool
    {
        $marker = session()->get(self::SESSION_KEY);

        return self::isSetUpFor($user)
            && is_string($marker)
            && hash_equals(self::markerFor($user), $marker);
    }

    public static function markPassed(User $user): void
    {
        // A new session id, because the session now opens more than it did. Not regenerate():
        // that also changes the CSRF token under the Livewire page that is still open.
        session()->migrate(true);
        session()->put(self::SESSION_KEY, self::markerFor($user));
    }

    public static function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    /**
     * Bound to the account and to the phone: changing either one ends the confirmation in every
     * session, including those of other browsers.
     */
    public static function markerFor(User $user): string
    {
        return hash_hmac(
            'sha256',
            $user->getAuthIdentifier().'|'.$user->getAppAuthenticationSecret(),
            (string) config('app.key')
        );
    }

    /**
     * Same table and shape as LogAuthenticationEvents. Never carries a code or the secret.
     *
     * @param  array<string, mixed>  $values
     */
    public static function audit(string $event, User $user, array $values = []): void
    {
        $console = app()->runningInConsole() && ! app()->runningUnitTests();

        AuditLog::create([
            'auditable_type' => 'authentication',
            'auditable_id' => $user->id,
            'event' => $event,
            'old_values' => null,
            'new_values' => $values === [] ? null : $values,
            'user_id' => $user->id,
            // REMOTE_ADDR only: forwarded headers are client-controlled (security.md, TrustProxies)
            'ip_address' => $console ? null : request()->server('REMOTE_ADDR'),
            'user_agent' => $console ? null : request()->userAgent(),
        ]);
    }
}
