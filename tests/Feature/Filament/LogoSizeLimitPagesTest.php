<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\DesignHub;
use App\Filament\Pages\SystemSettings;
use App\Models\Organization;
use App\Models\User;
use App\Support\Media\LogoUploadStorer;
use App\Support\Settings\SettingsManager;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Text;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\LogoSizeFixtures;
use Tests\TestCase;

/**
 * The 1 MB logo limit, enforced on the server by BOTH pages that own the header and footer logo, on
 * BOTH fields, through the real Livewire upload flow.
 *
 * `Livewire::test()->set($field, UploadedFile)` stores the file in Livewire's temp directory and puts a
 * TemporaryUploadedFile in the page state. These tests prove the WIRING: each page runs the pre-check on
 * each field, the error lands on that field's key, and nothing reaches the public disk or `settings`.
 * They do NOT prove the real size read: under `runningUnitTests()` `TemporaryUploadedFile::getSize()`
 * parses the `-size=` that `Testable::set()` embeds in the temp filename (and `getMimeType()` is faked
 * the same way), so the temp disk is never asked. The real `storage->size()` read is covered by
 * LogoUploadStorerTemporaryFileTest. Livewire's own temp-upload rule caps a file at 12 MB, so every
 * file here (1-2 MB) clears it first.
 *
 * As in LogoImageSignaturePagesTest, the pages never run a FileUpload's `->rules()` on save and store
 * every pending upload before validating, so the page-level pre-check is the only thing that keeps an
 * oversized file, and its valid sibling, off the public disk.
 */
class LogoSizeLimitPagesTest extends TestCase
{
    use LogoSizeFixtures;
    use RefreshDatabase;

    private const HEADER = 'data.appearance.header_logo';

    private const FOOTER = 'data.appearance.footer_logo';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        app()->setLocale('pl');

        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /** @return array<string, array{class-string, string}> */
    public static function pages(): array
    {
        return [
            'SystemSettings appearance save' => [SystemSettings::class, 'saveAppearanceSettings'],
            'DesignHub brand identity save' => [DesignHub::class, 'saveBrandIdentitySettings'],
        ];
    }

    /** @return array<string, array{class-string, string, string}> page x field */
    public static function pagesAndFields(): array
    {
        $cases = [];

        foreach (self::pages() as $pageName => [$page, $save]) {
            foreach (['header_logo', 'footer_logo'] as $field) {
                $cases["{$pageName} / {$field}"] = [$page, $save, $field];
            }
        }

        return $cases;
    }

    private function openPage(string $page): Testable
    {
        $org = Organization::factory()->equipmentRental()->create();

        if ($page === DesignHub::class) {
            $org->enableModule('design');
        }

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($org->id);

        $this->actingAs($admin);
        Filament::setTenant($org);

        return Livewire::test($page);
    }

    private function statePath(string $field): string
    {
        return "data.appearance.{$field}";
    }

    private function otherField(string $field): string
    {
        return $field === 'header_logo' ? 'footer_logo' : 'header_logo';
    }

    /** @return list<string> */
    private function storedLogos(): array
    {
        return Storage::disk('public')->allFiles('settings/logos');
    }

    /** @return list<string> */
    private function errorsFor(Testable $page, string $statePath): array
    {
        return $page->errors()->get($statePath);
    }

    private function tooBigMessage(): string
    {
        return __('rules.logo_image.max_size', ['max' => '1 MB']);
    }

    /** Every row of `settings`, so "the save wrote nothing" is a comparison, not a guess. */
    private function settingsRows(): array
    {
        return DB::table('settings')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    // ---------------------------------------------------------------------------------------------
    // One oversized logo
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('pagesAndFields')]
    public function test_an_oversized_logo_is_rejected_on_its_field_and_nothing_is_stored_or_saved(string $pageClass, string $save, string $field): void
    {
        $page = $this->openPage($pageClass);
        $before = $this->settingsRows();

        $page->set($this->statePath($field), self::rasterUpload('png', self::OVER_LIMIT_BYTES))
            ->call($save)
            ->assertHasErrors([$this->statePath($field)])
            ->assertHasNoErrors([$this->statePath($this->otherField($field))]);

        $this->assertSame([$this->tooBigMessage()], $this->errorsFor($page, $this->statePath($field)));
        $this->assertStringContainsString('1 MB', $this->errorsFor($page, $this->statePath($field))[0]);
        $this->assertSame([], $this->storedLogos());
        $this->assertSame($before, $this->settingsRows(), 'A refused save must not write any setting.');
    }

    #[DataProvider('pagesAndFields')]
    public function test_the_message_is_english_when_the_locale_is(string $pageClass, string $save, string $field): void
    {
        app()->setLocale('en');

        $page = $this->openPage($pageClass)
            ->set($this->statePath($field), self::rasterUpload('png', self::OVER_LIMIT_BYTES))
            ->call($save)
            ->assertHasErrors([$this->statePath($field)]);

        $this->assertStringContainsString('The logo may be at most 1 MB', $this->errorsFor($page, $this->statePath($field))[0]);
        $this->assertSame([], $this->storedLogos());
    }

    #[DataProvider('pagesAndFields')]
    public function test_an_oversized_svg_is_rejected_too(string $pageClass, string $save, string $field): void
    {
        $page = $this->openPage($pageClass)
            ->set($this->statePath($field), self::upload('logo.svg', self::svgOfSize(self::OVER_LIMIT_BYTES)))
            ->call($save)
            ->assertHasErrors([$this->statePath($field)]);

        $this->assertSame([$this->tooBigMessage()], $this->errorsFor($page, $this->statePath($field)));
        $this->assertSame([], $this->storedLogos());
    }

    #[DataProvider('pagesAndFields')]
    public function test_a_file_that_is_both_too_big_and_the_wrong_type_gets_only_the_size_message(string $pageClass, string $save, string $field): void
    {
        $bytes = self::wavBytes().str_repeat("\x00", self::OVER_LIMIT_BYTES - strlen(self::wavBytes()));

        $page = $this->openPage($pageClass)
            ->set($this->statePath($field), self::upload('logo.png', $bytes))
            ->call($save)
            ->assertHasErrors([$this->statePath($field)]);

        $this->assertSame([$this->tooBigMessage()], $this->errorsFor($page, $this->statePath($field)));
        $this->assertSame([], $this->storedLogos());
    }

    // ---------------------------------------------------------------------------------------------
    // At the limit
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('pagesAndFields')]
    public function test_a_logo_of_exactly_one_megabyte_is_stored_and_raises_no_error(string $pageClass, string $save, string $field): void
    {
        $this->openPage($pageClass)
            ->set($this->statePath($field), self::rasterUpload('png', self::LIMIT_BYTES))
            ->call($save)
            ->assertHasNoErrors();

        $files = $this->storedLogos();
        $this->assertCount(1, $files);
        $this->assertSame(1_048_576, Storage::disk('public')->size($files[0]));
    }

    #[DataProvider('pagesAndFields')]
    public function test_an_svg_of_exactly_one_megabyte_is_stored_and_raises_no_error(string $pageClass, string $save, string $field): void
    {
        $this->openPage($pageClass)
            ->set($this->statePath($field), self::upload('logo.svg', self::svgOfSize(self::LIMIT_BYTES)))
            ->call($save)
            ->assertHasNoErrors();

        $this->assertCount(1, $this->storedLogos());
    }

    // ---------------------------------------------------------------------------------------------
    // Two fields
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('pagesAndFields')]
    public function test_a_valid_logo_is_not_stored_while_its_sibling_is_oversized(string $pageClass, string $save, string $badField): void
    {
        $goodField = $this->otherField($badField);

        $page = $this->openPage($pageClass);
        $before = $this->settingsRows();

        $page->set($this->statePath($goodField), self::upload('good.png', self::pngBytes()))
            ->set($this->statePath($badField), self::rasterUpload('jpeg', self::OVER_LIMIT_BYTES))
            ->call($save)
            ->assertHasErrors([$this->statePath($badField)])
            ->assertHasNoErrors([$this->statePath($goodField)]);

        $this->assertSame([$this->tooBigMessage()], $this->errorsFor($page, $this->statePath($badField)));
        $this->assertSame([], $this->storedLogos(), 'The valid logo must not be stored while its sibling is refused.');
        $this->assertSame($before, $this->settingsRows());
    }

    #[DataProvider('pages')]
    public function test_two_oversized_logos_are_both_reported_in_one_save(string $pageClass, string $save): void
    {
        $page = $this->openPage($pageClass)
            ->set(self::HEADER, self::rasterUpload('png', self::OVER_LIMIT_BYTES))
            ->set(self::FOOTER, self::rasterUpload('webp', self::OVER_LIMIT_BYTES))
            ->call($save)
            ->assertHasErrors([self::HEADER, self::FOOTER]);

        $this->assertSame([$this->tooBigMessage()], $this->errorsFor($page, self::HEADER));
        $this->assertSame([$this->tooBigMessage()], $this->errorsFor($page, self::FOOTER));
        $this->assertSame([], $this->storedLogos());
    }

    #[DataProvider('pages')]
    public function test_one_oversized_and_one_wrong_type_each_get_their_own_message(string $pageClass, string $save): void
    {
        $page = $this->openPage($pageClass)
            ->set(self::HEADER, self::rasterUpload('png', self::OVER_LIMIT_BYTES))
            ->set(self::FOOTER, self::upload('logo.png', self::wavBytes()))
            ->call($save)
            ->assertHasErrors([self::HEADER, self::FOOTER]);

        $this->assertSame([$this->tooBigMessage()], $this->errorsFor($page, self::HEADER));
        $this->assertSame([__('rules.logo_image.signature')], $this->errorsFor($page, self::FOOTER));
        $this->assertSame([], $this->storedLogos());
    }

    #[DataProvider('pages')]
    public function test_two_logos_at_the_limit_are_both_stored(string $pageClass, string $save): void
    {
        $this->openPage($pageClass)
            ->set(self::HEADER, self::rasterUpload('png', self::LIMIT_BYTES))
            ->set(self::FOOTER, self::rasterUpload('jpeg', self::LIMIT_BYTES))
            ->call($save)
            ->assertHasNoErrors();

        $this->assertCount(2, $this->storedLogos());
    }

    #[DataProvider('pagesAndFields')]
    public function test_an_oversized_file_among_several_in_one_field_blocks_the_whole_save(string $pageClass, string $save, string $field): void
    {
        $page = $this->openPage($pageClass)
            ->set($this->statePath($field), [
                self::upload('good.png', self::pngBytes()),
                self::rasterUpload('png', self::OVER_LIMIT_BYTES),
            ])
            ->call($save)
            ->assertHasErrors([$this->statePath($field)]);

        $this->assertSame([$this->tooBigMessage()], $this->errorsFor($page, $this->statePath($field)));
        $this->assertSame([], $this->storedLogos());
    }

    // ---------------------------------------------------------------------------------------------
    // A stored path is never size-judged
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('pagesAndFields')]
    public function test_a_stored_logo_larger_than_the_limit_does_not_block_the_save(string $pageClass, string $save, string $field): void
    {
        $this->openPage($pageClass);

        // E.g. uploaded before the server-side limit existed.
        Storage::disk('public')->put('settings/logos/legacy.png', self::rasterOfSize('png', 2 * 1_048_576));
        app(SettingsManager::class)->set("appearance.{$field}", 'settings/logos/legacy.png');

        Livewire::test($pageClass)->call($save)->assertHasNoErrors();

        $this->assertSame(['settings/logos/legacy.png'], $this->storedLogos());
    }

    #[DataProvider('pagesAndFields')]
    public function test_a_stored_oversized_logo_stays_when_a_new_upload_in_the_other_field_is_refused(string $pageClass, string $save, string $field): void
    {
        $otherField = $this->otherField($field);

        $this->openPage($pageClass);

        Storage::disk('public')->put('settings/logos/legacy.png', self::rasterOfSize('png', 2 * 1_048_576));
        app(SettingsManager::class)->set("appearance.{$field}", 'settings/logos/legacy.png');

        $page = Livewire::test($pageClass)
            ->set($this->statePath($otherField), self::rasterUpload('png', self::OVER_LIMIT_BYTES))
            ->call($save)
            ->assertHasErrors([$this->statePath($otherField)])
            ->assertHasNoErrors([$this->statePath($field)]);

        $this->assertSame([$this->tooBigMessage()], $this->errorsFor($page, $this->statePath($otherField)));
        $this->assertSame(['settings/logos/legacy.png'], $this->storedLogos());
    }

    // ---------------------------------------------------------------------------------------------
    // Wiring: the client-side limit and the server-side limit are one number
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('pagesAndFields')]
    public function test_the_file_upload_field_carries_the_shared_limit(string $pageClass, string $save, string $field): void
    {
        $page = $this->openPage($pageClass);

        $uploads = collect($page->instance()->getSchema('form')->getFlatComponents(withHidden: true))
            ->filter(fn ($component): bool => $component instanceof FileUpload
                && $component->getStatePath() === $this->statePath($field))
            ->values();

        $this->assertCount(1, $uploads, "{$pageClass} must expose exactly one FileUpload at {$this->statePath($field)}.");
        $this->assertSame(LogoUploadStorer::MAX_KILOBYTES, $uploads[0]->getMaxSize());
        $this->assertSame(1024, $uploads[0]->getMaxSize());

        // The text next to the field names the same limit; the literal is the oracle on purpose.
        // Filament v4 has no getHelperText(): helperText() is a Text in the field's below-content schema.
        $texts = array_values(array_filter(
            $uploads[0]->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY)->getComponents(),
            fn ($component): bool => $component instanceof Text,
        ));
        $this->assertCount(1, $texts, 'The field must show exactly one helper text.');
        $this->assertStringContainsString('max 1 MB', (string) $texts[0]->getContent());
    }
}
