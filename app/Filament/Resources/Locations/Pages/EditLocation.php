<?php

declare(strict_types=1);

namespace App\Filament\Resources\Locations\Pages;

use App\Filament\Resources\Locations\Actions\ReopenBranchAction;
use App\Filament\Resources\Locations\LocationResource;
use App\Models\Location;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class EditLocation extends EditRecord
{
    protected static string $resource = LocationResource::class;

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getFormContentComponent(),
            $this->getRelationManagersContentComponent(),
            $this->closingSection(),
        ]);
    }

    /** At the very bottom, under the form and its buttons. */
    private function closingSection(): Section
    {
        $closed = fn (): bool => $this->branch()->isClosed();

        return Section::make()->schema([
            Text::make(fn (): string => $closed()
                ? 'Oddział jest zamknięty; po otwarciu wróci wyłączony i pusty.'
                : 'Zamknięcie zabiera oddział ze strony i z codziennej pracy, a historię zamówień zostawia; można je cofnąć.'),

            Actions::make([
                Action::make('closeBranch')
                    ->label('Zamknij oddział')
                    ->icon('heroicon-o-lock-closed')
                    ->color('danger')
                    ->size(Size::ExtraLarge)
                    ->url(fn (): string => LocationResource::getUrl('close', ['record' => $this->branch()]))
                    ->visible(fn (): bool => ! $closed()),

                ReopenBranchAction::make()
                    ->record(fn (): Location => $this->branch())
                    ->size(Size::ExtraLarge),
            ])->key('branch-closing'),
        ]);
    }

    private function branch(): Location
    {
        /** @var Location */
        return $this->getRecord();
    }

    /**
     * Faza 6 code review (2026-09-10) — friendly halt in front of
     * App\Observers\LocationObserver::updating()'s LocationCannotBeDeactivatedException,
     * the EditRental::handleRecordUpdate() pattern (Notification + throw new Halt
     * before calling parent::handleRecordUpdate()).
     *
     * `$data['is_active']` — the SUBMITTED value, not $record->is_active
     * (the pre-edit DB value) — see LocationResource::guardDeactivation()'s
     * own docblock for why using the wrong one would never catch a genuine
     * deactivation attempt.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ($record instanceof Location && LocationResource::guardDeactivation($record, (bool) ($data['is_active'] ?? true))) {
            throw new Halt;
        }

        return parent::handleRecordUpdate($record, $data);
    }

    /**
     * The week is read again as a reload would read it. Without this, a note saved just now would turn the default
     * closed days still on screen into chosen ones at the next save.
     */
    protected function afterSave(): void
    {
        $this->refreshFormData(['opening_hours']);
    }
}
