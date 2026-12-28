<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The account deletion messages promised that all personal data disappears and gave no
     * validity period. EmailTemplateSeeder runs once per stack, so existing stacks need this.
     *
     * Only a global row still holding the seeded text is changed: a tenant's own template, or a
     * global one edited by hand, does not match and stays.
     */
    public function up(): void
    {
        $this->apply(from: 'old', to: 'new');
    }

    public function down(): void
    {
        $this->apply(from: 'new', to: 'old');
    }

    private function apply(string $from, string $to): void
    {
        foreach (self::templates() as $template) {
            DB::table('email_templates')
                ->where('key', $template['key'])
                ->where('language', $template['language'])
                ->whereNull('organization_id')
                ->where('subject', $template[$from]['subject'])
                ->where('html_body', $template[$from]['html_body'])
                ->where('text_body', $template[$from]['text_body'])
                ->update([
                    'subject' => $template[$to]['subject'],
                    'html_body' => $template[$to]['html_body'],
                    'text_body' => $template[$to]['text_body'],
                    'variables' => json_encode($template[$to]['variables']),
                    'updated_at' => now(),
                ]);
        }
    }

    private static function templates(): array
    {
        return [
            [
                'key' => 'account-deletion-requested',
                'language' => 'pl',
                'old' => [
                    'subject' => 'Potwierdzenie żądania usunięcia konta - {{app_name}}',
                    'html_body' => '<h1>Cześć {{customer_name}},</h1><p>Otrzymaliśmy żądanie usunięcia Twojego konta.</p><p><strong>Ważne:</strong> Jeśli potwierdzisz usunięcie, Twoje dane zostaną zanonimizowane. Ta operacja jest nieodwracalna.</p><p>Aby potwierdzić usunięcie konta, kliknij poniższy przycisk:</p><p><a href="{{confirm_url}}" style="background-color: #EF4444; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Potwierdź usunięcie konta</a></p><p>Jeśli chcesz zachować swoje konto, możesz anulować żądanie:</p><p><a href="{{cancel_url}}" style="background-color: #6B7280; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Anuluj usunięcie</a></p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                    'text_body' => 'Cześć {{customer_name}}, Otrzymaliśmy żądanie usunięcia Twojego konta. Aby potwierdzić: {{confirm_url}}. Aby anulować: {{cancel_url}}. Pozdrawiamy, Zespół {{app_name}}',
                    'variables' => ['customer_name', 'deletion_date', 'confirm_url', 'cancel_url', 'app_name'],
                ],
                'new' => [
                    'subject' => 'Potwierdź usunięcie konta - {{app_name}}',
                    'html_body' => '<h1>Cześć {{customer_name}},</h1><p>Otrzymaliśmy prośbę o usunięcie Twojego konta w {{app_name}}. Po potwierdzeniu tej operacji nie można cofnąć.</p><p><strong>Co zniknie:</strong> dane z konta (imię i nazwisko, adres e-mail, telefon, adresy, dane firmy i numery identyfikacyjne z profilu), zapisane adresy i pojazdy, koszyki bez zamówienia oraz historia wysłanych do Ciebie wiadomości. Na to konto nie będzie można się zalogować.</p><p><strong>Co zostaje:</strong> dane zapisane w zamówieniach, rezerwacjach i wizytach, przez okres wymagany przepisami prawa.</p><p>Link jest ważny przez {{expires_in}} i działa tylko po zalogowaniu na to konto. Samo otwarcie strony niczego nie usuwa.</p><p><a href="{{confirm_url}}" style="background-color: #EF4444; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Przejdź do usunięcia konta</a></p><p><a href="{{cancel_url}}" style="background-color: #6B7280; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Anuluj prośbę</a></p><p>Jeśli to nie Twoja prośba, zmień hasło. Bez Twojego potwierdzenia konto nie zostanie usunięte.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                    'text_body' => 'Cześć {{customer_name}}, otrzymaliśmy prośbę o usunięcie Twojego konta w {{app_name}}. Po potwierdzeniu tej operacji nie można cofnąć. Co zniknie: dane z konta (imię i nazwisko, adres e-mail, telefon, adresy, dane firmy i numery identyfikacyjne z profilu), zapisane adresy i pojazdy, koszyki bez zamówienia oraz historia wysłanych do Ciebie wiadomości. Na to konto nie będzie można się zalogować. Co zostaje: dane zapisane w zamówieniach, rezerwacjach i wizytach, przez okres wymagany przepisami prawa. Link jest ważny przez {{expires_in}} i działa tylko po zalogowaniu na to konto: {{confirm_url}} Aby anulować prośbę: {{cancel_url}} Jeśli to nie Twoja prośba, zmień hasło. Bez Twojego potwierdzenia konto nie zostanie usunięte. Pozdrawiamy, Zespół {{app_name}}',
                    'variables' => ['customer_name', 'app_name', 'confirm_url', 'cancel_url', 'expires_in'],
                ],
            ],
            [
                'key' => 'account-deletion-requested',
                'language' => 'en',
                'old' => [
                    'subject' => 'Account Deletion Request Confirmation - {{app_name}}',
                    'html_body' => '<h1>Hello {{customer_name}},</h1><p>We received a request to delete your account.</p><p><strong>Important:</strong> If you confirm the deletion, your data will be anonymized. This action is irreversible.</p><p>To confirm account deletion, click the button below:</p><p><a href="{{confirm_url}}" style="background-color: #EF4444; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Confirm Account Deletion</a></p><p>If you want to keep your account, you can cancel the request:</p><p><a href="{{cancel_url}}" style="background-color: #6B7280; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Cancel Deletion</a></p><p>Best regards,<br>The {{app_name}} Team</p>',
                    'text_body' => 'Hello {{customer_name}}, We received a request to delete your account. To confirm: {{confirm_url}}. To cancel: {{cancel_url}}. Best regards, The {{app_name}} Team',
                    'variables' => ['customer_name', 'deletion_date', 'confirm_url', 'cancel_url', 'app_name'],
                ],
                'new' => [
                    'subject' => 'Confirm the deletion of your account - {{app_name}}',
                    'html_body' => '<h1>Hello {{customer_name}},</h1><p>We received a request to delete your account at {{app_name}}. Once you confirm it, this cannot be undone.</p><p><strong>What will be removed:</strong> the data on your account (name, email address, phone number, addresses, company details and identification numbers from your profile), saved addresses and vehicles, carts that never became an order and the history of messages sent to you. It will no longer be possible to sign in to this account.</p><p><strong>What stays:</strong> the data recorded in orders, bookings and appointments, for the period required by law.</p><p>The link is valid for {{expires_in}} and works only when you are signed in to this account. Opening the page alone removes nothing.</p><p><a href="{{confirm_url}}" style="background-color: #EF4444; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Go to account deletion</a></p><p><a href="{{cancel_url}}" style="background-color: #6B7280; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Cancel the request</a></p><p>If you did not ask for this, change your password. Your account will not be deleted without your confirmation.</p><p>Best regards,<br>The {{app_name}} Team</p>',
                    'text_body' => 'Hello {{customer_name}}, we received a request to delete your account at {{app_name}}. Once you confirm it, this cannot be undone. What will be removed: the data on your account (name, email address, phone number, addresses, company details and identification numbers from your profile), saved addresses and vehicles, carts that never became an order and the history of messages sent to you. It will no longer be possible to sign in to this account. What stays: the data recorded in orders, bookings and appointments, for the period required by law. The link is valid for {{expires_in}} and works only when you are signed in to this account: {{confirm_url}} To cancel the request: {{cancel_url}} If you did not ask for this, change your password. Your account will not be deleted without your confirmation. Best regards, The {{app_name}} Team',
                    'variables' => ['customer_name', 'app_name', 'confirm_url', 'cancel_url', 'expires_in'],
                ],
            ],
            [
                'key' => 'account-deletion-completed',
                'language' => 'pl',
                'old' => [
                    'subject' => 'Twoje konto zostało usunięte - {{app_name}}',
                    'html_body' => '<h1>Do widzenia {{customer_name}},</h1><p>Twoje konto w {{app_name}} zostało usunięte zgodnie z Twoim żądaniem.</p><p>Wszystkie Twoje dane osobowe zostały zanonimizowane zgodnie z wymogami RODO.</p><p>Dziękujemy za korzystanie z naszych usług. Jeśli kiedykolwiek będziesz chciał wrócić, zawsze możesz założyć nowe konto.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                    'text_body' => 'Do widzenia {{customer_name}}, Twoje konto w {{app_name}} zostało usunięte zgodnie z Twoim żądaniem. Wszystkie Twoje dane osobowe zostały zanonimizowane. Dziękujemy za korzystanie z naszych usług. Pozdrawiamy, Zespół {{app_name}}',
                    'variables' => ['customer_name', 'app_name'],
                ],
                'new' => [
                    'subject' => 'Twoje konto zostało usunięte - {{app_name}}',
                    'html_body' => '<h1>Dzień dobry,</h1><p>Twoje konto w {{app_name}} zostało usunięte na Twoją prośbę. Nie można się już na nie zalogować, a dane z konta zostały usunięte.</p><p><strong>Co zostaje:</strong> dane zapisane w zamówieniach, rezerwacjach i wizytach (między innymi imię i nazwisko, adres, telefon i numery podane przy zamówieniu) oraz rezygnacje z wiadomości, jeśli były złożone.</p><p><strong>Dlaczego:</strong> wymagają tego przepisy podatkowe i o rachunkowości, a dane są też potrzebne do dochodzenia lub obrony roszczeń. Przechowujemy je przez okres wymagany prawem.</p><p>Zapis o wysłaniu tej wiadomości, razem z adresem e-mail, znika po 90 dniach.</p><p>W sprawie zachowanych danych skontaktuj się z firmą {{app_name}}: {{contact}}</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                    'text_body' => 'Dzień dobry, Twoje konto w {{app_name}} zostało usunięte na Twoją prośbę. Nie można się już na nie zalogować, a dane z konta zostały usunięte. Co zostaje: dane zapisane w zamówieniach, rezerwacjach i wizytach (między innymi imię i nazwisko, adres, telefon i numery podane przy zamówieniu) oraz rezygnacje z wiadomości, jeśli były złożone. Dlaczego: wymagają tego przepisy podatkowe i o rachunkowości, a dane są też potrzebne do dochodzenia lub obrony roszczeń. Przechowujemy je przez okres wymagany prawem. Zapis o wysłaniu tej wiadomości, razem z adresem e-mail, znika po 90 dniach. W sprawie zachowanych danych skontaktuj się z firmą {{app_name}}: {{contact}} Pozdrawiamy, Zespół {{app_name}}',
                    'variables' => ['app_name', 'contact'],
                ],
            ],
            [
                'key' => 'account-deletion-completed',
                'language' => 'en',
                'old' => [
                    'subject' => 'Your Account Has Been Deleted - {{app_name}}',
                    'html_body' => '<h1>Goodbye {{customer_name}},</h1><p>Your {{app_name}} account has been deleted as per your request.</p><p>All your personal data has been anonymized in accordance with GDPR requirements.</p><p>Thank you for using our services. If you ever want to return, you can always create a new account.</p><p>Best regards,<br>The {{app_name}} Team</p>',
                    'text_body' => 'Goodbye {{customer_name}}, Your {{app_name}} account has been deleted as per your request. All your personal data has been anonymized. Thank you for using our services. Best regards, The {{app_name}} Team',
                    'variables' => ['customer_name', 'app_name'],
                ],
                'new' => [
                    'subject' => 'Your account has been deleted - {{app_name}}',
                    'html_body' => '<h1>Hello,</h1><p>Your account at {{app_name}} has been deleted as you asked. It is no longer possible to sign in to it, and the data on the account has been removed.</p><p><strong>What stays:</strong> the data recorded in orders, bookings and appointments (including your name, address, phone number and the numbers you gave with an order) and your message opt-outs, if you made any.</p><p><strong>Why:</strong> tax and accounting law requires it, and the data is also needed to pursue or defend claims. We keep it for the period required by law.</p><p>The record that this message was sent, including the email address, is removed after 90 days.</p><p>For questions about the data we keep, contact {{app_name}}: {{contact}}</p><p>Best regards,<br>The {{app_name}} Team</p>',
                    'text_body' => 'Hello, your account at {{app_name}} has been deleted as you asked. It is no longer possible to sign in to it, and the data on the account has been removed. What stays: the data recorded in orders, bookings and appointments (including your name, address, phone number and the numbers you gave with an order) and your message opt-outs, if you made any. Why: tax and accounting law requires it, and the data is also needed to pursue or defend claims. We keep it for the period required by law. The record that this message was sent, including the email address, is removed after 90 days. For questions about the data we keep, contact {{app_name}}: {{contact}} Best regards, The {{app_name}} Team',
                    'variables' => ['app_name', 'contact'],
                ],
            ],
        ];
    }
};
