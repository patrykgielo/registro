<?php

declare(strict_types=1);

namespace App\Filament\Resources\Inquiries\Schemas;

use App\Enums\InquiryStatus;
use App\Filament\Resources\Inquiries\Pages\ViewInquiry;
use App\Models\Inquiry;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * The two inputs (note, status) bind to properties of ViewInquiry.
 */
class InquiryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Group::make([self::message(), self::note()])->columnSpan(['lg' => 2]),
                    Group::make([self::status(), self::details()])->columnSpan(['lg' => 1]),
                ]),
        ]);
    }

    private static function message(): Section
    {
        return Section::make('Wiadomość')->schema([
            TextEntry::make('message')
                ->hiddenLabel()
                ->placeholder('Klient nie dodał wiadomości.')
                // Not "white-space: pre-line": the entry's own markup starts with line breaks, which
                // would show as empty lines above the message.
                ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(nl2br(e($state)))),
        ]);
    }

    private static function note(): Section
    {
        return Section::make('Notatka wewnętrzna')
            ->description('Widzi ją tylko Twój zespół')
            ->schema([
                Textarea::make('note')
                    ->hiddenLabel()
                    ->extraInputAttributes(['aria-label' => 'Notatka wewnętrzna'])
                    ->rows(5)
                    ->maxLength(5000),
                Actions::make([
                    Action::make('saveNote')
                        ->label('Zapisz notatkę')
                        ->action(fn (ViewInquiry $livewire) => $livewire->saveNote()),
                ]),
            ]);
    }

    private static function status(): Section
    {
        return Section::make('Status')->schema([
            ToggleButtons::make('status')
                ->hiddenLabel()
                ->inline()
                // A radio group: without it a second click on the current status clears it.
                ->required()
                ->options(InquiryStatus::options())
                ->colors(collect(InquiryStatus::cases())
                    ->mapWithKeys(fn (InquiryStatus $status): array => [$status->value => $status->color()])
                    ->all())
                ->live()
                ->extraAttributes(['aria-label' => 'Status zapytania']),
        ]);
    }

    private static function details(): Section
    {
        return Section::make('Szczegóły')->schema([
            TextEntry::make('email')->label('E-mail')->copyable(),
            TextEntry::make('phone')->label('Telefon')->placeholder('Nie podano'),
            TextEntry::make('service_name')->label('Sprzęt')->placeholder('Nie wskazano'),
            TextEntry::make('dates')
                ->label('Termin')
                ->state(fn (Inquiry $record): ?string => $record->datesLabel())
                ->placeholder('Nie podano'),
            TextEntry::make('location.name')->label('Oddział')->placeholder('Nie wskazano'),
            TextEntry::make('created_at')->label('Wpłynęło')->dateTime('d.m.Y H:i'),
            TextEntry::make('source_path')->label('Ze strony')->placeholder('Nieznana'),
            TextEntry::make('first_change')
                ->label('Czas do pierwszej zmiany statusu')
                ->state(fn (Inquiry $record): ?string => self::timeToFirstChange($record))
                ->placeholder('Status jeszcze nie był zmieniany'),
            TextEntry::make('closed_at')
                ->label('Zamknięte')
                ->dateTime('d.m.Y H:i')
                ->visible(fn (Inquiry $record): bool => $record->closed_at !== null),
        ]);
    }

    private static function timeToFirstChange(Inquiry $record): ?string
    {
        if ($record->first_status_change_at === null) {
            return null;
        }

        $duration = $record->created_at->locale('pl')->diffForHumans(
            $record->first_status_change_at,
            ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'parts' => 2]
        );
        $by = $record->firstStatusChangedBy?->name;

        return $by === null ? $duration : "{$duration} ({$by})";
    }
}
