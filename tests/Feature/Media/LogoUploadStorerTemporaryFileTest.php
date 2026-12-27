<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Support\Media\LogoUploadStorer;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Tests\Support\LogoSizeFixtures;
use Tests\TestCase;

/**
 * LogoUploadStorer against a REAL Livewire temporary file: bytes on the temp disk, read back through
 * `storage->size()`.
 *
 * `Livewire::test()->set()` cannot show this. Under `runningUnitTests()` `TemporaryUploadedFile::getSize()`
 * trusts a `-size=` embedded in the temp filename, so the page tests never ask the disk. Here the
 * filename carries no `-size=` (nor `-mimeType=`), which makes `getSize()` fall through to the disk, as
 * it does in production. The same fixtures also cover a temp file that vanished before the save.
 */
class LogoUploadStorerTemporaryFileTest extends TestCase
{
    use LogoSizeFixtures;

    private const STATE_PATH = 'data.appearance.header_logo';

    /** @var list<string> temp-disk paths to remove */
    private array $createdTempPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->app->setLocale('pl');
    }

    protected function tearDown(): void
    {
        foreach ($this->createdTempPaths as $path) {
            FileUploadConfiguration::storage()->delete($path);
        }

        parent::tearDown();
    }

    /** Put bytes on the temp disk under a name with no `-size=` / `-mimeType=`, and wrap them as Livewire does. */
    private function temporaryFile(string $bytes): TemporaryUploadedFile
    {
        $name = bin2hex(random_bytes(8)).'.png';
        $path = FileUploadConfiguration::path($name, false);

        $this->assertStringNotContainsString('-size=', $path);
        $this->assertStringStartsWith('livewire-tmp/', $path);

        FileUploadConfiguration::storage()->put($path, $bytes);
        $this->createdTempPaths[] = $path;

        return new TemporaryUploadedFile($name, FileUploadConfiguration::disk());
    }

    private function storer(): LogoUploadStorer
    {
        return app(LogoUploadStorer::class);
    }

    /** @return list<string> */
    private function storedLogos(): array
    {
        return Storage::disk('public')->allFiles();
    }

    // ---------------------------------------------------------------------------------------------
    // The size comes from the disk
    // ---------------------------------------------------------------------------------------------

    public function test_the_size_is_read_from_the_temp_disk_not_from_the_filename(): void
    {
        $file = $this->temporaryFile(self::rasterOfSize('png', self::OVER_LIMIT_BYTES));

        $this->assertSame(1_048_577, $file->getSize());
        $this->assertSame(1_048_577, FileUploadConfiguration::storage()->size(FileUploadConfiguration::path($file->getFilename(), false)));
    }

    public function test_a_temp_file_one_byte_over_the_limit_is_rejected_with_the_size_message(): void
    {
        $file = $this->temporaryFile(self::rasterOfSize('png', self::OVER_LIMIT_BYTES));

        try {
            $this->storer()->assertAcceptable($file, self::STATE_PATH);
            $this->fail('A temp file over the limit must be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame([self::STATE_PATH], array_keys($e->errors()));
            $this->assertSame([__('rules.logo_image.max_size', ['max' => '1 MB'])], $e->errors()[self::STATE_PATH]);
        }
    }

    public function test_a_temp_file_of_exactly_the_limit_passes(): void
    {
        $file = $this->temporaryFile(self::rasterOfSize('png', self::LIMIT_BYTES));

        $this->assertSame(1_048_576, $file->getSize());

        $this->storer()->assertAcceptable($file, self::STATE_PATH);

        $this->addToAssertionCount(1);
    }

    public function test_store_keeps_a_temp_file_of_exactly_the_limit_and_refuses_one_byte_more(): void
    {
        $path = $this->storer()->store($this->temporaryFile(self::rasterOfSize('png', self::LIMIT_BYTES)), self::STATE_PATH);

        Storage::disk('public')->assertExists($path);
        $this->assertSame(1_048_576, Storage::disk('public')->size($path));
        $this->assertCount(1, $this->storedLogos());

        try {
            $this->storer()->store($this->temporaryFile(self::rasterOfSize('png', self::OVER_LIMIT_BYTES)), self::STATE_PATH);
            $this->fail('A temp file over the limit must be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame([__('rules.logo_image.max_size', ['max' => '1 MB'])], $e->errors()[self::STATE_PATH]);
        }

        $this->assertCount(1, $this->storedLogos(), 'The refused file must not be stored next to the accepted one.');
    }

    // ---------------------------------------------------------------------------------------------
    // The temp file is gone
    // ---------------------------------------------------------------------------------------------

    /** A temp file that was swept (or lost to a disk error) between the upload and the save. */
    private function vanishedTemporaryFile(): TemporaryUploadedFile
    {
        // Built first: in tests the constructor touches the file, which would re-create a deleted one.
        $file = $this->temporaryFile(self::rasterOfSize('png', 1_024));

        FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($file->getFilename(), false));
        $this->assertFalse($file->exists(), 'The fixture must really be missing from the temp disk.');

        return $file;
    }

    private function assertRejectedAsUnreadable(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('A temp file that cannot be read must be rejected, not crash.');
        } catch (ValidationException $e) {
            $message = __('rules.logo_image.unreadable');

            $this->assertSame([self::STATE_PATH], array_keys($e->errors()));
            $this->assertSame([$message], $e->errors()[self::STATE_PATH]);
            // __() echoes the key back when it is missing from the language file.
            $this->assertNotSame('rules.logo_image.unreadable', $message);
            $this->assertStringContainsString('Nie udało się odczytać', $message);
        }
    }

    public function test_assert_acceptable_reports_a_missing_temp_file_as_unreadable(): void
    {
        $file = $this->vanishedTemporaryFile();

        $this->assertRejectedAsUnreadable(fn () => $this->storer()->assertAcceptable($file, self::STATE_PATH));
    }

    public function test_store_reports_a_missing_temp_file_as_unreadable_and_stores_nothing(): void
    {
        $file = $this->vanishedTemporaryFile();

        $this->assertRejectedAsUnreadable(fn () => $this->storer()->store($file, self::STATE_PATH));

        $this->assertSame([], $this->storedLogos());
    }

    public function test_the_unreadable_message_follows_the_locale(): void
    {
        $this->app->setLocale('en');
        $file = $this->vanishedTemporaryFile();

        try {
            $this->storer()->assertAcceptable($file, self::STATE_PATH);
            $this->fail('A temp file that cannot be read must be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame(['This file could not be read. Choose it again and save once more.'], $e->errors()[self::STATE_PATH]);
        }
    }
}
