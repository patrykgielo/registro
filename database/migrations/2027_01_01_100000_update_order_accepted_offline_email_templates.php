<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The "pay at pickup" message said the order is cancelled when the hold ends. Since the company
     * confirms such orders, that is true only without a confirmation. EmailTemplateSeeder runs once
     * per stack, so existing stacks need this.
     *
     * Only this passage of the global rows is replaced: a tenant's own template stays, and so does
     * a global one whose passage was edited by hand.
     */
    public function up(): void
    {
        $this->replace(from: 0, to: 1);
    }

    public function down(): void
    {
        $this->replace(from: 1, to: 0);
    }

    private function replace(int $from, int $to): void
    {
        foreach (self::PASSAGES as $language => $columns) {
            $row = DB::table('email_templates')
                ->where('key', 'order-accepted-offline')
                ->where('language', $language)
                ->whereNull('organization_id')
                ->first();

            if ($row === null) {
                continue;
            }

            $changed = [];

            foreach ($columns as $column => $passage) {
                $text = str_replace($passage[$from], $passage[$to], $row->{$column});

                if ($text !== $row->{$column}) {
                    $changed[$column] = $text;
                }
            }

            if ($changed !== []) {
                DB::table('email_templates')->where('id', $row->id)->update([...$changed, 'updated_at' => now()]);
            }
        }
    }

    /** Language, then column, then [old, new]. */
    private const PASSAGES = [
        'pl' => [
            'html_body' => [
                '<p><strong>Rezerwacja ważna do:</strong> {{hold_until}}<br>Po tym czasie zamówienie zostanie automatycznie anulowane.</p>',
                '<p><strong>Czeka na potwierdzenie do:</strong> {{hold_until}}<br>Wyślemy Ci e-mail, gdy potwierdzimy zamówienie. Bez potwierdzenia zostanie ono po tym czasie automatycznie anulowane.</p>',
            ],
            'text_body' => [
                'Rezerwacja ważna do: {{hold_until}} — po tym czasie zamówienie zostanie automatycznie anulowane.',
                'Czeka na potwierdzenie do: {{hold_until}}. Wyślemy Ci e-mail, gdy potwierdzimy zamówienie. Bez potwierdzenia zostanie ono po tym czasie automatycznie anulowane.',
            ],
        ],
        'en' => [
            'html_body' => [
                '<p><strong>Reservation valid until:</strong> {{hold_until}}<br>After this time the order will be automatically cancelled.</p>',
                '<p><strong>Waiting for confirmation until:</strong> {{hold_until}}<br>We will email you when we confirm the order. Without confirmation it will be cancelled automatically after this time.</p>',
            ],
            'text_body' => [
                'Reservation valid until: {{hold_until}} — after this time the order will be automatically cancelled.',
                'Waiting for confirmation until: {{hold_until}}. We will email you when we confirm the order. Without confirmation it will be cancelled automatically after this time.',
            ],
        ],
    ];
};
