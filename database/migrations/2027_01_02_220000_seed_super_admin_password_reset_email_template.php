<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * EmailTemplateSeeder runs once per stack, so an installation that already exists gets the
     * new template from here. The check is explicit: a unique index does not stop a second row
     * whose organization_id is NULL.
     */
    public function up(): void
    {
        $templates = [
            [
                'key' => 'super-admin-password-reset',
                'language' => 'pl',
                'subject' => 'Hasło do panelu platformy zostało zmienione — {{account_email}}',
                'html_body' => '<h1>Hasło do panelu platformy zostało zmienione</h1><p>Ktoś ustawił nowe hasło do konta <strong>{{account_email}}</strong>, korzystając z linku wysłanego mailem.</p><p><strong>Kiedy:</strong> {{reset_at}}<br><strong>Adres IP:</strong> {{ip_address}}</p><p>Zmiana hasła nikogo nie zalogowała. Jeśli logowanie dwuetapowe jest już włączone, samo hasło nie wystarczy do wejścia.</p><p><strong>Jeśli to zmiana zrobiona przez Państwa,</strong> nie trzeba nic robić.</p><p><strong>Jeśli nie:</strong></p><ol><li>Zmienić hasło do skrzynki {{account_email}}. Ktoś prawdopodobnie czyta w niej wiadomości.</li><li>Ustawić nowe hasło do panelu: <a href="{{reset_url}}">{{reset_url}}</a></li><li>Nikomu nie podawać kodu z telefonu ani kodów odzyskiwania.</li></ol><p>Wiadomość automatyczna z {{app_name}}.</p>',
                'text_body' => "Hasło do panelu platformy zostało zmienione.\n\nKtoś ustawił nowe hasło do konta {{account_email}}, korzystając z linku wysłanego mailem.\n\nKiedy: {{reset_at}}\nAdres IP: {{ip_address}}\n\nZmiana hasła nikogo nie zalogowała. Jeśli logowanie dwuetapowe jest już włączone, samo hasło nie wystarczy do wejścia.\n\nJeśli to zmiana zrobiona przez Państwa, nie trzeba nic robić.\n\nJeśli nie:\n1. Zmienić hasło do skrzynki {{account_email}}. Ktoś prawdopodobnie czyta w niej wiadomości.\n2. Ustawić nowe hasło do panelu: {{reset_url}}\n3. Nikomu nie podawać kodu z telefonu ani kodów odzyskiwania.\n\nWiadomość automatyczna z {{app_name}}.",
                'blade_path' => null,
                'variables' => json_encode(['account_email', 'reset_at', 'ip_address', 'reset_url', 'app_name']),
                'active' => true,
                'organization_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'super-admin-password-reset',
                'language' => 'en',
                'subject' => 'The platform panel password was changed — {{account_email}}',
                'html_body' => '<h1>The platform panel password was changed</h1><p>Somebody set a new password for <strong>{{account_email}}</strong> with the link sent by email.</p><p><strong>When:</strong> {{reset_at}}<br><strong>IP address:</strong> {{ip_address}}</p><p>The change did not sign anybody in. If two-step sign-in is already on, the password alone does not open the panel.</p><p><strong>If this was you,</strong> there is nothing to do.</p><p><strong>If it was not:</strong></p><ol><li>Change the password of the {{account_email}} mailbox. Somebody is probably reading it.</li><li>Set a new panel password: <a href="{{reset_url}}">{{reset_url}}</a></li><li>Give nobody the code from the phone or the recovery codes.</li></ol><p>Sent automatically by {{app_name}}.</p>',
                'text_body' => "The platform panel password was changed.\n\nSomebody set a new password for {{account_email}} with the link sent by email.\n\nWhen: {{reset_at}}\nIP address: {{ip_address}}\n\nThe change did not sign anybody in. If two-step sign-in is already on, the password alone does not open the panel.\n\nIf this was you, there is nothing to do.\n\nIf it was not:\n1. Change the password of the {{account_email}} mailbox. Somebody is probably reading it.\n2. Set a new panel password: {{reset_url}}\n3. Give nobody the code from the phone or the recovery codes.\n\nSent automatically by {{app_name}}.",
                'blade_path' => null,
                'variables' => json_encode(['account_email', 'reset_at', 'ip_address', 'reset_url', 'app_name']),
                'active' => true,
                'organization_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ];

        foreach ($templates as $template) {
            $exists = DB::table('email_templates')
                ->whereNull('organization_id')
                ->where('key', $template['key'])
                ->where('language', $template['language'])
                ->exists();

            if (! $exists) {
                DB::table('email_templates')->insert($template);
            }
        }
    }

    public function down(): void
    {
        DB::table('email_templates')
            ->whereNull('organization_id')
            ->where('key', 'super-admin-password-reset')
            ->delete();
    }
};
