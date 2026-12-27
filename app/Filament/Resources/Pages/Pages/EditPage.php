<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pages\Pages;

use App\Filament\Resources\Pages\PageResource;
use App\Filament\Traits\StaysOnPageAfterSave;
use App\Models\Page;
use App\Support\Settings\SettingsManager;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditPage extends EditRecord
{
    use StaysOnPageAfterSave;

    protected static string $resource = PageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // The SAVED public version. A page that is not public yet says so instead of opening a 404.
            Actions\Action::make('preview')
                ->label('Podgląd strony')
                ->icon(Heroicon::ArrowTopRightOnSquare)
                ->color('gray')
                ->tooltip('Ostatnio zapisana wersja, w nowej karcie')
                ->url(fn (Page $record): ?string => $record->isPublished() ? $record->url : null)
                ->openUrlInNewTab()
                ->action(fn () => Notification::make()
                    ->title('Strona nie jest jeszcze publiczna')
                    ->body('Ustaw datę publikacji (teraz lub wcześniejszą) i zapisz. Wtedy podgląd się otworzy.')
                    ->warning()
                    ->send()),

            Actions\DeleteAction::make()
                ->label('Usuń'),
        ];
    }

    protected function afterSave(): void
    {
        $this->handleHomepageSetting();
    }

    protected function handleHomepageSetting(): void
    {
        $isHomepage = $this->data['is_homepage'] ?? false;
        $settingsManager = app(SettingsManager::class);
        $currentHomepageId = $settingsManager->get('cms.homepage_page_id');

        $wasHomepage = $currentHomepageId !== null && (int) $currentHomepageId === $this->record->id;

        if ($isHomepage && ! $wasHomepage) {
            $settingsManager->set('cms.homepage_page_id', $this->record->id);

            Notification::make()
                ->title('Strona główna ustawiona')
                ->body("Strona \"{$this->record->title}\" została ustawiona jako strona główna.")
                ->success()
                ->send();
        } elseif (! $isHomepage && $wasHomepage) {
            $settingsManager->set('cms.homepage_page_id', null);

            Notification::make()
                ->title('Strona główna usunięta')
                ->body("Strona \"{$this->record->title}\" nie jest już stroną główną.")
                ->warning()
                ->send();
        }
    }
}
