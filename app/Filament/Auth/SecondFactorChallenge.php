<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Auth\PlatformAppAuthentication;
use App\Support\Auth\SecondFactor;
use App\Support\Auth\SecondFactorLimiter;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * Asks an already signed-in super-admin for the code.
 *
 * The platform's own login page asks by itself; this page is for every other way in (see
 * SecondFactor). Registered on both panels, sent to by RequireSecondFactor.
 *
 * @property-read Schema $form
 */
class SecondFactorChallenge extends SimplePage
{
    use RestrictsFileUploadsToSchemaComponents;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    #[Unexposed]
    public function mount(): void
    {
        $user = $this->user();

        if (! SecondFactor::isSetUpFor($user) || SecondFactor::isSatisfiedFor($user)) {
            redirect(Filament::getUrl());

            return;
        }

        $this->form->fill();
    }

    #[Exposed]
    public function verify(): ?LoginResponse
    {
        $user = $this->user();
        $limiter = app(SecondFactorLimiter::class);

        if ($limiter->isRateLimited($user)) {
            self::tooManyCodes($limiter->getRateLimiterAvailableInSeconds($user))->send();

            return null;
        }

        try {
            $this->form->validate();
        } catch (ValidationException $exception) {
            SecondFactor::audit(AuditLog::EVENT_SECOND_FACTOR_FAILED, $user);

            throw $exception;
        }

        $limiter->clear($user);
        SecondFactor::markPassed($user);

        return app(LoginResponse::class);
    }

    #[Unexposed]
    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        $user = $this->user();

        return $schema->components(
            SecondFactor::isSetUpFor($user)
                ? PlatformAppAuthentication::make()->getChallengeFormComponents($user)
                : []
        );
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->formContent()]);
    }

    #[Unexposed]
    public function getTitle(): string|Htmlable
    {
        return __('platform.second_factor.heading');
    }

    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        return __('platform.second_factor.heading');
    }

    #[Unexposed]
    public function getSubheading(): string|Htmlable|null
    {
        return __('platform.second_factor.subheading');
    }

    private function formContent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('verify')
            ->footer([
                Actions::make([
                    Action::make('verify')
                        ->label(__('platform.second_factor.submit'))
                        ->submit('verify'),
                ])
                    ->alignment($this->getFormActionsAlignment())
                    ->fullWidth(),
            ]);
    }

    /** Stays until closed: the button does nothing in the meantime and this says why. */
    public static function tooManyCodes(int $seconds): Notification
    {
        return Notification::make()
            ->title(__('platform.second_factor.too_many', ['minutes' => (int) ceil($seconds / 60)]))
            ->danger()
            ->persistent();
    }

    private function user(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
