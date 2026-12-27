<?php

declare(strict_types=1);

namespace App\Filament\Traits;

use App\Support\Media\LogoUploadStorer;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Pre-save check for the logo FileUploads of a HasGroupedSettings page.
 *
 * Those pages never call `$this->form->getState()` (that would validate every tab), so the rules
 * attached to a FileUpload do not run on save. And `saveSettingsGroup()` stores every pending upload
 * (`callBeforeStateDehydrated()`) before it validates anything. Calling this FIRST rejects a bad logo
 * with a field error while nothing - including the OTHER logo - has been stored yet.
 */
trait ValidatesLogoUploads
{
    /**
     * @throws ValidationException
     */
    protected function assertLogoUploadsAcceptable(): void
    {
        $storer = app(LogoUploadStorer::class);
        $errors = [];

        foreach (['data.appearance.header_logo', 'data.appearance.footer_logo'] as $statePath) {
            foreach (Arr::wrap(data_get($this, $statePath)) as $file) {
                if (! $file instanceof TemporaryUploadedFile) {
                    continue; // an already-stored path: nothing new to judge
                }

                try {
                    $storer->assertAcceptable($file, $statePath);
                } catch (ValidationException $exception) {
                    $errors = [...$errors, ...$exception->errors()];
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
