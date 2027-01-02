<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Auth\SecondFactor;
use App\Support\Auth\SecondFactorLimiter;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The way back in when the phone AND the recovery codes are gone. Server access only: there is
 * deliberately no button or e-mail link for it, because either would be a way around the code.
 */
class ResetSecondFactorCommand extends Command
{
    protected $signature = 'registro:reset-second-factor
                            {email : E-mail of the account}
                            {--force : Do not ask for confirmation}';

    protected $description = 'Remove the phone code from an account, so that it is set up again at the next sign-in';

    public function handle(SecondFactorLimiter $limiter): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if ($user === null) {
            $this->components->error('No account with this e-mail.');

            return self::FAILURE;
        }

        if (! SecondFactor::isSetUpFor($user)) {
            $this->components->info('This account has no phone code set up. Nothing to remove.');

            return self::SUCCESS;
        }

        if (! $this->option('force')
            && ! $this->components->confirm("Remove the phone code and the recovery codes of {$user->email}?")) {
            $this->components->warn('Aborted, no changes made.');

            return self::FAILURE;
        }

        $user->forceFill([
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
            // "Remember me" cookies go too: until the new phone is set up the password is all there is.
            'remember_token' => Str::random(60),
        ])->save();

        $limiter->clear($user);
        SecondFactor::audit(AuditLog::EVENT_SECOND_FACTOR_RESET, $user, ['via' => 'console']);

        $this->components->info('Done. Sign in now and set up the new phone: until then the password alone opens the set-up page.');

        return self::SUCCESS;
    }
}
