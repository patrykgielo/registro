<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Auth\SecondFactor;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a super-admin whose session has not answered the code on the one page that asks for it.
 *
 * In the auth middleware of BOTH panels: /admin opens to a super-admin too, and from there it
 * reaches accounts and companies. Registered as persistent, so a Livewire request from a page
 * that was open earlier is checked as well. Everyone else passes untouched.
 */
class RequireSecondFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || SecondFactor::isSatisfiedFor($user)) {
            return $next($request);
        }

        $panelId = Filament::getCurrentOrDefaultPanel()->getId();

        if ($request->routeIs("filament.{$panelId}.auth.logout")) {
            return $next($request);
        }

        if (SecondFactor::isSetUpFor($user)) {
            return $request->routeIs("filament.{$panelId}.second-factor")
                ? $next($request)
                : redirect()->guest(route("filament.{$panelId}.second-factor"));
        }

        // The phone is set up in the platform panel only.
        if ($panelId !== 'platform') {
            return redirect(Filament::getPanel('platform')->getSetUpRequiredMultiFactorAuthenticationUrl());
        }

        return $request->routeIs('filament.platform.auth.multi-factor-authentication.set-up-required')
            ? $next($request)
            : redirect()->guest(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
    }
}
