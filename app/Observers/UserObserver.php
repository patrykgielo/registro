<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class UserObserver
{
    /**
     * Someone changing their own password through another model instance (a panel form)
     * leaves the signed-in instance holding the old hash, which
     * App\Http\Middleware\AuthenticateSession would then write into the session and sign
     * them out on the next request.
     *
     * Role changes do not end sessions here: getOriginal() does not work for BelongsToMany.
     */
    public function updated(User $user): void
    {
        if (! $user->wasChanged('password')) {
            return;
        }

        $guard = Auth::guard('web');
        $current = $guard->hasUser() ? $guard->user() : null;

        if (! $current instanceof User || $current === $user || ! $current->is($user)) {
            return;
        }

        $current->setRawAttributes(
            array_merge($current->getAttributes(), ['password' => $user->getAttributes()['password']])
        );
        $current->syncOriginalAttribute('password');
    }

    /**
     * Handle the User "deleting" event.
     *
     * Runs BEFORE user deletion to clean up sensitive tokens.
     */
    public function deleting(User $user): void
    {
        // Clear all password/email/deletion tokens before user is deleted
        $user->update([
            'password_setup_token' => null,
            'password_setup_expires_at' => null,
            'pending_email_token' => null,
            'pending_email_expires_at' => null,
            'deletion_token' => null,
        ]);

        \Log::info('User tokens cleared before deletion', [
            'user_id' => $user->id,
            'user' => $user->email,
        ]);
    }

    /**
     * Handle the User "deleted" event.
     *
     * Clears all sessions when user is deleted.
     */
    public function deleted(User $user): void
    {
        $deletedCount = DB::table('sessions')
            ->where('user_id', $user->id)
            ->delete();

        \Log::info('User sessions cleared due to account deletion', [
            'user_id' => $user->id,
            'user' => $user->email,
            'sessions_cleared' => $deletedCount,
        ]);
    }
}
