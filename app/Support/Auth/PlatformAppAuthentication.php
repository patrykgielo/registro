<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Models\AuditLog;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

/**
 * The phone code of the platform panel: Filament's own provider, tied to SecondFactor.
 */
class PlatformAppAuthentication extends AppAuthentication
{
    /** `autofocus` does not work on a field Livewire puts into an open page. */
    private const FOCUS = ['x-init' => '$nextTick(() => $el.focus())'];

    /** One minute either side. Filament's default of four makes 17 codes valid at once. */
    protected int $codeWindow = 2;

    protected bool $isRecoverable = true;

    /**
     * Filament gives new recovery codes for the password alone. New ones come with setting the
     * phone up again, and turning it off needs a code.
     */
    protected bool $canRegenerateRecoveryCodes = false;

    /** What the phone shows next to the code. */
    protected ?string $brandName = 'Registro Platform';

    /**
     * Setting the phone up needs a current code, so the session that did it has passed.
     * Removing it takes the confirmation away again.
     */
    public function saveSecret(HasAppAuthentication $user, #[SensitiveParameter] ?string $secret): void
    {
        parent::saveSecret($user, $secret);

        if (! $user instanceof User) {
            return;
        }

        if (filled($secret)) {
            SecondFactor::markPassed($user);
            SecondFactor::audit(AuditLog::EVENT_SECOND_FACTOR_ENABLED, $user);

            return;
        }

        SecondFactor::forget();
        SecondFactor::audit(AuditLog::EVENT_SECOND_FACTOR_DISABLED, $user);
    }

    public function getChallengeFormComponents(Authenticatable $user): array
    {
        [$code, $recoveryCode] = parent::getChallengeFormComponents($user);

        return $this->oneFieldAtATime($code->extraInputAttributes(self::FOCUS), $recoveryCode);
    }

    /** @return array<Action> */
    public function getActions(): array
    {
        return array_map(function (Action $action): Action {
            if ($action->getName() !== 'disableAppAuthentication') {
                return $action;
            }

            // The same field objects, not copies: the action checks the password through its own.
            [$password, $code, $recoveryCode] = $action->getSchema(Schema::make())->getComponents(withActions: false, withHidden: true);

            return $action->schema([$password, ...$this->oneFieldAtATime($code, $recoveryCode)]);
        }, parent::getActions());
    }

    /**
     * The phone code, or a recovery code.
     *
     * Filament shows and checks both together. A recovery code typed after a wrong phone code
     * was then refused with it and used up all the same. Each field is required whenever it is
     * the one shown, so what the hidden one holds is never an answer.
     *
     * @return array<Component>
     */
    private function oneFieldAtATime(Field $code, Field $recoveryCode): array
    {
        $asksForRecoveryCode = fn (Get $get): bool => $this->isRecoverable() && (bool) $get('useRecoveryCode');

        return [
            $code
                ->visible(fn (Get $get): bool => ! $asksForRecoveryCode($get))
                ->required(),
            $recoveryCode
                ->label(__('platform.second_factor.recovery_label'))
                ->extraInputAttributes(self::FOCUS)
                ->visible(fn (Get $get): bool => $asksForRecoveryCode($get))
                ->required()
                ->belowContent(Action::make('usePhoneCode')
                    ->label(__('platform.second_factor.use_phone_code'))
                    ->link()
                    ->action(fn (Set $set) => $set('useRecoveryCode', false))),
            // Not helperText(): that is belowContent(), which the link above takes.
            Text::make(__('platform.second_factor.recovery_help'))
                ->visible(fn (Get $get): bool => $asksForRecoveryCode($get)),
        ];
    }

    /** Filament throws when no recovery code is left; for the person at the door that is a wrong code. */
    public function verifyRecoveryCode(#[SensitiveParameter] string $recoveryCode, ?HasAppAuthenticationRecovery $user = null): bool
    {
        $user ??= Filament::auth()->user();

        $isValid = filled($user?->getAppAuthenticationRecoveryCodes())
            && parent::verifyRecoveryCode($recoveryCode, $user);

        if ($isValid && $user instanceof User) {
            SecondFactor::audit(AuditLog::EVENT_SECOND_FACTOR_RECOVERY_USED, $user);
        }

        return $isValid;
    }
}
