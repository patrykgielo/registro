<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a session once the account's password hash no longer matches the one it was opened
 * with (password change, reset, setup, account deletion). Works for every session driver.
 *
 * Modelled on Illuminate\Session\Middleware\AuthenticateSession and using its session key, so
 * it agrees with Filament's subclass in the panels. It deliberately does not extend it: the
 * inherited AuthenticatesSessions contract lets the priority list pull `auth` in front of it,
 * and the stock class sends a stale visitor to the login page even from a public one. Here a
 * stale visitor only becomes a guest; `auth` then redirects (or answers 401) where a login
 * is required.
 */
class AuthenticateSession
{
    private const GUARD = 'web';

    private const SESSION_KEY = 'password_hash_'.self::GUARD;

    /** SessionGuard's own default for the "remember me" cookie, in minutes. */
    private const REMEMBER_MINUTES = 576000;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        /** @var SessionGuard $guard */
        $guard = Auth::guard(self::GUARD);
        $user = $guard->user();

        if (! $user || ! $user->getAuthPassword()) {
            return $next($request);
        }

        if ($this->isStale($request, $guard, $user->getAuthPassword())) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            // Livewire cannot use a redirect to the login page; on 419 it offers a reload.
            if ($request->hasHeader('X-Livewire')) {
                abort(419);
            }

            return $next($request);
        }

        if (! $request->session()->has(self::SESSION_KEY)) {
            $this->storeHash($request, $guard, $user);
        }

        $idAtStart = $user->getAuthIdentifier();
        $passwordAtStart = $user->getAuthPassword();

        $response = $next($request);

        if ($current = $guard->user()) {
            // Changed by this very request: the person doing it stays signed in.
            if ($current->getAuthIdentifier() === $idAtStart && $current->getAuthPassword() !== $passwordAtStart) {
                $this->renewRememberCookie($request, $guard, $current);
            }

            $this->storeHash($request, $guard, $current);
        }

        return $response;
    }

    private function isStale(Request $request, SessionGuard $guard, string $password): bool
    {
        if ($guard->viaRemember()) {
            $fromCookie = explode('|', (string) $request->cookies->get($guard->getRecallerName()))[2] ?? null;

            if ($fromCookie === null || ! $this->matches($guard, $password, $fromCookie)) {
                return true;
            }
        }

        $stored = $request->session()->get(self::SESSION_KEY);

        return $stored !== null && ! $this->matches($guard, $password, (string) $stored);
    }

    private function matches(SessionGuard $guard, string $password, string $stored): bool
    {
        // The raw hash is what older framework versions stored.
        return hash_equals($guard->hashPasswordForCookie($password), $stored)
            || hash_equals($password, $stored);
    }

    private function storeHash(Request $request, SessionGuard $guard, Authenticatable $user): void
    {
        $request->session()->put(self::SESSION_KEY, $guard->hashPasswordForCookie($user->getAuthPassword()));
    }

    /**
     * The cookie holds the password hash. Queued by hand, because login() would rotate the
     * CSRF token under a Livewire page that is still open.
     */
    private function renewRememberCookie(Request $request, SessionGuard $guard, Authenticatable $user): void
    {
        $name = $guard->getRecallerName();

        if (! $request->cookies->has($name) || Cookie::hasQueued($name) || ! $user->getRememberToken()) {
            return;
        }

        Cookie::queue(Cookie::make(
            $name,
            $user->getAuthIdentifier().'|'.$user->getRememberToken().'|'.$guard->hashPasswordForCookie($user->getAuthPassword()),
            (int) config('auth.guards.'.self::GUARD.'.remember', self::REMEMBER_MINUTES)
        ));
    }
}
