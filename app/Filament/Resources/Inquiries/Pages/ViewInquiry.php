<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inquiries\Pages;

use App\Enums\InquiryStatus;
use App\Filament\Resources\Inquiries\InquiryResource;
use App\Filament\Resources\Inquiries\Schemas\InquiryInfolist;
use App\Models\Inquiry;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

/**
 * @method Inquiry getRecord()
 */
class ViewInquiry extends ViewRecord
{
    protected static string $resource = InquiryResource::class;

    public ?string $note = null;

    public ?string $status = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->note = $this->getRecord()->internal_note;
        $this->status = $this->getRecord()->status->value;
    }

    public function infolist(Schema $schema): Schema
    {
        return InquiryInfolist::configure($schema);
    }

    public function getHeading(): string|Htmlable
    {
        $record = $this->getRecord();

        return new HtmlString(
            '<span style="display: inline-flex; flex-wrap: wrap; align-items: center; gap: 0.75rem;">'
            .e($record->name)
            .Blade::render('<x-filament::badge :color="$color">{{ $label }}</x-filament::badge>', [
                'color' => $record->status->color(),
                'label' => $record->status->label(),
            ])
            .'</span>'
        );
    }

    public function updatedStatus(): void
    {
        $this->authorizeRecord();

        $status = InquiryStatus::tryFrom((string) $this->status);

        if ($status === null) {
            $this->status = $this->getRecord()->status->value;

            return;
        }

        if ($this->getRecord()->changeStatus($status, auth()->user())) {
            Notification::make()->title('Status zapisany')->success()->send();
        }
    }

    public function saveNote(): void
    {
        $this->authorizeRecord();

        $this->validate(['note' => ['nullable', 'string', 'max:5000']], attributes: ['note' => 'notatka']);

        $record = $this->getRecord();
        $record->internal_note = filled($this->note) ? $this->note : null;
        $record->save();

        Notification::make()->title('Notatka zapisana')->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reply')
                ->label('Odpowiedz e-mailem')
                ->icon('heroicon-o-envelope')
                ->url(fn (): string => $this->replyUrl()),
            DeleteAction::make()
                ->modalHeading('Usuń zapytanie')
                ->modalDescription('Zapytania nie da się przywrócić.'),
        ];
    }

    /** Both parts encoded: an address or a product name must not add headers to the message. */
    private function replyUrl(): string
    {
        $record = $this->getRecord();
        $subject = $record->service_name !== null
            ? 'Odpowiedź na zapytanie: '.$record->service_name
            : 'Odpowiedź na Twoje zapytanie';

        return 'mailto:'.str_replace('%40', '@', rawurlencode($record->email))
            .'?subject='.rawurlencode($subject);
    }

    /** Livewire calls these methods directly, and the mount check does not run again. */
    private function authorizeRecord(): void
    {
        abort_unless(InquiryResource::canView($this->getRecord()), 403);
    }
}
