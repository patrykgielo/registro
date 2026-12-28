<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * EmailTemplateSeeder runs once per stack, so existing stacks need the new key from here.
     *
     * The check is explicit because a unique index does not stop a second row whose
     * organization_id is NULL.
     */
    public function up(): void
    {
        foreach (self::templates() as $template) {
            $exists = DB::table('email_templates')
                ->where('key', 'inquiry-received')
                ->where('language', $template['language'])
                ->whereNull('organization_id')
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('email_templates')->insert($template + [
                'organization_id' => null,
                'key' => 'inquiry-received',
                'variables' => json_encode(['customer_name', 'customer_email', 'customer_phone', 'product_name', 'product_short', 'dates', 'location_name', 'message', 'panel_url', 'app_name']),
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** Global rows only, never a company's own version. */
    public function down(): void
    {
        DB::table('email_templates')
            ->where('key', 'inquiry-received')
            ->whereNull('organization_id')
            ->delete();
    }

    private static function templates(): array
    {
        return [
            [
                'language' => 'pl',
                'subject' => 'Nowe zapytanie: {{product_short}}',
                'html_body' => '<h1>Nowe zapytanie</h1><p><strong>{{product_name}}</strong></p><p>Od: {{customer_name}}<br>E-mail: {{customer_email}}<br>Telefon: {{customer_phone}}<br>Termin: {{dates}}<br>Oddział: {{location_name}}</p><p style="white-space: pre-wrap;">{{message}}</p><p>Aby odpisać klientowi, użyj przycisku Odpowiedz w swojej poczcie.</p><p><a href="{{panel_url}}">Otwórz zapytanie w panelu</a></p>',
                'text_body' => "Nowe zapytanie: {{product_name}}\n\nOd: {{customer_name}}\nE-mail: {{customer_email}}\nTelefon: {{customer_phone}}\nTermin: {{dates}}\nOddział: {{location_name}}\n\n{{message}}\n\nZapytanie w panelu: {{panel_url}}",
            ],
            [
                'language' => 'en',
                'subject' => 'New inquiry: {{product_short}}',
                'html_body' => '<h1>New inquiry</h1><p><strong>{{product_name}}</strong></p><p>From: {{customer_name}}<br>Email: {{customer_email}}<br>Phone: {{customer_phone}}<br>Dates: {{dates}}<br>Branch: {{location_name}}</p><p style="white-space: pre-wrap;">{{message}}</p><p>To answer the customer, use Reply in your mail program.</p><p><a href="{{panel_url}}">Open the inquiry in the panel</a></p>',
                'text_body' => "New inquiry: {{product_name}}\n\nFrom: {{customer_name}}\nEmail: {{customer_email}}\nPhone: {{customer_phone}}\nDates: {{dates}}\nBranch: {{location_name}}\n\n{{message}}\n\nThe inquiry in the panel: {{panel_url}}",
            ],
        ];
    }
};
