<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\CancellationReason;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Polish order messages address the customer politely and impersonally. New stacks get the text from EmailTemplateSeeder,
 * existing ones from the migration; both must say the same.
 */
class FormalOrderEmailTemplatesMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** In the seeder and in the migration. The two extension messages come from migrations only. */
    private const SEEDED = [
        'order-accepted-offline', 'order-paid', 'order-confirmed', 'order-cancelled', 'rental-cancelled',
        'order-handed-over', 'order-returned', 'rental-return-due-soon', 'rental-return-overdue',
    ];

    private const ALL = [...self::SEEDED, 'rental-extension-approved', 'rental-extension-rejected'];

    /** "Ty" is too familiar, "Państwo" is wrong for one person, and "Pan/Pani" needs a gender nobody gave. */
    private const WRONG_ADDRESS = '/\b(państw\w*|pan(i|a|u|em|ią|ie|ów|om|owie)?|pań|cześć|ty|ci|cię|ciebie|tobie|tob[ąa]|tw[oó]j\w*|twoi(m|ch|mi)|masz|musisz|możesz|znajdziesz|zapłacisz|opłacasz|odbierasz|zwracasz|zachowaj|sprawdź|zobacz|kliknij|skontaktuj|przygotuj|odbierz|zapłać|zwróć)\b/iu';

    private function migration(): object
    {
        return require database_path('migrations/2027_01_02_200000_address_customers_formally_in_order_email_templates.php');
    }

    /** @return array<string, array{html_body: string, text_body: string}> */
    private function globalTexts(string $language = 'pl'): array
    {
        return DB::table('email_templates')
            ->whereIn('key', self::ALL)
            ->where('language', $language)
            ->whereNull('organization_id')
            ->orderBy('key')
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->key => ['html_body' => $row->html_body, 'text_body' => $row->text_body]])
            ->all();
    }

    public function test_existing_stacks_get_the_seeders_text_and_can_go_back(): void
    {
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
        $formal = $this->globalTexts();
        $english = $this->globalTexts('en');
        $this->assertCount(count(self::ALL), $formal);

        $this->migration()->down();

        foreach ($this->globalTexts() as $key => $old) {
            $this->assertStringContainsString('Cześć {{customer_name}}', $old['html_body'], $key);
            $this->assertStringContainsString('Cześć {{customer_name}}', $old['text_body'], $key);
        }

        $this->migration()->up();

        $this->assertSame($formal, $this->globalTexts());
        $this->assertSame($english, $this->globalTexts('en'));
    }

    /** An edit inside a replaced passage, and one beside them. */
    #[TestWith(['Sprawdź szczegóły:', 'Wejdź na stronę:'])]
    #[TestWith(['Pozdrawiamy,', 'Pamiętaj, Twój dokument będzie potrzebny. Pozdrawiamy,'])]
    public function test_a_companys_own_message_and_a_hand_edited_one_stay_whole(string $seeded, string $own): void
    {
        $this->migration()->down();
        $old = $this->globalTexts();
        $row = (array) DB::table('email_templates')->where('key', 'order-paid')->where('language', 'pl')->whereNull('organization_id')->first();
        unset($row['id']);
        $ownId = DB::table('email_templates')->insertGetId([...$row, 'organization_id' => Organization::factory()->create()->id]);

        // An edit in the text version alone is enough to leave the HTML version alone too.
        $edited = str_replace($seeded, $own, $old['order-confirmed']['text_body']);
        $this->assertNotSame($old['order-confirmed']['text_body'], $edited);
        DB::table('email_templates')->where('key', 'order-confirmed')->where('language', 'pl')->whereNull('organization_id')->update(['text_body' => $edited]);

        $this->migration()->up();

        $this->assertSame($row['html_body'], DB::table('email_templates')->where('id', $ownId)->value('html_body'));
        $this->assertSame(['html_body' => $old['order-confirmed']['html_body'], 'text_body' => $edited], $this->globalTexts()['order-confirmed']);
        $this->assertStringContainsString('<p>Zamówienie numer', $this->globalTexts()['order-paid']['html_body']);
    }

    public function test_nothing_the_customer_reads_about_an_order_uses_a_wrong_form_of_address(): void
    {
        $texts = [];

        foreach ($this->globalTexts() as $key => $template) {
            // Addresses and styles in the markup are not read.
            $texts["{$key} (HTML)"] = strip_tags(str_replace('<', ' <', $template['html_body']));
            $texts["{$key} (text)"] = $template['text_body'];
            $texts["{$key} (subject)"] = DB::table('email_templates')->where('key', $key)->where('language', 'pl')->whereNull('organization_id')->value('subject');
        }

        $steps = Arr::except(__('order_steps', [], 'pl'), ['headline.company', 'headline.extension', 'steps.company', 'money.company']);

        foreach (Arr::dot($steps) as $key => $text) {
            $texts["order_steps.{$key}"] = $text;
        }

        foreach (CancellationReason::cases() as $reason) {
            $texts["cancellation: {$reason->value}"] = $reason->sentenceForCustomer('pl');
        }

        $this->assertGreaterThan(50, count($texts));

        foreach ($texts as $name => $text) {
            $this->assertDoesNotMatchRegularExpression(self::WRONG_ADDRESS, $text, $name);
        }

        foreach (['Cześć Ewa', 'Twoje zamówienie', 'Państwa zamówienie', 'Szanowny Panie', 'Sprzęt został Państwu przekazany'] as $wrong) {
            $this->assertMatchesRegularExpression(self::WRONG_ADDRESS, $wrong);
        }
    }
}
