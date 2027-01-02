<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedJsonCast;
use App\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AuditLog extends Model
{
    use BelongsToOrganization;

    // Event type constants
    public const EVENT_CREATED = 'created';

    public const EVENT_UPDATED = 'updated';

    public const EVENT_DELETED = 'deleted';

    public const EVENT_EXPORTED = 'exported';

    public const EVENT_LOGIN = 'login';

    public const EVENT_LOGOUT = 'logout';

    public const EVENT_LOGIN_FAILED = 'login_failed';

    public const EVENT_CONSENT_GRANTED = 'consent_granted';

    public const EVENT_CONSENT_WITHDRAWN = 'consent_withdrawn';

    public const EVENT_PASSWORD_CHANGED = 'password_changed';

    public const EVENT_PASSWORD_RESET = 'password_reset';

    public const EVENT_ACCOUNT_ANONYMIZED = 'account_anonymized';

    public const EVENT_SECOND_FACTOR_ENABLED = 'second_factor_enabled';

    public const EVENT_SECOND_FACTOR_DISABLED = 'second_factor_disabled';

    public const EVENT_SECOND_FACTOR_FAILED = 'second_factor_failed';

    public const EVENT_SECOND_FACTOR_RESET = 'second_factor_reset';

    public const EVENT_SECOND_FACTOR_RECOVERY_USED = 'second_factor_recovery_used';

    protected $fillable = [
        'organization_id',
        'auditable_type',
        'auditable_id',
        'event',
        'old_values',
        'new_values',
        'user_id',
        'ip_address',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            // Encrypted at rest (PII: PESEL, ID-document numbers duplicated here from
            // Order/User $auditInclude). Column is `longText`, not native `json` —
            // ciphertext is not valid JSON. See EncryptedJsonCast for legacy-row fallback.
            'old_values' => EncryptedJsonCast::class,
            'new_values' => EncryptedJsonCast::class,
        ];
    }

    /**
     * Get human-readable event label
     */
    public function getEventLabelAttribute(): string
    {
        return match ($this->event) {
            self::EVENT_CREATED => 'Utworzono',
            self::EVENT_UPDATED => 'Zaktualizowano',
            self::EVENT_DELETED => 'Usunięto',
            self::EVENT_EXPORTED => 'Wyeksportowano',
            self::EVENT_LOGIN => 'Logowanie',
            self::EVENT_LOGOUT => 'Wylogowanie',
            self::EVENT_LOGIN_FAILED => 'Nieudane logowanie',
            self::EVENT_CONSENT_GRANTED => 'Zgoda udzielona',
            self::EVENT_CONSENT_WITHDRAWN => 'Zgoda wycofana',
            self::EVENT_PASSWORD_CHANGED => 'Zmiana hasła',
            self::EVENT_PASSWORD_RESET => 'Reset hasła',
            self::EVENT_ACCOUNT_ANONYMIZED => 'Konto zanonimizowane',
            self::EVENT_SECOND_FACTOR_ENABLED => 'Logowanie dwuetapowe włączone',
            self::EVENT_SECOND_FACTOR_DISABLED => 'Logowanie dwuetapowe wyłączone',
            self::EVENT_SECOND_FACTOR_FAILED => 'Błędny kod logowania',
            self::EVENT_SECOND_FACTOR_RESET => 'Logowanie dwuetapowe zdjęte na serwerze',
            self::EVENT_SECOND_FACTOR_RECOVERY_USED => 'Użyty kod odzyskiwania',
            default => ucfirst($this->event),
        };
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
