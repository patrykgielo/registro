<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\TemplateKey;
use App\Models\EmailTemplate;
use Illuminate\Database\Seeder;

/**
 * Email Template Seeder
 *
 * Seeds transactional email templates (production lookup data).
 *
 * Creates 28 email templates covering 14 event types in 2 languages (PL, EN):
 * - user-registered, user-email-verified, password-reset-requested
 * - appointment-booked, appointment-confirmed, appointment-reminder-24h
 * - appointment-reminder-2h, appointment-cancelled, appointment-completed
 * - appointment-rescheduled, appointment-no-show, appointment-feedback
 * - payment-received, payment-failed
 *
 * Each template includes:
 * - HTML body (rich email with styling)
 * - Plain text body (fallback)
 * - Subject line with variable placeholders
 * - Blade view path for custom rendering
 *
 * This seeder is idempotent - can be run multiple times safely.
 */
class EmailTemplateSeeder extends Seeder
{
    /**
     * Seed email templates for all transactional emails.
     */
    public function run(): void
    {
        $templates = [
            // 1. User Registered - Welcome Email
            [
                'key' => TemplateKey::USER_REGISTERED->value,
                'language' => 'pl',
                'subject' => 'Witamy w {{app_name}}!',
                'html_body' => '<h1>Witaj {{user_name}}!</h1><p>Dziękujemy za rejestrację w {{app_name}}.</p><p>Twój adres email: <strong>{{user_email}}</strong></p><p>Cieszymy się, że do nas dołączyłeś!</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Witaj {{user_name}}! Dziękujemy za rejestrację w {{app_name}}. Twój adres email: {{user_email}}. Cieszymy się, że do nas dołączyłeś! Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.user-registered-pl',
                'variables' => ['user_name', 'app_name', 'user_email'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::USER_REGISTERED->value,
                'language' => 'en',
                'subject' => 'Welcome to {{app_name}}!',
                'html_body' => '<h1>Hello {{user_name}}!</h1><p>Thank you for registering with {{app_name}}.</p><p>Your email address: <strong>{{user_email}}</strong></p><p>We are excited to have you on board!</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{user_name}}! Thank you for registering with {{app_name}}. Your email address: {{user_email}}. We are excited to have you on board! Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.user-registered-en',
                'variables' => ['user_name', 'app_name', 'user_email'],
                'active' => true,
            ],

            // 2. Password Reset
            [
                'key' => TemplateKey::PASSWORD_RESET->value,
                'language' => 'pl',
                'subject' => 'Resetowanie hasła - {{app_name}}',
                'html_body' => '<h1>Witaj {{user_name}},</h1><p>Otrzymaliśmy prośbę o zresetowanie hasła do Twojego konta.</p><p><a href="{{reset_url}}" style="background-color: #4CAF50; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Zresetuj hasło</a></p><p>Jeśli nie prosiłeś o zmianę hasła, zignoruj tę wiadomość.</p><p>Link jest ważny przez {{expires_in}} minut.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Witaj {{user_name}}, Otrzymaliśmy prośbę o zresetowanie hasła do Twojego konta. Kliknij link: {{reset_url}}. Jeśli nie prosiłeś o zmianę hasła, zignoruj tę wiadomość. Link jest ważny przez {{expires_in}} minut. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.password-reset-pl',
                'variables' => ['user_name', 'app_name', 'reset_url', 'expires_in'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::PASSWORD_RESET->value,
                'language' => 'en',
                'subject' => 'Password Reset - {{app_name}}',
                'html_body' => '<h1>Hello {{user_name}},</h1><p>We received a request to reset your password.</p><p><a href="{{reset_url}}" style="background-color: #4CAF50; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Reset Password</a></p><p>If you did not request a password reset, please ignore this email.</p><p>This link is valid for {{expires_in}} minutes.</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{user_name}}, We received a request to reset your password. Click here: {{reset_url}}. If you did not request a password reset, please ignore this email. This link is valid for {{expires_in}} minutes. Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.password-reset-en',
                'variables' => ['user_name', 'app_name', 'reset_url', 'expires_in'],
                'active' => true,
            ],

            // Password of a super-admin reset: to the account and to the operator's address
            [
                'key' => TemplateKey::SUPER_ADMIN_PASSWORD_RESET->value,
                'language' => 'pl',
                'subject' => 'Hasło do panelu platformy zostało zmienione — {{account_email}}',
                'html_body' => '<h1>Hasło do panelu platformy zostało zmienione</h1><p>Ktoś ustawił nowe hasło do konta <strong>{{account_email}}</strong>, korzystając z linku wysłanego mailem.</p><p><strong>Kiedy:</strong> {{reset_at}}<br><strong>Adres IP:</strong> {{ip_address}}</p><p>Zmiana hasła nikogo nie zalogowała. Jeśli logowanie dwuetapowe jest już włączone, samo hasło nie wystarczy do wejścia.</p><p><strong>Jeśli to zmiana zrobiona przez Państwa,</strong> nie trzeba nic robić.</p><p><strong>Jeśli nie:</strong></p><ol><li>Zmienić hasło do skrzynki {{account_email}}. Ktoś prawdopodobnie czyta w niej wiadomości.</li><li>Ustawić nowe hasło do panelu: <a href="{{reset_url}}">{{reset_url}}</a></li><li>Nikomu nie podawać kodu z telefonu ani kodów odzyskiwania.</li></ol><p>Wiadomość automatyczna z {{app_name}}.</p>',
                'text_body' => "Hasło do panelu platformy zostało zmienione.\n\nKtoś ustawił nowe hasło do konta {{account_email}}, korzystając z linku wysłanego mailem.\n\nKiedy: {{reset_at}}\nAdres IP: {{ip_address}}\n\nZmiana hasła nikogo nie zalogowała. Jeśli logowanie dwuetapowe jest już włączone, samo hasło nie wystarczy do wejścia.\n\nJeśli to zmiana zrobiona przez Państwa, nie trzeba nic robić.\n\nJeśli nie:\n1. Zmienić hasło do skrzynki {{account_email}}. Ktoś prawdopodobnie czyta w niej wiadomości.\n2. Ustawić nowe hasło do panelu: {{reset_url}}\n3. Nikomu nie podawać kodu z telefonu ani kodów odzyskiwania.\n\nWiadomość automatyczna z {{app_name}}.",
                'blade_path' => null,
                'variables' => ['account_email', 'reset_at', 'ip_address', 'reset_url', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::SUPER_ADMIN_PASSWORD_RESET->value,
                'language' => 'en',
                'subject' => 'The platform panel password was changed — {{account_email}}',
                'html_body' => '<h1>The platform panel password was changed</h1><p>Somebody set a new password for <strong>{{account_email}}</strong> with the link sent by email.</p><p><strong>When:</strong> {{reset_at}}<br><strong>IP address:</strong> {{ip_address}}</p><p>The change did not sign anybody in. If two-step sign-in is already on, the password alone does not open the panel.</p><p><strong>If this was you,</strong> there is nothing to do.</p><p><strong>If it was not:</strong></p><ol><li>Change the password of the {{account_email}} mailbox. Somebody is probably reading it.</li><li>Set a new panel password: <a href="{{reset_url}}">{{reset_url}}</a></li><li>Give nobody the code from the phone or the recovery codes.</li></ol><p>Sent automatically by {{app_name}}.</p>',
                'text_body' => "The platform panel password was changed.\n\nSomebody set a new password for {{account_email}} with the link sent by email.\n\nWhen: {{reset_at}}\nIP address: {{ip_address}}\n\nThe change did not sign anybody in. If two-step sign-in is already on, the password alone does not open the panel.\n\nIf this was you, there is nothing to do.\n\nIf it was not:\n1. Change the password of the {{account_email}} mailbox. Somebody is probably reading it.\n2. Set a new panel password: {{reset_url}}\n3. Give nobody the code from the phone or the recovery codes.\n\nSent automatically by {{app_name}}.",
                'blade_path' => null,
                'variables' => ['account_email', 'reset_at', 'ip_address', 'reset_url', 'app_name'],
                'active' => true,
            ],

            // 3. Appointment Created - Confirmation
            [
                'key' => TemplateKey::APPOINTMENT_CREATED->value,
                'language' => 'pl',
                'subject' => 'Potwierdzenie rezerwacji - {{service_name}}',
                'html_body' => '<h1>Cześć {{customer_name}}!</h1><p>Twoja rezerwacja na usługę <strong>{{service_name}}</strong> została potwierdzona.</p><p><strong>Data:</strong> {{appointment_date}}<br><strong>Godzina:</strong> {{appointment_time}}<br><strong>Lokalizacja:</strong> {{location_address}}</p><p>Do zobaczenia!</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Cześć {{customer_name}}! Twoja rezerwacja na usługę {{service_name}} została potwierdzona. Data: {{appointment_date}}, Godzina: {{appointment_time}}, Lokalizacja: {{location_address}}. Do zobaczenia! Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.appointment-created-pl',
                'variables' => ['customer_name', 'service_name', 'appointment_date', 'appointment_time', 'location_address', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::APPOINTMENT_CREATED->value,
                'language' => 'en',
                'subject' => 'Appointment Confirmation - {{service_name}}',
                'html_body' => '<h1>Hello {{customer_name}}!</h1><p>Your appointment for <strong>{{service_name}}</strong> is confirmed.</p><p><strong>Date:</strong> {{appointment_date}}<br><strong>Time:</strong> {{appointment_time}}<br><strong>Location:</strong> {{location_address}}</p><p>See you soon!</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{customer_name}}! Your appointment for {{service_name}} is confirmed. Date: {{appointment_date}}, Time: {{appointment_time}}, Location: {{location_address}}. See you soon! Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.appointment-created-en',
                'variables' => ['customer_name', 'service_name', 'appointment_date', 'appointment_time', 'location_address', 'app_name'],
                'active' => true,
            ],

            // 4. Appointment Rescheduled
            [
                'key' => TemplateKey::APPOINTMENT_RESCHEDULED->value,
                'language' => 'pl',
                'subject' => 'Zmiana terminu rezerwacji - {{service_name}}',
                'html_body' => '<h1>Cześć {{customer_name}},</h1><p>Informujemy, że termin Twojej rezerwacji uległ zmianie.</p><p><strong>Nowy termin:</strong><br>Data: {{appointment_date}}<br>Godzina: {{appointment_time}}<br>Lokalizacja: {{location_address}}</p><p>Jeśli masz pytania, skontaktuj się z nami.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Cześć {{customer_name}}, Informujemy, że termin Twojej rezerwacji uległ zmianie. Nowy termin: Data: {{appointment_date}}, Godzina: {{appointment_time}}, Lokalizacja: {{location_address}}. Jeśli masz pytania, skontaktuj się z nami. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.appointment-rescheduled-pl',
                'variables' => ['customer_name', 'service_name', 'appointment_date', 'appointment_time', 'location_address', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::APPOINTMENT_RESCHEDULED->value,
                'language' => 'en',
                'subject' => 'Appointment Rescheduled - {{service_name}}',
                'html_body' => '<h1>Hello {{customer_name}},</h1><p>We would like to inform you that your appointment has been rescheduled.</p><p><strong>New schedule:</strong><br>Date: {{appointment_date}}<br>Time: {{appointment_time}}<br>Location: {{location_address}}</p><p>If you have any questions, please contact us.</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{customer_name}}, We would like to inform you that your appointment has been rescheduled. New schedule: Date: {{appointment_date}}, Time: {{appointment_time}}, Location: {{location_address}}. If you have any questions, please contact us. Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.appointment-rescheduled-en',
                'variables' => ['customer_name', 'service_name', 'appointment_date', 'appointment_time', 'location_address', 'app_name'],
                'active' => true,
            ],

            // 5. Appointment Cancelled
            [
                'key' => TemplateKey::APPOINTMENT_CANCELLED->value,
                'language' => 'pl',
                'subject' => 'Anulowanie rezerwacji - {{service_name}}',
                'html_body' => '<h1>Cześć {{customer_name}},</h1><p>Twoja rezerwacja na usługę <strong>{{service_name}}</strong> została anulowana.</p><p><strong>Szczegóły anulowanej rezerwacji:</strong><br>Data: {{appointment_date}}<br>Godzina: {{appointment_time}}</p><p>Mamy nadzieję, że skorzystasz z naszych usług w przyszłości.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Cześć {{customer_name}}, Twoja rezerwacja na usługę {{service_name}} została anulowana. Szczegóły: Data: {{appointment_date}}, Godzina: {{appointment_time}}. Mamy nadzieję, że skorzystasz z naszych usług w przyszłości. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.appointment-cancelled-pl',
                'variables' => ['customer_name', 'service_name', 'appointment_date', 'appointment_time', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::APPOINTMENT_CANCELLED->value,
                'language' => 'en',
                'subject' => 'Appointment Cancelled - {{service_name}}',
                'html_body' => '<h1>Hello {{customer_name}},</h1><p>Your appointment for <strong>{{service_name}}</strong> has been cancelled.</p><p><strong>Cancelled appointment details:</strong><br>Date: {{appointment_date}}<br>Time: {{appointment_time}}</p><p>We hope to see you again in the future.</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{customer_name}}, Your appointment for {{service_name}} has been cancelled. Details: Date: {{appointment_date}}, Time: {{appointment_time}}. We hope to see you again in the future. Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.appointment-cancelled-en',
                'variables' => ['customer_name', 'service_name', 'appointment_date', 'appointment_time', 'app_name'],
                'active' => true,
            ],

            // 6. Appointment Reminder - 24 Hours
            [
                'key' => TemplateKey::APPOINTMENT_REMINDER_24H->value,
                'language' => 'pl',
                'subject' => 'Przypomnienie: Jutro Twoja rezerwacja - {{service_name}}',
                'html_body' => '<h1>Cześć {{customer_name}}!</h1><p>Przypominamy, że jutro masz zaplanowaną wizytę.</p><p><strong>Szczegóły:</strong><br>Usługa: {{service_name}}<br>Data: {{appointment_date}}<br>Godzina: {{appointment_time}}<br>Lokalizacja: {{location_address}}</p><p>Do zobaczenia!</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Cześć {{customer_name}}! Przypominamy, że jutro masz zaplanowaną wizytę. Szczegóły: Usługa: {{service_name}}, Data: {{appointment_date}}, Godzina: {{appointment_time}}, Lokalizacja: {{location_address}}. Do zobaczenia! Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.appointment-reminder-24h-pl',
                'variables' => ['customer_name', 'service_name', 'appointment_date', 'appointment_time', 'location_address', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::APPOINTMENT_REMINDER_24H->value,
                'language' => 'en',
                'subject' => 'Reminder: Tomorrow is Your Appointment - {{service_name}}',
                'html_body' => '<h1>Hello {{customer_name}}!</h1><p>This is a reminder that you have an appointment scheduled for tomorrow.</p><p><strong>Details:</strong><br>Service: {{service_name}}<br>Date: {{appointment_date}}<br>Time: {{appointment_time}}<br>Location: {{location_address}}</p><p>See you soon!</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{customer_name}}! This is a reminder that you have an appointment scheduled for tomorrow. Details: Service: {{service_name}}, Date: {{appointment_date}}, Time: {{appointment_time}}, Location: {{location_address}}. See you soon! Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.appointment-reminder-24h-en',
                'variables' => ['customer_name', 'service_name', 'appointment_date', 'appointment_time', 'location_address', 'app_name'],
                'active' => true,
            ],

            // 7. Appointment Reminder - 2 Hours
            [
                'key' => TemplateKey::APPOINTMENT_REMINDER_2H->value,
                'language' => 'pl',
                'subject' => 'Przypomnienie: Za 2 godziny Twoja rezerwacja - {{service_name}}',
                'html_body' => '<h1>Cześć {{customer_name}}!</h1><p>Przypominamy, że za 2 godziny masz zaplanowaną wizytę.</p><p><strong>Szczegóły:</strong><br>Usługa: {{service_name}}<br>Godzina: {{appointment_time}}<br>Lokalizacja: {{location_address}}</p><p>Do zobaczenia wkrótce!</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Cześć {{customer_name}}! Przypominamy, że za 2 godziny masz zaplanowaną wizytę. Szczegóły: Usługa: {{service_name}}, Godzina: {{appointment_time}}, Lokalizacja: {{location_address}}. Do zobaczenia wkrótce! Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.appointment-reminder-2h-pl',
                'variables' => ['customer_name', 'service_name', 'appointment_time', 'location_address', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::APPOINTMENT_REMINDER_2H->value,
                'language' => 'en',
                'subject' => 'Reminder: Your Appointment in 2 Hours - {{service_name}}',
                'html_body' => '<h1>Hello {{customer_name}}!</h1><p>This is a reminder that you have an appointment in 2 hours.</p><p><strong>Details:</strong><br>Service: {{service_name}}<br>Time: {{appointment_time}}<br>Location: {{location_address}}</p><p>See you very soon!</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{customer_name}}! This is a reminder that you have an appointment in 2 hours. Details: Service: {{service_name}}, Time: {{appointment_time}}, Location: {{location_address}}. See you very soon! Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.appointment-reminder-2h-en',
                'variables' => ['customer_name', 'service_name', 'appointment_time', 'location_address', 'app_name'],
                'active' => true,
            ],

            // 8. Appointment Follow-up - Thank You + Review Request
            [
                'key' => TemplateKey::APPOINTMENT_FOLLOWUP->value,
                'language' => 'pl',
                'subject' => 'Dziękujemy za skorzystanie z naszych usług!',
                'html_body' => '<h1>Cześć {{customer_name}}!</h1><p>Dziękujemy za skorzystanie z usługi <strong>{{service_name}}</strong>.</p><p>Mamy nadzieję, że jesteś zadowolony z naszej pracy. Jeśli masz chwilę, będziemy wdzięczni za zostawienie opinii.</p><p><a href="{{review_url}}" style="background-color: #2196F3; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Zostaw opinię</a></p><p>Do zobaczenia ponownie!</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Cześć {{customer_name}}! Dziękujemy za skorzystanie z usługi {{service_name}}. Mamy nadzieję, że jesteś zadowolony z naszej pracy. Jeśli masz chwilę, będziemy wdzięczni za zostawienie opinii: {{review_url}}. Do zobaczenia ponownie! Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.appointment-followup-pl',
                'variables' => ['customer_name', 'service_name', 'review_url', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::APPOINTMENT_FOLLOWUP->value,
                'language' => 'en',
                'subject' => 'Thank You for Choosing Our Services!',
                'html_body' => '<h1>Hello {{customer_name}}!</h1><p>Thank you for using our <strong>{{service_name}}</strong> service.</p><p>We hope you are satisfied with our work. If you have a moment, we would greatly appreciate your feedback.</p><p><a href="{{review_url}}" style="background-color: #2196F3; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Leave a Review</a></p><p>See you again!</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{customer_name}}! Thank you for using our {{service_name}} service. We hope you are satisfied with our work. If you have a moment, we would greatly appreciate your feedback: {{review_url}}. See you again! Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.appointment-followup-en',
                'variables' => ['customer_name', 'service_name', 'review_url', 'app_name'],
                'active' => true,
            ],

            // 9. Admin Daily Digest - Summary of New Appointments
            [
                'key' => TemplateKey::ADMIN_DAILY_DIGEST->value,
                'language' => 'pl',
                'subject' => 'Dzienny raport rezerwacji - {{date}}',
                'html_body' => '<h1>Raport dzienny</h1><p>Witaj {{admin_name}},</p><p>Oto podsumowanie nowych rezerwacji z dnia <strong>{{date}}</strong>:</p><p><strong>Liczba nowych rezerwacji:</strong> {{appointment_count}}</p><p>{{appointment_list}}</p><p>Zaloguj się do panelu administracyjnego, aby zobaczyć szczegóły.</p><p>Pozdrawiamy,<br>System {{app_name}}</p>',
                'text_body' => 'Raport dzienny. Witaj {{admin_name}}, Oto podsumowanie nowych rezerwacji z dnia {{date}}: Liczba nowych rezerwacji: {{appointment_count}}. {{appointment_list}}. Zaloguj się do panelu administracyjnego, aby zobaczyć szczegóły. Pozdrawiamy, System {{app_name}}',
                'blade_path' => 'emails.admin-daily-digest-pl',
                'variables' => ['admin_name', 'date', 'appointment_count', 'appointment_list', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::ADMIN_DAILY_DIGEST->value,
                'language' => 'en',
                'subject' => 'Daily Appointment Report - {{date}}',
                'html_body' => '<h1>Daily Report</h1><p>Hello {{admin_name}},</p><p>Here is a summary of new appointments for <strong>{{date}}</strong>:</p><p><strong>Number of new appointments:</strong> {{appointment_count}}</p><p>{{appointment_list}}</p><p>Log in to the admin panel to see details.</p><p>Best regards,<br>{{app_name}} System</p>',
                'text_body' => 'Daily Report. Hello {{admin_name}}, Here is a summary of new appointments for {{date}}: Number of new appointments: {{appointment_count}}. {{appointment_list}}. Log in to the admin panel to see details. Best regards, {{app_name}} System',
                'blade_path' => 'emails.admin-daily-digest-en',
                'variables' => ['admin_name', 'date', 'appointment_count', 'appointment_list', 'app_name'],
                'active' => true,
            ],

            // =================================================================
            // PROFILE FEATURE TEMPLATES (10 templates: 5 types × 2 languages)
            // =================================================================

            // 10. Email Change Requested - Sent to OLD email
            [
                'key' => TemplateKey::EMAIL_CHANGE_REQUESTED->value,
                'language' => 'pl',
                'subject' => 'Żądanie zmiany adresu email - {{app_name}}',
                'html_body' => '<h1>Cześć {{customer_name}},</h1><p>Otrzymaliśmy żądanie zmiany adresu email Twojego konta na: <strong>{{new_email}}</strong></p><p>Jeśli to nie Ty złożyłeś to żądanie, możesz je anulować w ustawieniach profilu:</p><p><a href="{{cancel_url}}" style="background-color: #EF4444; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Anuluj zmianę</a></p><p>Jeśli to Ty, poczekaj na email weryfikacyjny wysłany na nowy adres.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Cześć {{customer_name}}, Otrzymaliśmy żądanie zmiany adresu email Twojego konta na: {{new_email}}. Jeśli to nie Ty, anuluj zmianę: {{cancel_url}}. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.email-change-requested-pl',
                'variables' => ['customer_name', 'new_email', 'cancel_url', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::EMAIL_CHANGE_REQUESTED->value,
                'language' => 'en',
                'subject' => 'Email Change Request - {{app_name}}',
                'html_body' => '<h1>Hello {{customer_name}},</h1><p>We received a request to change your email address to: <strong>{{new_email}}</strong></p><p>If you did not make this request, you can cancel it in your profile settings:</p><p><a href="{{cancel_url}}" style="background-color: #EF4444; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Cancel Change</a></p><p>If this was you, please wait for the verification email sent to the new address.</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{customer_name}}, We received a request to change your email address to: {{new_email}}. If you did not make this request, cancel it here: {{cancel_url}}. Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.email-change-requested-en',
                'variables' => ['customer_name', 'new_email', 'cancel_url', 'app_name'],
                'active' => true,
            ],

            // 11. Email Change Verification - Sent to NEW email
            [
                'key' => TemplateKey::EMAIL_CHANGE_VERIFICATION->value,
                'language' => 'pl',
                'subject' => 'Potwierdź nowy adres email - {{app_name}}',
                'html_body' => '<h1>Cześć {{customer_name}},</h1><p>Aby potwierdzić zmianę adresu email, kliknij poniższy przycisk:</p><p><a href="{{verification_url}}" style="background-color: #22C55E; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Potwierdź adres email</a></p><p>Link jest ważny przez {{expires_in}}.</p><p>Jeśli nie zainicjowałeś tej zmiany, zignoruj tę wiadomość.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Cześć {{customer_name}}, Aby potwierdzić zmianę adresu email, kliknij link: {{verification_url}}. Link jest ważny przez {{expires_in}}. Jeśli nie zainicjowałeś tej zmiany, zignoruj tę wiadomość. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.email-change-verification-pl',
                'variables' => ['customer_name', 'verification_url', 'expires_in', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::EMAIL_CHANGE_VERIFICATION->value,
                'language' => 'en',
                'subject' => 'Confirm Your New Email Address - {{app_name}}',
                'html_body' => '<h1>Hello {{customer_name}},</h1><p>To confirm your email address change, please click the button below:</p><p><a href="{{verification_url}}" style="background-color: #22C55E; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Confirm Email Address</a></p><p>This link is valid for {{expires_in}}.</p><p>If you did not initiate this change, please ignore this email.</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{customer_name}}, To confirm your email address change, click here: {{verification_url}}. This link is valid for {{expires_in}}. If you did not initiate this change, please ignore this email. Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.email-change-verification-en',
                'variables' => ['customer_name', 'verification_url', 'expires_in', 'app_name'],
                'active' => true,
            ],

            // 12. Email Change Completed - Sent to OLD email
            [
                'key' => TemplateKey::EMAIL_CHANGE_COMPLETED->value,
                'language' => 'pl',
                'subject' => 'Adres email został zmieniony - {{app_name}}',
                'html_body' => '<h1>Cześć {{customer_name}},</h1><p>Twój adres email został pomyślnie zmieniony na: <strong>{{new_email}}</strong></p><p>Jeśli to nie Ty dokonałeś tej zmiany, natychmiast skontaktuj się z nami.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Cześć {{customer_name}}, Twój adres email został pomyślnie zmieniony na: {{new_email}}. Jeśli to nie Ty dokonałeś tej zmiany, natychmiast skontaktuj się z nami. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.email-change-completed-pl',
                'variables' => ['customer_name', 'new_email', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::EMAIL_CHANGE_COMPLETED->value,
                'language' => 'en',
                'subject' => 'Email Address Changed - {{app_name}}',
                'html_body' => '<h1>Hello {{customer_name}},</h1><p>Your email address has been successfully changed to: <strong>{{new_email}}</strong></p><p>If you did not make this change, please contact us immediately.</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{customer_name}}, Your email address has been successfully changed to: {{new_email}}. If you did not make this change, please contact us immediately. Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.email-change-completed-en',
                'variables' => ['customer_name', 'new_email', 'app_name'],
                'active' => true,
            ],

            // 13. Account Deletion Requested
            [
                'key' => TemplateKey::ACCOUNT_DELETION_REQUESTED->value,
                'language' => 'pl',
                'subject' => 'Potwierdź usunięcie konta - {{app_name}}',
                'html_body' => '<h1>Cześć {{customer_name}},</h1><p>Otrzymaliśmy prośbę o usunięcie Twojego konta w {{app_name}}. Po potwierdzeniu tej operacji nie można cofnąć.</p><p><strong>Co zniknie:</strong> dane z konta (imię i nazwisko, adres e-mail, telefon, adresy, dane firmy i numery identyfikacyjne z profilu), zapisane adresy i pojazdy, koszyki bez zamówienia oraz historia wysłanych do Ciebie wiadomości. Na to konto nie będzie można się zalogować.</p><p><strong>Co zostaje:</strong> dane zapisane w zamówieniach, rezerwacjach i wizytach, przez okres wymagany przepisami prawa.</p><p>Link jest ważny przez {{expires_in}} i działa tylko po zalogowaniu na to konto. Samo otwarcie strony niczego nie usuwa.</p><p><a href="{{confirm_url}}" style="background-color: #EF4444; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Przejdź do usunięcia konta</a></p><p><a href="{{cancel_url}}" style="background-color: #6B7280; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Anuluj prośbę</a></p><p>Jeśli to nie Twoja prośba, zmień hasło. Bez Twojego potwierdzenia konto nie zostanie usunięte.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Cześć {{customer_name}}, otrzymaliśmy prośbę o usunięcie Twojego konta w {{app_name}}. Po potwierdzeniu tej operacji nie można cofnąć. Co zniknie: dane z konta (imię i nazwisko, adres e-mail, telefon, adresy, dane firmy i numery identyfikacyjne z profilu), zapisane adresy i pojazdy, koszyki bez zamówienia oraz historia wysłanych do Ciebie wiadomości. Na to konto nie będzie można się zalogować. Co zostaje: dane zapisane w zamówieniach, rezerwacjach i wizytach, przez okres wymagany przepisami prawa. Link jest ważny przez {{expires_in}} i działa tylko po zalogowaniu na to konto: {{confirm_url}} Aby anulować prośbę: {{cancel_url}} Jeśli to nie Twoja prośba, zmień hasło. Bez Twojego potwierdzenia konto nie zostanie usunięte. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.account-deletion-requested-pl',
                'variables' => ['customer_name', 'app_name', 'confirm_url', 'cancel_url', 'expires_in'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::ACCOUNT_DELETION_REQUESTED->value,
                'language' => 'en',
                'subject' => 'Confirm the deletion of your account - {{app_name}}',
                'html_body' => '<h1>Hello {{customer_name}},</h1><p>We received a request to delete your account at {{app_name}}. Once you confirm it, this cannot be undone.</p><p><strong>What will be removed:</strong> the data on your account (name, email address, phone number, addresses, company details and identification numbers from your profile), saved addresses and vehicles, carts that never became an order and the history of messages sent to you. It will no longer be possible to sign in to this account.</p><p><strong>What stays:</strong> the data recorded in orders, bookings and appointments, for the period required by law.</p><p>The link is valid for {{expires_in}} and works only when you are signed in to this account. Opening the page alone removes nothing.</p><p><a href="{{confirm_url}}" style="background-color: #EF4444; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Go to account deletion</a></p><p><a href="{{cancel_url}}" style="background-color: #6B7280; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Cancel the request</a></p><p>If you did not ask for this, change your password. Your account will not be deleted without your confirmation.</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{customer_name}}, we received a request to delete your account at {{app_name}}. Once you confirm it, this cannot be undone. What will be removed: the data on your account (name, email address, phone number, addresses, company details and identification numbers from your profile), saved addresses and vehicles, carts that never became an order and the history of messages sent to you. It will no longer be possible to sign in to this account. What stays: the data recorded in orders, bookings and appointments, for the period required by law. The link is valid for {{expires_in}} and works only when you are signed in to this account: {{confirm_url}} To cancel the request: {{cancel_url}} If you did not ask for this, change your password. Your account will not be deleted without your confirmation. Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.account-deletion-requested-en',
                'variables' => ['customer_name', 'app_name', 'confirm_url', 'cancel_url', 'expires_in'],
                'active' => true,
            ],

            // 14. Account Deletion Completed
            [
                'key' => TemplateKey::ACCOUNT_DELETION_COMPLETED->value,
                'language' => 'pl',
                'subject' => 'Twoje konto zostało usunięte - {{app_name}}',
                'html_body' => '<h1>Dzień dobry,</h1><p>Twoje konto w {{app_name}} zostało usunięte na Twoją prośbę. Nie można się już na nie zalogować, a dane z konta zostały usunięte.</p><p><strong>Co zostaje:</strong> dane zapisane w zamówieniach, rezerwacjach i wizytach (między innymi imię i nazwisko, adres, telefon i numery podane przy zamówieniu) oraz rezygnacje z wiadomości, jeśli były złożone.</p><p><strong>Dlaczego:</strong> wymagają tego przepisy podatkowe i o rachunkowości, a dane są też potrzebne do dochodzenia lub obrony roszczeń. Przechowujemy je przez okres wymagany prawem.</p><p>Zapis o wysłaniu tej wiadomości, razem z adresem e-mail, znika po 90 dniach.</p><p>W sprawie zachowanych danych skontaktuj się z firmą {{app_name}}: {{contact}}</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Dzień dobry, Twoje konto w {{app_name}} zostało usunięte na Twoją prośbę. Nie można się już na nie zalogować, a dane z konta zostały usunięte. Co zostaje: dane zapisane w zamówieniach, rezerwacjach i wizytach (między innymi imię i nazwisko, adres, telefon i numery podane przy zamówieniu) oraz rezygnacje z wiadomości, jeśli były złożone. Dlaczego: wymagają tego przepisy podatkowe i o rachunkowości, a dane są też potrzebne do dochodzenia lub obrony roszczeń. Przechowujemy je przez okres wymagany prawem. Zapis o wysłaniu tej wiadomości, razem z adresem e-mail, znika po 90 dniach. W sprawie zachowanych danych skontaktuj się z firmą {{app_name}}: {{contact}} Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => 'emails.account-deletion-completed-pl',
                'variables' => ['app_name', 'contact'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::ACCOUNT_DELETION_COMPLETED->value,
                'language' => 'en',
                'subject' => 'Your account has been deleted - {{app_name}}',
                'html_body' => '<h1>Hello,</h1><p>Your account at {{app_name}} has been deleted as you asked. It is no longer possible to sign in to it, and the data on the account has been removed.</p><p><strong>What stays:</strong> the data recorded in orders, bookings and appointments (including your name, address, phone number and the numbers you gave with an order) and your message opt-outs, if you made any.</p><p><strong>Why:</strong> tax and accounting law requires it, and the data is also needed to pursue or defend claims. We keep it for the period required by law.</p><p>The record that this message was sent, including the email address, is removed after 90 days.</p><p>For questions about the data we keep, contact {{app_name}}: {{contact}}</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello, your account at {{app_name}} has been deleted as you asked. It is no longer possible to sign in to it, and the data on the account has been removed. What stays: the data recorded in orders, bookings and appointments (including your name, address, phone number and the numbers you gave with an order) and your message opt-outs, if you made any. Why: tax and accounting law requires it, and the data is also needed to pursue or defend claims. We keep it for the period required by law. The record that this message was sent, including the email address, is removed after 90 days. For questions about the data we keep, contact {{app_name}}: {{contact}} Best regards, The {{app_name}} Team',
                'blade_path' => 'emails.account-deletion-completed-en',
                'variables' => ['app_name', 'contact'],
                'active' => true,
            ],

            // Order Accepted Offline - Customer Confirmation, "pay at pickup" (Polish)
            [
                'key' => TemplateKey::ORDER_ACCEPTED_OFFLINE->value,
                'language' => 'pl',
                'subject' => 'Zamówienie #{{order_number}} przyjęte — zapłata przy odbiorze — {{app_name}}',
                'html_body' => '<h1>Zamówienie przyjęte!</h1><p>Dzień dobry, {{customer_name}}!</p><p>Zamówienie numer <strong>#{{order_number}}</strong> zostało zarezerwowane. Płatność przy odbiorze sprzętu — gotówką lub przelewem. Poniżej przesyłamy szczegóły wynajmu:</p>{{items_list_html}}<p style="margin-top:16px;"><strong>Do zapłaty przy odbiorze:</strong> {{total_amount}} zł</p>{{deposit_amount}}<hr style="border:none;border-top:1px solid #e5e7eb;margin:16px 0;"><p><strong>Czeka na potwierdzenie do:</strong> {{hold_until}}<br>Wyślemy e-mail, gdy potwierdzimy zamówienie. Bez potwierdzenia zostanie ono po tym czasie automatycznie anulowane.</p><p><strong>Miejsce odbioru sprzętu:</strong><br>{{pickup_address}}<br>{{pickup_phone}}</p><p>Prosimy zachować tę wiadomość — przyda się przy odbiorze sprzętu.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Szczegóły zamówienia</a></p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Zamówienie przyjęte! Dzień dobry, {{customer_name}}! Zamówienie nr #{{order_number}} zostało zarezerwowane. Płatność przy odbiorze — gotówką lub przelewem.

Sprzęt:
{{items_list_text}}

Do zapłaty przy odbiorze: {{total_amount}} zł
{{deposit_amount}}
Czeka na potwierdzenie do: {{hold_until}}. Wyślemy e-mail, gdy potwierdzimy zamówienie. Bez potwierdzenia zostanie ono po tym czasie automatycznie anulowane.

Miejsce odbioru: {{pickup_address}}
Telefon: {{pickup_phone}}

Szczegóły zamówienia: {{orders_url}}

Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'total_amount', 'hold_until', 'orders_url', 'app_name', 'items_list_html', 'items_list_text', 'deposit_amount', 'pickup_address', 'pickup_phone'],
                'active' => true,
            ],
            // Order Accepted Offline - Customer Confirmation, "pay at pickup" (English)
            [
                'key' => TemplateKey::ORDER_ACCEPTED_OFFLINE->value,
                'language' => 'en',
                'subject' => 'Order #{{order_number}} received — pay at pickup — {{app_name}}',
                'html_body' => '<h1>Order received!</h1><p>Hello {{customer_name}},</p><p>Your order number <strong>#{{order_number}}</strong> has been reserved. You will pay in cash or by bank transfer when you pick up the equipment. Here are your rental details:</p>{{items_list_html}}<p style="margin-top:16px;"><strong>Amount due at pickup:</strong> {{total_amount}} PLN</p>{{deposit_amount}}<hr style="border:none;border-top:1px solid #e5e7eb;margin:16px 0;"><p><strong>Waiting for confirmation until:</strong> {{hold_until}}<br>We will email you when we confirm the order. Without confirmation it will be cancelled automatically after this time.</p><p><strong>Equipment pickup location:</strong><br>{{pickup_address}}<br>{{pickup_phone}}</p><p>Keep this email — you will need it when collecting the equipment.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Order Details</a></p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Order received! Hello {{customer_name}}, Your order #{{order_number}} has been reserved. You will pay in cash or by bank transfer at pickup.

Items:
{{items_list_text}}

Amount due at pickup: {{total_amount}} PLN
{{deposit_amount}}
Waiting for confirmation until: {{hold_until}}. We will email you when we confirm the order. Without confirmation it will be cancelled automatically after this time.

Pickup location: {{pickup_address}}
Phone: {{pickup_phone}}

Order details: {{orders_url}}

Best regards, The {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'total_amount', 'hold_until', 'orders_url', 'app_name', 'items_list_html', 'items_list_text', 'deposit_amount', 'pickup_address', 'pickup_phone'],
                'active' => true,
            ],

            // 16. Order Paid - Customer Confirmation (Polish)
            [
                'key' => TemplateKey::ORDER_PAID->value,
                'language' => 'pl',
                'subject' => 'Potwierdzenie zamówienia #{{order_number}} — {{app_name}}',
                'html_body' => '<h1>Dziękujemy za zamówienie!</h1><p>Dzień dobry, {{customer_name}}!</p><p>Zamówienie numer <strong>#{{order_number}}</strong> zostało opłacone. Poniżej przesyłamy szczegóły wynajmu:</p>{{items_list_html}}<p style="margin-top:16px;"><strong>Suma za wynajem:</strong> {{total_amount}} zł</p>{{deposit_amount}}<hr style="border:none;border-top:1px solid #e5e7eb;margin:16px 0;"><p><strong>Miejsce odbioru sprzętu:</strong><br>{{pickup_address}}<br>{{pickup_phone}}</p><p>Prosimy zachować tę wiadomość — przyda się przy odbiorze sprzętu.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Szczegóły zamówienia</a></p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Dziękujemy za zamówienie! Dzień dobry, {{customer_name}}! Zamówienie nr #{{order_number}} zostało opłacone.

Sprzęt:
{{items_list_text}}

Suma za wynajem: {{total_amount}} zł
{{deposit_amount}}
Miejsce odbioru: {{pickup_address}}
Telefon: {{pickup_phone}}

Szczegóły zamówienia: {{orders_url}}

Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'total_amount', 'orders_url', 'app_name', 'items_list_html', 'items_list_text', 'deposit_amount', 'pickup_address', 'pickup_phone'],
                'active' => true,
            ],
            // 16. Order Paid - Customer Confirmation (English)
            [
                'key' => TemplateKey::ORDER_PAID->value,
                'language' => 'en',
                'subject' => 'Order Confirmation #{{order_number}} — {{app_name}}',
                'html_body' => '<h1>Thank you for your order!</h1><p>Hello {{customer_name}},</p><p>Your order number <strong>#{{order_number}}</strong> has been paid. Here are your rental details:</p>{{items_list_html}}<p style="margin-top:16px;"><strong>Rental total:</strong> {{total_amount}} PLN</p>{{deposit_amount}}<hr style="border:none;border-top:1px solid #e5e7eb;margin:16px 0;"><p><strong>Equipment pickup location:</strong><br>{{pickup_address}}<br>{{pickup_phone}}</p><p>Keep this email — you will need it when collecting the equipment.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Order Details</a></p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Thank you for your order! Hello {{customer_name}}, Your order #{{order_number}} has been paid.

Items:
{{items_list_text}}

Rental total: {{total_amount}} PLN
{{deposit_amount}}
Pickup location: {{pickup_address}}
Phone: {{pickup_phone}}

Order details: {{orders_url}}

Best regards, The {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'total_amount', 'orders_url', 'app_name', 'items_list_html', 'items_list_text', 'deposit_amount', 'pickup_address', 'pickup_phone'],
                'active' => true,
            ],

            // 17. Order Confirmed - Customer Notification (Polish)
            [
                'key' => TemplateKey::ORDER_CONFIRMED->value,
                'language' => 'pl',
                'subject' => 'Zamówienie #{{order_number}} zostało potwierdzone',
                'html_body' => '<h1>Zamówienie potwierdzone!</h1><p>Dzień dobry, {{customer_name}}!</p><p>Zamówienie numer <strong>#{{order_number}}</strong> zostało potwierdzone przez nasz zespół i jest w trakcie przygotowania.</p><p>Szczegóły są dostępne po zalogowaniu:</p><p><a href="{{orders_url}}" style="background-color: #2196F3; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Szczegóły zamówienia</a></p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Zamówienie potwierdzone! Dzień dobry, {{customer_name}}! Zamówienie nr #{{order_number}} zostało potwierdzone. Szczegóły zamówienia: {{orders_url}}. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'orders_url', 'app_name'],
                'active' => true,
            ],
            // 17. Order Confirmed - Customer Notification (English)
            [
                'key' => TemplateKey::ORDER_CONFIRMED->value,
                'language' => 'en',
                'subject' => 'Order #{{order_number}} Confirmed',
                'html_body' => '<h1>Order Confirmed!</h1><p>Hello {{customer_name}},</p><p>Your order number <strong>#{{order_number}}</strong> has been confirmed by our team and is being prepared.</p><p>You can check the details in your account:</p><p><a href="{{orders_url}}" style="background-color: #2196F3; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">View Order</a></p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Order Confirmed! Hello {{customer_name}}, Your order #{{order_number}} has been confirmed. View details: {{orders_url}}. Best regards, The {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'orders_url', 'app_name'],
                'active' => true,
            ],

            // 18. Order Cancelled - Customer Notification (Polish)
            [
                'key' => TemplateKey::ORDER_CANCELLED->value,
                'language' => 'pl',
                'subject' => 'Zamówienie #{{order_number}} zostało anulowane',
                'html_body' => '<h1>Zamówienie anulowane</h1><p>Dzień dobry, {{customer_name}}!</p><p>Zamówienie numer <strong>#{{order_number}}</strong> zostało anulowane.</p><p><strong>Powód:</strong> {{reason}}</p><p>W razie pytań prosimy o kontakt.</p><p>Historia zamówień jest dostępna po zalogowaniu:</p><p><a href="{{orders_url}}" style="background-color: #EF4444; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Moje zamówienia</a></p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Zamówienie anulowane. Dzień dobry, {{customer_name}}! Zamówienie nr #{{order_number}} zostało anulowane. Powód: {{reason}}. Historia zamówień: {{orders_url}}. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'reason', 'orders_url', 'app_name'],
                'active' => true,
            ],
            // 18. Order Cancelled - Customer Notification (English)
            [
                'key' => TemplateKey::ORDER_CANCELLED->value,
                'language' => 'en',
                'subject' => 'Order #{{order_number}} Cancelled',
                'html_body' => '<h1>Order Cancelled</h1><p>Hello {{customer_name}},</p><p>Your order number <strong>#{{order_number}}</strong> has been cancelled.</p><p><strong>Reason:</strong> {{reason}}</p><p>If you have any questions, please contact us.</p><p>You can view your order history in your account:</p><p><a href="{{orders_url}}" style="background-color: #EF4444; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">My Orders</a></p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Order Cancelled. Hello {{customer_name}}, Your order #{{order_number}} has been cancelled. Reason: {{reason}}. View history: {{orders_url}}. Best regards, The {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'reason', 'orders_url', 'app_name'],
                'active' => true,
            ],

            // 19. Rental Cancelled - Customer Notification (Polish)
            //
            // Missing entirely until 2026-08-23 — not in this seeder, not in any
            // migration — while RentalCancelledNotification was fully wired
            // (Rental.php dispatches RentalCancelled -> SendRentalCancelledNotification
            // -> this template). Every rental cancellation threw "template not found"
            // on every environment, including a fresh install. Variables below match
            // that notification's payload exactly; a key it sends but the template
            // omits is merely unused, but a key the TEMPLATE names and the payload
            // omits reaches the customer as a literal "{{token}}".
            [
                'key' => TemplateKey::RENTAL_CANCELLED->value,
                'language' => 'pl',
                'subject' => 'Wypożyczenie anulowane - {{service_name}}',
                'html_body' => '<h1>Wypożyczenie anulowane</h1><p>Dzień dobry, {{customer_name}}!</p><p>Wypożyczenie <strong>{{service_name}}</strong> zostało anulowane.</p><p><strong>Termin:</strong> {{start_date}} - {{end_date}}</p><p><strong>Powód:</strong> {{reason}}</p><p>W razie pytań prosimy o kontakt.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Wypożyczenie anulowane. Dzień dobry, {{customer_name}}! Wypożyczenie {{service_name}} zostało anulowane. Termin: {{start_date}} - {{end_date}}. Powód: {{reason}}. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'service_name', 'start_date', 'end_date', 'reason', 'app_name'],
                'active' => true,
            ],
            // 19. Rental Cancelled - Customer Notification (English)
            [
                'key' => TemplateKey::RENTAL_CANCELLED->value,
                'language' => 'en',
                'subject' => 'Rental Cancelled - {{service_name}}',
                'html_body' => '<h1>Rental Cancelled</h1><p>Hello {{customer_name}},</p><p>Your rental of <strong>{{service_name}}</strong> has been cancelled.</p><p><strong>Period:</strong> {{start_date}} - {{end_date}}</p><p><strong>Reason:</strong> {{reason}}</p><p>If you have any questions, please contact us.</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Rental Cancelled. Hello {{customer_name}}, Your rental of {{service_name}} has been cancelled. Period: {{start_date}} - {{end_date}}. Reason: {{reason}}. Best regards, The {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['customer_name', 'service_name', 'start_date', 'end_date', 'reason', 'app_name'],
                'active' => true,
            ],

            // 20. Order Handed Over - Customer Notification (Polish)
            [
                'key' => TemplateKey::ORDER_HANDED_OVER->value,
                'language' => 'pl',
                'subject' => 'Potwierdzenie wydania sprzętu — zamówienie #{{order_number}}',
                'html_body' => '<h1>Sprzęt został wydany</h1><p>Dzień dobry, {{customer_name}}!</p><p>Potwierdzamy, że sprzęt z zamówienia numer <strong>#{{order_number}}</strong> został przekazany:</p>{{items_list_html}}<p>Prosimy zachować tę wiadomość — to potwierdzenie odbioru sprzętu.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Szczegóły zamówienia</a></p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Sprzęt został wydany. Dzień dobry, {{customer_name}}! Potwierdzamy, że sprzęt z zamówienia nr #{{order_number}} został przekazany.

{{items_list_text}}

Prosimy zachować tę wiadomość — to potwierdzenie odbioru sprzętu.

Szczegóły zamówienia: {{orders_url}}

Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'orders_url', 'app_name', 'items_list_html', 'items_list_text'],
                'active' => true,
            ],
            // 20. Order Handed Over - Customer Notification (English)
            [
                'key' => TemplateKey::ORDER_HANDED_OVER->value,
                'language' => 'en',
                'subject' => 'Handover Confirmation — Order #{{order_number}}',
                'html_body' => '<h1>Your equipment has been handed over</h1><p>Hello {{customer_name}},</p><p>We confirm the equipment from order <strong>#{{order_number}}</strong> has been handed over to you:</p>{{items_list_html}}<p>Keep this email — it is your confirmation of receipt.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Order Details</a></p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Your equipment has been handed over. Hello {{customer_name}}, We confirm the equipment from order #{{order_number}} has been handed over to you.

{{items_list_text}}

Keep this email — it is your confirmation of receipt.

Order details: {{orders_url}}

Best regards, The {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'orders_url', 'app_name', 'items_list_html', 'items_list_text'],
                'active' => true,
            ],

            // 21. Order Returned - Customer Notification (Polish)
            [
                'key' => TemplateKey::ORDER_RETURNED->value,
                'language' => 'pl',
                'subject' => 'Potwierdzenie zwrotu sprzętu — zamówienie #{{order_number}}',
                'html_body' => '<h1>Dziękujemy za zwrot sprzętu</h1><p>Dzień dobry, {{customer_name}}!</p><p>Potwierdzamy, że sprzęt z zamówienia numer <strong>#{{order_number}}</strong> został przez nas odebrany, a wypożyczenie zostało zakończone:</p>{{items_list_html}}<p>Prosimy zachować tę wiadomość — to potwierdzenie przyjęcia zwrotu.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Szczegóły zamówienia</a></p><p>Dziękujemy za skorzystanie z naszych usług!</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Dziękujemy za zwrot sprzętu. Dzień dobry, {{customer_name}}! Potwierdzamy, że sprzęt z zamówienia nr #{{order_number}} został przez nas odebrany, a wypożyczenie zostało zakończone.

{{items_list_text}}

Prosimy zachować tę wiadomość — to potwierdzenie przyjęcia zwrotu.

Szczegóły zamówienia: {{orders_url}}

Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'orders_url', 'app_name', 'items_list_html', 'items_list_text'],
                'active' => true,
            ],
            // 21. Order Returned - Customer Notification (English)
            [
                'key' => TemplateKey::ORDER_RETURNED->value,
                'language' => 'en',
                'subject' => 'Return Confirmation — Order #{{order_number}}',
                'html_body' => '<h1>Thank you for returning your equipment</h1><p>Hello {{customer_name}},</p><p>We confirm the equipment from order <strong>#{{order_number}}</strong> has been received back and the rental is now complete:</p>{{items_list_html}}<p>Keep this email — it is your confirmation that the return was accepted.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Order Details</a></p><p>Thank you for choosing our services!</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Thank you for returning your equipment. Hello {{customer_name}}, We confirm the equipment from order #{{order_number}} has been received back and the rental is now complete.

{{items_list_text}}

Keep this email — it is your confirmation that the return was accepted.

Order details: {{orders_url}}

Best regards, The {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'orders_url', 'app_name', 'items_list_html', 'items_list_text'],
                'active' => true,
            ],

            // 19. Admin New Order - Admin/Org Owner Notification (Polish)
            // Enriched ClickUp 123k99cvc55: also fired for a pay-at-pickup order
            // (OrderAcceptedOfflineNotification's 'admin' recipient, not just
            // OrderPaidNotification's) — {{payment_note}} distinguishes the two,
            // {{items_list_html}}/pickup fields mirror the customer-facing templates.
            [
                'key' => TemplateKey::ADMIN_NEW_ORDER->value,
                'language' => 'pl',
                'subject' => 'Nowe zamówienie #{{order_number}} od {{customer_name}}',
                'html_body' => '<h1>Nowe zamówienie!</h1><p>Otrzymałeś nowe zamówienie w systemie {{app_name}}.</p><p><strong>Numer zamówienia:</strong> #{{order_number}}<br><strong>Klient:</strong> {{customer_name}}<br><strong>Kwota:</strong> {{total_amount}} zł<br><strong>Płatność:</strong> {{payment_note}}</p>{{items_list_html}}<p><strong>Odbiór:</strong><br>{{pickup_address}}<br>{{pickup_phone}}</p><p>Zaloguj się do panelu administracyjnego, aby potwierdzić zamówienie:</p><p><a href="{{admin_url}}" style="background-color: #4F46E5; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Panel administracyjny</a></p><p>Pozdrawiamy,<br>System {{app_name}}</p>',
                'text_body' => 'Nowe zamówienie! Zamówienie nr #{{order_number}} od {{customer_name}}. Kwota: {{total_amount}} zł. Płatność: {{payment_note}}.

{{items_list_text}}

Odbiór: {{pickup_address}}, tel. {{pickup_phone}}

Zaloguj się do panelu: {{admin_url}}. System {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'total_amount', 'payment_note', 'admin_url', 'app_name', 'items_list_html', 'items_list_text', 'pickup_address', 'pickup_phone'],
                'active' => true,
            ],
            // 19. Admin New Order - Admin/Org Owner Notification (English)
            [
                'key' => TemplateKey::ADMIN_NEW_ORDER->value,
                'language' => 'en',
                'subject' => 'New Order #{{order_number}} from {{customer_name}}',
                'html_body' => '<h1>New Order!</h1><p>You have received a new order in {{app_name}}.</p><p><strong>Order number:</strong> #{{order_number}}<br><strong>Customer:</strong> {{customer_name}}<br><strong>Amount:</strong> {{total_amount}} PLN<br><strong>Payment:</strong> {{payment_note}}</p>{{items_list_html}}<p><strong>Pickup:</strong><br>{{pickup_address}}<br>{{pickup_phone}}</p><p>Log in to the admin panel to confirm the order:</p><p><a href="{{admin_url}}" style="background-color: #4F46E5; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Admin Panel</a></p><p>Best regards,<br>{{app_name}} System</p>',
                'text_body' => 'New Order! Order #{{order_number}} from {{customer_name}}. Amount: {{total_amount}} PLN. Payment: {{payment_note}}.

{{items_list_text}}

Pickup: {{pickup_address}}, phone {{pickup_phone}}

Log in to admin panel: {{admin_url}}. {{app_name}} System',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'total_amount', 'payment_note', 'admin_url', 'app_name', 'items_list_html', 'items_list_text', 'pickup_address', 'pickup_phone'],
                'active' => true,
            ],

            // Order cancelled by the customer or by the system - Company Notification
            [
                'key' => TemplateKey::ADMIN_ORDER_CANCELLED->value,
                'language' => 'pl',
                'subject' => 'Anulowano zamówienie #{{order_number}}, klient: {{customer_name}}',
                'html_body' => '<h1>Zamówienie anulowane</h1><p><strong>Numer zamówienia:</strong> #{{order_number}}<br><strong>Klient:</strong> {{customer_name}}<br><strong>Kwota:</strong> {{total_amount}} zł<br><strong>Powód:</strong> {{reason}}</p>{{items_list_html}}<p>Sprzęt z tego zamówienia jest znowu wolny w tych dniach. Nie musisz nic robić.</p><p><a href="{{admin_url}}" style="background-color: #4F46E5; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Zobacz zamówienie</a></p><p>Pozdrawiamy,<br>System {{app_name}}</p>',
                'text_body' => 'Zamówienie anulowane. Zamówienie nr #{{order_number}}, klient: {{customer_name}}. Kwota: {{total_amount}} zł. Powód: {{reason}}.

{{items_list_text}}

Sprzęt z tego zamówienia jest znowu wolny w tych dniach. Nie musisz nic robić.

Zobacz zamówienie: {{admin_url}}. System {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'total_amount', 'reason', 'admin_url', 'app_name', 'items_list_html', 'items_list_text'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::ADMIN_ORDER_CANCELLED->value,
                'language' => 'en',
                'subject' => 'Order #{{order_number}} cancelled, customer: {{customer_name}}',
                'html_body' => '<h1>Order Cancelled</h1><p><strong>Order number:</strong> #{{order_number}}<br><strong>Customer:</strong> {{customer_name}}<br><strong>Amount:</strong> {{total_amount}} PLN<br><strong>Reason:</strong> {{reason}}</p>{{items_list_html}}<p>The equipment from this order is free again on these days. There is nothing you need to do.</p><p><a href="{{admin_url}}" style="background-color: #4F46E5; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">View Order</a></p><p>Best regards,<br>{{app_name}} System</p>',
                'text_body' => 'Order Cancelled. Order #{{order_number}}, customer: {{customer_name}}. Amount: {{total_amount}} PLN. Reason: {{reason}}.

{{items_list_text}}

The equipment from this order is free again on these days. There is nothing you need to do.

View order: {{admin_url}}. {{app_name}} System',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'total_amount', 'reason', 'admin_url', 'app_name', 'items_list_html', 'items_list_text'],
                'active' => true,
            ],

            // 15. Admin Created User - Password Setup (Polish)
            [
                'key' => TemplateKey::ADMIN_USER_CREATED->value,
                'language' => 'pl',
                'subject' => 'Ustaw hasło do konta - {{app_name}}',
                'html_body' => '<h1>Witaj {{user_name}}!</h1><p>Administrator właśnie utworzył dla Ciebie konto w systemie {{app_name}}.</p><p>Aby aktywować konto i zalogować się, musisz ustawić swoje hasło.</p><p style="margin: 30px 0;"><a href="{{setup_url}}" style="background: #4F46E5; color: white; padding: 12px 24px; text-decoration: none; border-radius: 6px; display: inline-block;">Ustaw hasło</a></p><p><strong>Dane dostępu:</strong><br>Email: <code>{{user_email}}</code><br>Link ważny do: {{expires_at}}</p><p style="color: #666; font-size: 14px;">Link jest ważny przez 24 godziny. Po tym czasie wygaśnie i będziesz musiał poprosić o nowy.</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Witaj {{user_name}}! Administrator właśnie utworzył dla Ciebie konto w systemie {{app_name}}. Aby aktywować konto, ustaw swoje hasło: {{setup_url}}. Email: {{user_email}}. Link ważny do: {{expires_at}}. Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['user_name', 'app_name', 'user_email', 'setup_url', 'expires_at'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::ADMIN_USER_CREATED->value,
                'language' => 'en',
                'subject' => 'Set Your Password - {{app_name}}',
                'html_body' => '<h1>Hello {{user_name}}!</h1><p>An administrator has created an account for you in {{app_name}}.</p><p>To activate your account and log in, you must set your password.</p><p style="margin: 30px 0;"><a href="{{setup_url}}" style="background: #4F46E5; color: white; padding: 12px 24px; text-decoration: none; border-radius: 6px; display: inline-block;">Set Your Password</a></p><p><strong>Login details:</strong><br>Email: <code>{{user_email}}</code><br>Link valid until: {{expires_at}}</p><p style="color: #666; font-size: 14px;">This link is valid for 24 hours. After that, you will need to request a new one.</p><p>Best regards,<br>{{app_name}} Team</p>',
                'text_body' => 'Hello {{user_name}}! An administrator has created an account for you in {{app_name}}. Set your password here: {{setup_url}}. Email: {{user_email}}. Link valid until: {{expires_at}}. Best regards, {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['user_name', 'app_name', 'user_email', 'setup_url', 'expires_at'],
                'active' => true,
            ],

            // Service Area Available - Waitlist notification
            [
                'key' => TemplateKey::SERVICE_AREA_AVAILABLE->value,
                'language' => 'pl',
                'subject' => 'Dobra wiadomość! Obsługujemy już Twój obszar - {{app_name}}',
                'html_body' => '<h1>Witaj {{name}}!</h1><p>Mamy dla Ciebie dobrą wiadomość — zaczęliśmy obsługiwać obszar, który wskazałeś na liście oczekujących.</p><p><strong>Twój adres:</strong> {{requested_address}}</p><p>Zapraszamy do skorzystania z naszych usług!</p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Witaj {{name}}! Mamy dla Ciebie dobrą wiadomość — zaczęliśmy obsługiwać obszar, który wskazałeś na liście oczekujących. Twój adres: {{requested_address}}. Zapraszamy do skorzystania z naszych usług! Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['name', 'requested_address', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::SERVICE_AREA_AVAILABLE->value,
                'language' => 'en',
                'subject' => 'Good news! We now serve your area - {{app_name}}',
                'html_body' => '<h1>Hello {{name}}!</h1><p>We have great news for you — we have started serving the area you registered on our waitlist.</p><p><strong>Your address:</strong> {{requested_address}}</p><p>We invite you to use our services!</p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Hello {{name}}! We have great news for you — we have started serving the area you registered on our waitlist. Your address: {{requested_address}}. We invite you to use our services! Best regards, The {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['name', 'requested_address', 'app_name'],
                'active' => true,
            ],

            // Rental Return Due Soon — customer notification, day before order_items.end_date
            [
                'key' => TemplateKey::RENTAL_RETURN_DUE_SOON->value,
                'language' => 'pl',
                'subject' => 'Przypomnienie: jutro zwrot sprzętu — zamówienie #{{order_number}}',
                'html_body' => '<h1>Przypomnienie o zwrocie</h1><p>Dzień dobry, {{customer_name}}!</p><p>Przypominamy, że jutro (<strong>{{return_date}}</strong>) kończy się okres wypożyczenia sprzętu <strong>{{service_name}}</strong> z zamówienia numer #{{order_number}}.</p><p>Prosimy o zwrot sprzętu w umówionym terminie.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Szczegóły zamówienia</a></p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Przypomnienie o zwrocie. Dzień dobry, {{customer_name}}! Przypominamy, że jutro ({{return_date}}) kończy się okres wypożyczenia sprzętu {{service_name}} z zamówienia nr #{{order_number}}.

Prosimy o zwrot sprzętu w umówionym terminie.

Szczegóły zamówienia: {{orders_url}}

Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'service_name', 'return_date', 'orders_url', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::RENTAL_RETURN_DUE_SOON->value,
                'language' => 'en',
                'subject' => 'Reminder: equipment return due tomorrow — Order #{{order_number}}',
                'html_body' => '<h1>Return reminder</h1><p>Hello {{customer_name}},</p><p>This is a reminder that the rental period for <strong>{{service_name}}</strong> from order #{{order_number}} ends tomorrow (<strong>{{return_date}}</strong>).</p><p>Please return the equipment on time.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Order Details</a></p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Return reminder. Hello {{customer_name}}, this is a reminder that the rental period for {{service_name}} from order #{{order_number}} ends tomorrow ({{return_date}}).

Please return the equipment on time.

Order details: {{orders_url}}

Best regards, The {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'service_name', 'return_date', 'orders_url', 'app_name'],
                'active' => true,
            ],

            // Rental Return Overdue — customer notification, end_date already passed
            [
                'key' => TemplateKey::RENTAL_RETURN_OVERDUE->value,
                'language' => 'pl',
                'subject' => 'Zwrot sprzętu po terminie — zamówienie #{{order_number}}',
                'html_body' => '<h1>Zwrot sprzętu jest po terminie</h1><p>Dzień dobry, {{customer_name}}!</p><p>Okres wypożyczenia sprzętu <strong>{{service_name}}</strong> z zamówienia numer #{{order_number}} zakończył się <strong>{{return_date}}</strong> ({{days_overdue}} dni temu), a sprzęt nie został jeszcze zwrócony.</p><p>Prosimy o jak najszybszy zwrot lub kontakt z nami.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Szczegóły zamówienia</a></p><p>Pozdrawiamy,<br>Zespół {{app_name}}</p>',
                'text_body' => 'Zwrot sprzętu jest po terminie. Dzień dobry, {{customer_name}}! Okres wypożyczenia sprzętu {{service_name}} z zamówienia nr #{{order_number}} zakończył się {{return_date}} ({{days_overdue}} dni temu), a sprzęt nie został jeszcze zwrócony.

Prosimy o jak najszybszy zwrot lub kontakt z nami.

Szczegóły zamówienia: {{orders_url}}

Pozdrawiamy, Zespół {{app_name}}',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'service_name', 'return_date', 'days_overdue', 'orders_url', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::RENTAL_RETURN_OVERDUE->value,
                'language' => 'en',
                'subject' => 'Equipment return overdue — Order #{{order_number}}',
                'html_body' => '<h1>Your equipment return is overdue</h1><p>Hello {{customer_name}},</p><p>The rental period for <strong>{{service_name}}</strong> from order #{{order_number}} ended on <strong>{{return_date}}</strong> ({{days_overdue}} days ago), and the equipment has not yet been returned.</p><p>Please return it as soon as possible, or get in touch with us.</p><p><a href="{{orders_url}}" style="background-color:#3D8A94;color:white;padding:10px 20px;text-decoration:none;border-radius:5px;display:inline-block;">Order Details</a></p><p>Best regards,<br>The {{app_name}} Team</p>',
                'text_body' => 'Your equipment return is overdue. Hello {{customer_name}}, the rental period for {{service_name}} from order #{{order_number}} ended on {{return_date}} ({{days_overdue}} days ago), and the equipment has not yet been returned.

Please return it as soon as possible, or get in touch with us.

Order details: {{orders_url}}

Best regards, The {{app_name}} Team',
                'blade_path' => null,
                'variables' => ['customer_name', 'order_number', 'service_name', 'return_date', 'days_overdue', 'orders_url', 'app_name'],
                'active' => true,
            ],

            // Inquiry from the storefront, to the company
            [
                'key' => TemplateKey::INQUIRY_RECEIVED->value,
                'language' => 'pl',
                'subject' => 'Nowe zapytanie: {{product_short}}',
                'html_body' => '<h1>Nowe zapytanie</h1><p><strong>{{product_name}}</strong></p><p>Od: {{customer_name}}<br>E-mail: {{customer_email}}<br>Telefon: {{customer_phone}}<br>Termin: {{dates}}<br>Oddział: {{location_name}}</p><p style="white-space: pre-wrap;">{{message}}</p><p>Aby odpisać klientowi, użyj przycisku Odpowiedz w swojej poczcie.</p><p><a href="{{panel_url}}">Otwórz zapytanie w panelu</a></p>',
                'text_body' => "Nowe zapytanie: {{product_name}}\n\nOd: {{customer_name}}\nE-mail: {{customer_email}}\nTelefon: {{customer_phone}}\nTermin: {{dates}}\nOddział: {{location_name}}\n\n{{message}}\n\nZapytanie w panelu: {{panel_url}}",
                'blade_path' => null,
                'variables' => ['customer_name', 'customer_email', 'customer_phone', 'product_name', 'product_short', 'dates', 'location_name', 'message', 'panel_url', 'app_name'],
                'active' => true,
            ],
            [
                'key' => TemplateKey::INQUIRY_RECEIVED->value,
                'language' => 'en',
                'subject' => 'New inquiry: {{product_short}}',
                'html_body' => '<h1>New inquiry</h1><p><strong>{{product_name}}</strong></p><p>From: {{customer_name}}<br>Email: {{customer_email}}<br>Phone: {{customer_phone}}<br>Dates: {{dates}}<br>Branch: {{location_name}}</p><p style="white-space: pre-wrap;">{{message}}</p><p>To answer the customer, use Reply in your mail program.</p><p><a href="{{panel_url}}">Open the inquiry in the panel</a></p>',
                'text_body' => "New inquiry: {{product_name}}\n\nFrom: {{customer_name}}\nEmail: {{customer_email}}\nPhone: {{customer_phone}}\nDates: {{dates}}\nBranch: {{location_name}}\n\n{{message}}\n\nThe inquiry in the panel: {{panel_url}}",
                'blade_path' => null,
                'variables' => ['customer_name', 'customer_email', 'customer_phone', 'product_name', 'product_short', 'dates', 'location_name', 'message', 'panel_url', 'app_name'],
                'active' => true,
            ],
        ];

        foreach ($templates as $template) {
            // Deliberately scoped to the GLOBAL row only (organization_id IS NULL), with the
            // tenant scope bypassed outright. In console context BelongsToOrganization's scope
            // is already a no-op (see its boot method), so an unscoped match on key+language
            // alone would find ANY row for that key+language — including a tenant's override —
            // and overwrite it with generic seed content, or (now that the unique constraint is
            // per-organization, see 2026_08_08_100001_scope_template_uniques_to_organization.php)
            // create a second global row instead of updating the existing one. Matching
            // organization_id explicitly keeps re-seeding idempotent against the global row and
            // untouchable by/for any tenant override.
            EmailTemplate::withoutGlobalScope('organization')->updateOrCreate(
                [
                    'key' => $template['key'],
                    'language' => $template['language'],
                    'organization_id' => null,
                ],
                $template
            );
        }

        $this->command->info('✓ Email templates seeded successfully ('.count($templates).' templates)');
    }
}
