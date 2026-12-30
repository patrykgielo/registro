<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Models\Organization;
use App\Models\Setting;
use Illuminate\Support\Collection;

/**
 * The mail server and login used for a company's e-mails, decided together from one read of the
 * rows. The platform's login must never go to a server a company entered, so reading the parts one
 * by one, or from caches of different age, is not safe.
 *
 * Rules: app/docs/features/system-settings.md, "The mail server and its password".
 */
final class MailServer
{
    public const SERVER_KEYS = ['smtp_host', 'smtp_port', 'smtp_encryption'];

    public const LOGIN_KEYS = ['smtp_username', 'smtp_password'];

    public const KEYS = [...self::SERVER_KEYS, ...self::LOGIN_KEYS];

    /**
     * @param  array<string, mixed>  $own  The company's filled rows
     * @param  array<string, mixed>  $platform  The platform's filled rows
     */
    private function __construct(private readonly array $own, private readonly array $platform) {}

    public static function for(?Organization $organization): self
    {
        $rows = Setting::withoutGlobalScope('organization')
            ->where('group', 'email')
            ->whereIn('key', self::KEYS)
            ->where(fn ($query) => $query
                ->whereNull('organization_id')
                ->when($organization, fn ($query) => $query->orWhere('organization_id', $organization->id)))
            ->get();

        [$platform, $own] = $rows->partition(fn (Setting $row): bool => $row->organization_id === null)->all();

        return new self(self::filledValues($own), self::filledValues($platform));
    }

    public function host(): string
    {
        return (string) ($this->own['smtp_host'] ?? $this->platformValue('smtp_host'));
    }

    public function port(): int
    {
        return (int) ($this->own['smtp_port'] ?? $this->platformValue('smtp_port'));
    }

    public function encryption(): ?string
    {
        return $this->own['smtp_encryption'] ?? $this->platformValue('smtp_encryption');
    }

    public function username(): ?string
    {
        return $this->login()[0];
    }

    public function password(): ?string
    {
        return $this->login()[1];
    }

    /** The company's own username, or null when it has no complete login of its own. */
    public function ownUsername(): ?string
    {
        return isset($this->own['smtp_username'], $this->own['smtp_password']) ? (string) $this->own['smtp_username'] : null;
    }

    /** Whether the stored password was entered for this server and username. */
    public function hasPasswordFor(mixed $host, mixed $username): bool
    {
        return $this->ownUsername() !== null
            && $this->ownUsername() === trim((string) $username)
            && $this->isSameHost($host, $this->host());
    }

    /** Whether this is the platform's server in every part, so that the company needs no rows of its own. */
    public function isPlatformServer(mixed $host, mixed $port, mixed $encryption): bool
    {
        return $this->isSameHost($host, $this->platformValue('smtp_host'))
            && (string) $port === (string) $this->platformValue('smtp_port')
            && (string) $encryption === (string) $this->platformValue('smtp_encryption');
    }

    /** @return array{?string, ?string} */
    private function login(): array
    {
        if ($this->ownUsername() !== null) {
            return [$this->ownUsername(), (string) $this->own['smtp_password']];
        }

        if ($this->isSameHost($this->host(), $this->platformValue('smtp_host'))) {
            return [$this->platformValue('smtp_username'), $this->platformValue('smtp_password')];
        }

        // The platform's rows name another server than MAIL_HOST, and the company uses the latter.
        if ($this->isSameHost($this->host(), config('mail.platform.smtp_host'))) {
            return [config('mail.platform.smtp_username'), config('mail.platform.smtp_password')];
        }

        return [null, null];
    }

    private function platformValue(string $key): mixed
    {
        return $this->platform[$key] ?? config("mail.platform.{$key}");
    }

    private function isSameHost(mixed $a, mixed $b): bool
    {
        return strcasecmp(trim((string) $a), trim((string) $b)) === 0;
    }

    /**
     * @param  Collection<int, Setting>  $rows
     * @return array<string, mixed>
     */
    private static function filledValues(Collection $rows): array
    {
        return $rows
            ->mapWithKeys(fn (Setting $row): array => [$row->key => is_string($row->value[0] ?? null) && $row->key !== 'smtp_password'
                ? trim($row->value[0])
                : ($row->value[0] ?? null)])
            ->filter(fn (mixed $value): bool => filled($value))
            ->all();
    }
}
