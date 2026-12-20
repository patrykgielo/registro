<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\DesignHub;
use App\Filament\Pages\SystemSettings;
use App\Models\Organization;
use App\Models\User;
use App\Support\Media\SvgLogoSanitizer;
use App\Support\Settings\SettingsManager;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\LogoImageFixtures;
use Tests\TestCase;

/**
 * A logo that is not a PNG / WebP / JPEG / SVG by CONTENT is refused by BOTH pages that own the
 * header and footer logo uploads, on BOTH fields, before anything reaches the public disk.
 *
 * Why the page-level pre-check exists, and so why this is tested through the real pages: these
 * HasGroupedSettings pages never run a FileUpload's `->rules()` on save, and `saveSettingsGroup()`
 * stores every pending upload before it validates. Without `assertLogoUploadsAcceptable()` at the
 * top of the save, a bad footer logo would be rejected only after the (valid) header logo was
 * already stored. Each case is a (page, field) pair so dropping the call from one page, or
 * wiring one field wrong, fails exactly that pair.
 *
 * Setup follows SystemSettingsLogoSvgSanitizationTest (Filament::setTenant) and
 * DesignHubSaveRegressionTest (design module on).
 */
class LogoImageSignaturePagesTest extends TestCase
{
    use LogoImageFixtures;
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

    /** @return array<string, array{class-string, string}> [page, the save method behind its logo fields] */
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

    /** @return array<string, array{class-string, string, string, string}> page x field x impostor */
    public static function pagesFieldsAndImpostors(): array
    {
        $cases = [];

        foreach (self::pagesAndFields() as $name => [$page, $save, $field]) {
            foreach (['WAV renamed png' => 'wav', 'text renamed jpg' => 'text'] as $impostorName => $impostor) {
                $cases["{$name} / {$impostorName}"] = [$page, $save, $field, $impostor];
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

    private function impostor(string $kind): UploadedFile
    {
        return match ($kind) {
            'wav' => self::upload('logo.png', self::wavBytes()),
            'text' => self::upload('logo.jpg', self::textBytes()),
        };
    }

    private function statePath(string $field): string
    {
        return "data.appearance.{$field}";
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

    #[DataProvider('pagesFieldsAndImpostors')]
    public function test_an_impostor_is_rejected_with_the_polish_message_and_nothing_is_stored(string $pageClass, string $save, string $field, string $impostor): void
    {
        $page = $this->openPage($pageClass)
            ->set($this->statePath($field), $this->impostor($impostor))
            ->call($save)
            ->assertHasErrors([$this->statePath($field)]);

        $this->assertSame([__('rules.logo_image.signature')], $this->errorsFor($page, $this->statePath($field)));
        $this->assertStringContainsString('Logo musi być plikiem SVG', $this->errorsFor($page, $this->statePath($field))[0]);
        $this->assertSame([], $this->storedLogos());
    }

    #[DataProvider('pagesAndFields')]
    public function test_a_png_is_stored_and_raises_no_error(string $pageClass, string $save, string $field): void
    {
        $this->openPage($pageClass)
            ->set($this->statePath($field), self::upload('logo.png', self::pngBytes()))
            ->call($save)
            ->assertHasNoErrors();

        $files = $this->storedLogos();
        $this->assertCount(1, $files);
        $this->assertSame(self::pngBytes(), Storage::disk('public')->get($files[0]));
    }

    #[DataProvider('pagesAndFields')]
    public function test_a_valid_header_with_an_invalid_other_logo_stores_nothing_not_even_the_valid_one(string $pageClass, string $save, string $badField): void
    {
        $goodField = $badField === 'header_logo' ? 'footer_logo' : 'header_logo';

        $page = $this->openPage($pageClass)
            ->set($this->statePath($goodField), self::upload('good.png', self::pngBytes()))
            ->set($this->statePath($badField), $this->impostor('wav'))
            ->call($save)
            ->assertHasErrors([$this->statePath($badField)])
            ->assertHasNoErrors([$this->statePath($goodField)]);

        $this->assertSame([__('rules.logo_image.signature')], $this->errorsFor($page, $this->statePath($badField)));
        $this->assertSame([], $this->storedLogos(), 'The valid logo must not be stored while its sibling is refused.');
    }

    #[DataProvider('pages')]
    public function test_two_bad_logos_are_both_reported_in_one_save(string $pageClass, string $save): void
    {
        $page = $this->openPage($pageClass)
            ->set(self::HEADER, $this->impostor('wav'))
            ->set(self::FOOTER, $this->impostor('text'))
            ->call($save)
            ->assertHasErrors([self::HEADER, self::FOOTER]);

        $this->assertSame([__('rules.logo_image.signature')], $this->errorsFor($page, self::HEADER));
        $this->assertSame([__('rules.logo_image.signature')], $this->errorsFor($page, self::FOOTER));
        $this->assertSame([], $this->storedLogos());
    }

    #[DataProvider('pages')]
    public function test_a_png_header_and_a_webp_footer_are_both_stored(string $pageClass, string $save): void
    {
        $this->openPage($pageClass)
            ->set(self::HEADER, self::upload('header.png', self::pngBytes()))
            ->set(self::FOOTER, self::upload('footer.webp', self::webpBytes()))
            ->call($save)
            ->assertHasNoErrors();

        $contents = array_map(fn (string $file): string => Storage::disk('public')->get($file), $this->storedLogos());
        sort($contents);

        $expected = [self::pngBytes(), self::webpBytes()];
        sort($expected);

        $this->assertSame($expected, $contents);
    }

    #[DataProvider('pagesAndFields')]
    public function test_a_webp_that_is_really_a_wav_is_rejected_but_a_real_webp_is_not(string $pageClass, string $save, string $field): void
    {
        $page = $this->openPage($pageClass)
            ->set($this->statePath($field), self::upload('logo.webp', self::wavBytes()))
            ->call($save)
            ->assertHasErrors([$this->statePath($field)]);

        $this->assertSame([], $this->storedLogos());

        // Not asserted via assertHasNoErrors(): HasGroupedSettings::saveSettingsGroup() never resets the
        // component's error bag, so the earlier rejection stays listed on the same component instance
        // (true of every validation error on these pages, not specific to the logo check). What this
        // case pins is that the genuine WebP is accepted and stored.
        // The admin removes the refused file first (Filament's remove button empties the state); a second
        // upload would otherwise be appended next to it, as the field's state is a list of files.
        $page->set($this->statePath($field), [])
            ->set($this->statePath($field), self::upload('logo.webp', self::webpBytes()))
            ->call($save);

        $this->assertSame([self::webpBytes()], array_map(
            fn (string $file): string => Storage::disk('public')->get($file),
            $this->storedLogos()
        ));
    }

    #[DataProvider('pagesAndFields')]
    public function test_saving_again_with_the_stored_logo_in_the_state_raises_no_error(string $pageClass, string $save, string $field): void
    {
        $page = $this->openPage($pageClass)
            ->set($this->statePath($field), self::upload('logo.png', self::pngBytes()))
            ->call($save)
            ->assertHasNoErrors();

        $stored = $this->storedLogos();
        $this->assertCount(1, $stored);

        // The state now holds the stored path (a string), not an upload: nothing new to judge.
        $page->call($save)->assertHasNoErrors();

        $this->assertSame($stored, $this->storedLogos(), 'Re-saving must neither re-store nor drop the logo.');
    }

    #[DataProvider('pagesAndFields')]
    public function test_a_logo_already_saved_for_the_tenant_does_not_block_the_save(string $pageClass, string $save, string $field): void
    {
        $this->openPage($pageClass);

        Storage::disk('public')->put('settings/logos/existing.png', self::pngBytes());
        app(SettingsManager::class)->set("appearance.{$field}", 'settings/logos/existing.png');

        // Reopen so the form hydrates from the stored setting, as the admin's next visit does.
        Livewire::test($pageClass)->call($save)->assertHasNoErrors();

        $this->assertSame(['settings/logos/existing.png'], $this->storedLogos());
    }

    #[DataProvider('pagesAndFields')]
    public function test_a_stored_logo_stays_when_a_new_upload_in_the_other_field_is_refused(string $pageClass, string $save, string $field): void
    {
        $otherField = $field === 'header_logo' ? 'footer_logo' : 'header_logo';

        $this->openPage($pageClass);

        Storage::disk('public')->put('settings/logos/existing.png', self::pngBytes());
        app(SettingsManager::class)->set("appearance.{$field}", 'settings/logos/existing.png');

        $page = Livewire::test($pageClass)
            ->set($this->statePath($otherField), $this->impostor('wav'))
            ->call($save)
            ->assertHasErrors([$this->statePath($otherField)])
            ->assertHasNoErrors([$this->statePath($field)]);

        $this->assertSame([__('rules.logo_image.signature')], $this->errorsFor($page, $this->statePath($otherField)));
        $this->assertSame(['settings/logos/existing.png'], $this->storedLogos());
    }

    /** @return array<string, array{class-string, string, string, bool}> page x field x (good file first?) */
    public static function pagesFieldsAndOrders(): array
    {
        $cases = [];

        foreach (self::pagesAndFields() as $name => [$page, $save, $field]) {
            $cases["{$name} / good then bad"] = [$page, $save, $field, true];
            $cases["{$name} / bad then good"] = [$page, $save, $field, false];
        }

        return $cases;
    }

    #[DataProvider('pagesFieldsAndOrders')]
    public function test_a_bad_file_among_several_in_one_field_is_refused_whatever_its_position(string $pageClass, string $save, string $field, bool $goodFirst): void
    {
        $good = self::upload('good.png', self::pngBytes());
        $bad = $this->impostor('wav');

        $page = $this->openPage($pageClass)
            ->set($this->statePath($field), $goodFirst ? [$good, $bad] : [$bad, $good])
            ->call($save)
            ->assertHasErrors([$this->statePath($field)]);

        $this->assertSame([__('rules.logo_image.signature')], $this->errorsFor($page, $this->statePath($field)));
        $this->assertSame([], $this->storedLogos(), 'The good file must not be stored while its sibling in the same field is refused.');
    }

    #[DataProvider('designHubFields')]
    public function test_design_hub_stores_a_dirty_svg_sanitised(string $field): void
    {
        $dirty = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)">'
            .'<script>alert(2)</script><path d="M0 0h10v10H0z"/></svg>';

        $this->openPage(DesignHub::class)
            ->set($this->statePath($field), self::upload('logo.svg', $dirty))
            ->call('saveBrandIdentitySettings')
            ->assertHasNoErrors();

        $files = $this->storedLogos();
        $this->assertCount(1, $files);

        $stored = Storage::disk('public')->get($files[0]);
        $this->assertStringNotContainsStringIgnoringCase('<script', $stored);
        $this->assertStringNotContainsStringIgnoringCase('onload', $stored);
        $this->assertStringContainsString('d="M0 0h10v10H0z"', $stored);
    }

    #[DataProvider('designHubFields')]
    public function test_design_hub_rejects_an_svg_with_a_dtd_entity_and_stores_nothing(string $field): void
    {
        $dangerous = '<?xml version="1.0"?>'
            .'<!DOCTYPE svg [<!ENTITY x "<script>alert(1)</script>">]>'
            .'<svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>';

        $page = $this->openPage(DesignHub::class)
            ->set($this->statePath($field), self::upload('logo.svg', $dangerous));

        $rejected = null;

        try {
            $page->call('saveBrandIdentitySettings');
        } catch (\Exception $e) {
            $rejected = $e;
        }

        $this->assertNotNull($rejected, "DesignHub's {$field} must reject an SVG declaring a DTD entity.");
        $this->assertSame(SvgLogoSanitizer::REJECTED_MESSAGE, $rejected->getMessage());
        $this->assertSame([], $this->storedLogos());
    }

    /** @return array<string, array{string}> */
    public static function designHubFields(): array
    {
        return ['header logo' => ['header_logo'], 'footer logo' => ['footer_logo']];
    }
}
