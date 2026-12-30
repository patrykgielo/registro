<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Older versions could store a copy of the platform's mail login for a company that saved the Email
 * tab. To the mailer such a copy looks like a login the company entered itself.
 *
 * Removes a company's mail login when its password is the platform's or blank, and its server rows
 * when they name the platform's server, so that the company follows the platform again. Logins with
 * another password are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('settings')
            ->where('group', 'email')
            ->whereIn('key', ['smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password'])
            ->get(['id', 'organization_id', 'key', 'value'])
            ->groupBy(fn (object $row): string => (string) $row->organization_id)
            ->map(fn ($rows) => $rows->keyBy('key'));

        $platform = $rows->pull('');
        $platformPasswords = array_filter([$this->text($platform, 'smtp_password'), (string) config('mail.platform.smtp_password')]);
        $platformHost = $this->text($platform, 'smtp_host') ?: (string) config('mail.platform.smtp_host');

        foreach ($rows as $company) {
            $password = $this->text($company, 'smtp_password');

            if ($password !== '' && ! in_array($password, $platformPasswords, true)) {
                continue;
            }

            $keys = ['smtp_username', 'smtp_password'];

            if (strcasecmp(trim($this->text($company, 'smtp_host')), trim($platformHost)) === 0) {
                $keys = [...$keys, 'smtp_host', 'smtp_port', 'smtp_encryption'];
            }

            DB::table('settings')->whereIn('id', $company->only($keys)->pluck('id'))->delete();
        }
    }

    public function down(): void
    {
        Log::info(
            'remove_copied_platform_mail_logins: down() is a deliberate no-op - '.
            'the removed rows were copies of the platform\'s, see migration file docblock.'
        );
    }

    private function text(mixed $rows, string $key): string
    {
        $value = json_decode((string) ($rows?->get($key)?->value ?? ''), true);

        return (string) (is_array($value) ? ($value[0] ?? '') : $value);
    }
};
