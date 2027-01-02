<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * The Polish order messages speak to the customer formally ("Państwo"), as decided on 2027-01-02.
     * EmailTemplateSeeder runs once per stack, so existing stacks need this.
     *
     * Only global rows that still have exactly the seeded text are changed: a message somebody edited
     * anywhere stays as it is, so the company's own sentence never ends up beside a changed greeting.
     */
    public function up(): void
    {
        foreach (self::PASSAGES as $key => $columns) {
            $row = $this->globalRow($key);

            if ($row === null) {
                continue;
            }

            if ($this->fingerprint($row->html_body, $row->text_body) !== self::OLD_TEXTS[$key]) {
                Log::warning('E-mail template left as it is: its text is not the seeded one.', ['key' => $key, 'language' => 'pl']);

                continue;
            }

            $this->write($row->id, $this->replaced($row, $columns, from: 0, to: 1));
        }
    }

    public function down(): void
    {
        foreach (self::PASSAGES as $key => $columns) {
            $row = $this->globalRow($key);
            $old = $row === null ? null : $this->replaced($row, $columns, from: 1, to: 0);

            if ($old !== null && $this->fingerprint($old['html_body'], $old['text_body']) === self::OLD_TEXTS[$key]) {
                $this->write($row->id, $old);
            }
        }
    }

    private function globalRow(string $key): ?object
    {
        return DB::table('email_templates')
            ->where('key', $key)
            ->where('language', 'pl')
            ->whereNull('organization_id')
            ->first();
    }

    /**
     * @param  array<string, list<array{string, string}>>  $columns
     * @return array<string, string>
     */
    private function replaced(object $row, array $columns, int $from, int $to): array
    {
        $texts = [];

        foreach ($columns as $column => $passages) {
            $texts[$column] = str_replace(array_column($passages, $from), array_column($passages, $to), $row->{$column});
        }

        return $texts;
    }

    /** @param array<string, string> $texts */
    private function write(int $id, array $texts): void
    {
        DB::table('email_templates')->where('id', $id)->update([...$texts, 'updated_at' => now()]);
    }

    private function fingerprint(string $html, string $text): string
    {
        return hash('sha256', $html."\n".$text);
    }

    /** SHA-256 of the HTML and the text version as EmailTemplateSeeder and the earlier migrations left them. */
    private const OLD_TEXTS = [
        'order-accepted-offline' => 'f269547e1967339a7268257690e9e213418109728b6b2bfd49b65716a7787e68',
        'order-paid' => '2e61e9773fd87f1ad2b55befb2c7c1ac5684b6d5711dd8e6d043feba3307bfde',
        'order-confirmed' => '5878314c9984d188784209f493f52d0705f24802698cebc1d1b2360bbca89dbe',
        'order-cancelled' => '9b647cd0f0eca19e4783f9d85791a454bc0b67acaee3ae44a9ddd0bc4b47a030',
        'rental-cancelled' => '961f3febeb5d3156ede8a50e6f7915e2d244317b51bb5e949fde0f1281729e82',
        'order-handed-over' => '560f3d3bbd4e61ee4ad579ff121f08a9545c0e3751c04f471ec244f455348461',
        'order-returned' => '03af81cd66e90cffa73a944ecee87560757f48860867fffa18ad8398290198d4',
        'rental-return-due-soon' => '64e8e59df63786e6ce309ab42b9a3e3648bfe93e8dd9f322523e382fef401ab6',
        'rental-return-overdue' => 'a28b5452a6fc46f8dc06a3e8306ef20800e7f1ac328add379a3ca8c2d9448ade',
        'rental-extension-approved' => '098f449a89073cac998856f93c2c71ffcb7bf5fdbf9571538cee6634317cb5e2',
        'rental-extension-rejected' => '9e9e2f68bc00acfdabc193ecbb006b403f69b8e2aa2f9981fbe0b70ef121dddf',
    ];

    /** Key, then column, then a list of [old, new]. */
    private const PASSAGES = [
        'order-accepted-offline' => [
            'html_body' => [
                ['<p>Cześć {{customer_name}},</p>', '<p>Dzień dobry, {{customer_name}}!</p>'],
                ['<p>Twoje zamówienie numer', '<p>Państwa zamówienie numer'],
                ['Zapłacisz przy odbiorze sprzętu', 'Płatność przy odbiorze sprzętu'],
                ['Poniżej znajdziesz szczegóły wynajmu:', 'Poniżej przesyłamy szczegóły wynajmu:'],
                ['Wyślemy Ci e-mail,', 'Wyślemy e-mail,'],
                ['Zachowaj tę wiadomość', 'Prosimy zachować tę wiadomość'],
            ],
            'text_body' => [
                ['Cześć {{customer_name}}, Twoje zamówienie nr', 'Dzień dobry, {{customer_name}}! Państwa zamówienie nr'],
                ['Zapłacisz przy odbiorze', 'Płatność przy odbiorze'],
                ['Wyślemy Ci e-mail,', 'Wyślemy e-mail,'],
            ],
        ],
        'order-paid' => [
            'html_body' => [
                ['<p>Cześć {{customer_name}},</p>', '<p>Dzień dobry, {{customer_name}}!</p>'],
                ['<p>Twoje zamówienie numer', '<p>Państwa zamówienie numer'],
                ['Poniżej znajdziesz szczegóły wynajmu:', 'Poniżej przesyłamy szczegóły wynajmu:'],
                ['Zachowaj tę wiadomość', 'Prosimy zachować tę wiadomość'],
            ],
            'text_body' => [
                ['Cześć {{customer_name}}, Twoje zamówienie nr', 'Dzień dobry, {{customer_name}}! Państwa zamówienie nr'],
            ],
        ],
        'order-confirmed' => [
            'html_body' => [
                ['<p>Cześć {{customer_name}},</p>', '<p>Dzień dobry, {{customer_name}}!</p>'],
                ['<p>Twoje zamówienie numer', '<p>Państwa zamówienie numer'],
                ['Możesz sprawdzić szczegóły w swoim koncie:', 'Szczegóły są dostępne na Państwa koncie:'],
                ['>Zobacz zamówienie</a>', '>Szczegóły zamówienia</a>'],
            ],
            'text_body' => [
                ['Cześć {{customer_name}}, Twoje zamówienie nr', 'Dzień dobry, {{customer_name}}! Państwa zamówienie nr'],
                ['Sprawdź szczegóły: {{orders_url}}', 'Szczegóły zamówienia: {{orders_url}}'],
            ],
        ],
        'order-cancelled' => [
            'html_body' => [
                ['<p>Cześć {{customer_name}},</p>', '<p>Dzień dobry, {{customer_name}}!</p>'],
                ['<p>Twoje zamówienie numer', '<p>Państwa zamówienie numer'],
                ['Jeśli masz pytania, skontaktuj się z nami.', 'W razie pytań prosimy o kontakt.'],
                ['Możesz sprawdzić historię zamówień w swoim koncie:', 'Historia zamówień jest dostępna na Państwa koncie:'],
            ],
            'text_body' => [
                ['Cześć {{customer_name}}, Twoje zamówienie nr', 'Dzień dobry, {{customer_name}}! Państwa zamówienie nr'],
                ['Sprawdź historię: {{orders_url}}', 'Historia zamówień: {{orders_url}}'],
            ],
        ],
        'rental-cancelled' => [
            'html_body' => [
                ['<p>Cześć {{customer_name}},</p>', '<p>Dzień dobry, {{customer_name}}!</p>'],
                ['<p>Twoje wypożyczenie', '<p>Państwa wypożyczenie'],
                ['Jeśli masz pytania, skontaktuj się z nami.', 'W razie pytań prosimy o kontakt.'],
            ],
            'text_body' => [
                ['Cześć {{customer_name}}, Twoje wypożyczenie', 'Dzień dobry, {{customer_name}}! Państwa wypożyczenie'],
            ],
        ],
        'order-handed-over' => [
            'html_body' => [
                ['Sprzęt został Ci wydany', 'Sprzęt został wydany'],
                ['<p>Cześć {{customer_name}},</p>', '<p>Dzień dobry, {{customer_name}}!</p>'],
                ['został Ci przekazany', 'został Państwu przekazany'],
                ['Zachowaj tę wiadomość', 'Prosimy zachować tę wiadomość'],
            ],
            'text_body' => [
                ['Sprzęt został Ci wydany', 'Sprzęt został wydany'],
                ['Cześć {{customer_name}}, Potwierdzamy', 'Dzień dobry, {{customer_name}}! Potwierdzamy'],
                ['został Ci przekazany', 'został Państwu przekazany'],
                ['Zachowaj tę wiadomość', 'Prosimy zachować tę wiadomość'],
            ],
        ],
        'order-returned' => [
            'html_body' => [
                ['<p>Cześć {{customer_name}},</p>', '<p>Dzień dobry, {{customer_name}}!</p>'],
                ['Zachowaj tę wiadomość', 'Prosimy zachować tę wiadomość'],
            ],
            'text_body' => [
                ['Cześć {{customer_name}}, Potwierdzamy', 'Dzień dobry, {{customer_name}}! Potwierdzamy'],
                ['Zachowaj tę wiadomość', 'Prosimy zachować tę wiadomość'],
            ],
        ],
        'rental-return-due-soon' => [
            'html_body' => [
                ['<p>Cześć {{customer_name}},</p>', '<p>Dzień dobry, {{customer_name}}!</p>'],
            ],
            'text_body' => [
                ['Cześć {{customer_name}}, przypominamy', 'Dzień dobry, {{customer_name}}! Przypominamy'],
            ],
        ],
        'rental-return-overdue' => [
            'html_body' => [
                ['<p>Cześć {{customer_name}},</p>', '<p>Dzień dobry, {{customer_name}}!</p>'],
            ],
            'text_body' => [
                ['Cześć {{customer_name}}, okres', 'Dzień dobry, {{customer_name}}! Okres'],
            ],
        ],
        'rental-extension-approved' => [
            'html_body' => [
                ['<h1>Cześć {{customer_name}}!</h1><p>Twój wniosek', '<h1>Dzień dobry, {{customer_name}}!</h1><p>Państwa wniosek'],
                ['>Zobacz zamówienie</a>', '>Szczegóły zamówienia</a>'],
            ],
            'text_body' => [
                ['Cześć {{customer_name}}! Twój wniosek', 'Dzień dobry, {{customer_name}}! Państwa wniosek'],
                ['Zobacz zamówienie: {{orders_url}}', 'Szczegóły zamówienia: {{orders_url}}'],
            ],
        ],
        'rental-extension-rejected' => [
            'html_body' => [
                ['<h1>Cześć {{customer_name}},</h1><p>Niestety Twój wniosek', '<h1>Dzień dobry, {{customer_name}}!</h1><p>Niestety Państwa wniosek'],
                ['>Zobacz zamówienie</a>', '>Szczegóły zamówienia</a>'],
                ['Jeśli masz pytania, skontaktuj się z nami.', 'W razie pytań prosimy o kontakt.'],
            ],
            'text_body' => [
                ['Cześć {{customer_name}}, Niestety Twój wniosek', 'Dzień dobry, {{customer_name}}! Niestety Państwa wniosek'],
                ['Zobacz zamówienie: {{orders_url}}', 'Szczegóły zamówienia: {{orders_url}}'],
                ['Jeśli masz pytania, skontaktuj się z nami.', 'W razie pytań prosimy o kontakt.'],
            ],
        ],
    ];
};
