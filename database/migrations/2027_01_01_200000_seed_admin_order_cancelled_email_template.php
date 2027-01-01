<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The message the company gets when the customer or the system cancels an order. EmailTemplateSeeder
 * runs only when the first tenant of a stack is created, so existing stacks get the template here.
 */
return new class extends Migration
{
    private const KEY = 'admin-order-cancelled';

    public function up(): void
    {
        $templates = [
            [
                'organization_id' => null,
                'key' => self::KEY,
                'language' => 'pl',
                'subject' => 'Anulowano zamówienie #{{order_number}}, klient: {{customer_name}}',
                'html_body' => '<h1>Zamówienie anulowane</h1><p><strong>Numer zamówienia:</strong> #{{order_number}}<br><strong>Klient:</strong> {{customer_name}}<br><strong>Kwota:</strong> {{total_amount}} zł<br><strong>Powód:</strong> {{reason}}</p>{{items_list_html}}<p>Sprzęt z tego zamówienia jest znowu wolny w tych dniach. Nie musisz nic robić.</p><p><a href="{{admin_url}}" style="background-color: #4F46E5; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Zobacz zamówienie</a></p><p>Pozdrawiamy,<br>System {{app_name}}</p>',
                'text_body' => 'Zamówienie anulowane. Zamówienie nr #{{order_number}}, klient: {{customer_name}}. Kwota: {{total_amount}} zł. Powód: {{reason}}.

{{items_list_text}}

Sprzęt z tego zamówienia jest znowu wolny w tych dniach. Nie musisz nic robić.

Zobacz zamówienie: {{admin_url}}. System {{app_name}}',
                'blade_path' => null,
                'variables' => json_encode(['customer_name', 'order_number', 'total_amount', 'reason', 'admin_url', 'app_name', 'items_list_html', 'items_list_text']),
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'organization_id' => null,
                'key' => self::KEY,
                'language' => 'en',
                'subject' => 'Order #{{order_number}} cancelled, customer: {{customer_name}}',
                'html_body' => '<h1>Order Cancelled</h1><p><strong>Order number:</strong> #{{order_number}}<br><strong>Customer:</strong> {{customer_name}}<br><strong>Amount:</strong> {{total_amount}} PLN<br><strong>Reason:</strong> {{reason}}</p>{{items_list_html}}<p>The equipment from this order is free again on these days. There is nothing you need to do.</p><p><a href="{{admin_url}}" style="background-color: #4F46E5; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">View Order</a></p><p>Best regards,<br>{{app_name}} System</p>',
                'text_body' => 'Order Cancelled. Order #{{order_number}}, customer: {{customer_name}}. Amount: {{total_amount}} PLN. Reason: {{reason}}.

{{items_list_text}}

The equipment from this order is free again on these days. There is nothing you need to do.

View order: {{admin_url}}. {{app_name}} System',
                'blade_path' => null,
                'variables' => json_encode(['customer_name', 'order_number', 'total_amount', 'reason', 'admin_url', 'app_name', 'items_list_html', 'items_list_text']),
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ];

        foreach ($templates as $template) {
            DB::table('email_templates')->insertOrIgnore($template);
        }
    }

    /** Only the shared rows. A company's own version of the template stays. */
    public function down(): void
    {
        DB::table('email_templates')
            ->where('key', self::KEY)
            ->whereNull('organization_id')
            ->delete();
    }
};
