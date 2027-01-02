<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderResource\Pages;

use App\Enums\CancellationReason;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Support\ServiceUnitAssignmentForms;
use App\Filament\Traits\StaysOnPageAfterSave;
use App\Services\Order\OrderProtocolPdfService;
use App\Services\Order\OrderService;
use Filament\Actions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Utilities\Get;

class EditOrder extends EditRecord
{
    use StaysOnPageAfterSave;

    protected static string $resource = OrderResource::class;

    /** The handover button stays hidden until the payment is recorded; this says what to do first. */
    public function getSubheading(): ?string
    {
        return match (true) {
            ! $this->record->awaitsOfflinePayment() => null,
            $this->record->status === 'confirmed' => 'Potwierdzone, zapłata przy odbiorze. Gdy klient zapłaci, kliknij „Odnotuj wpłatę”. Wtedy pojawi się „Wydano klientowi”.',
            $this->record->canBeConfirmed() => 'Zapłata przy odbiorze. Potwierdź zamówienie do '.$this->record->expires_at->format('d.m.Y H:i').', inaczej zostanie automatycznie anulowane.',
            default => 'Minął czas na potwierdzenie. Zamówienie zostanie automatycznie anulowane.',
        };
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('confirm')
                ->label('Potwierdź')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => $this->record->canBeConfirmed())
                ->requiresConfirmation()
                ->modalHeading(fn (): ?string => OrderResource::confirmWarning($this->record))
                ->modalIconColor(fn (): ?string => OrderResource::confirmWarning($this->record) ? 'warning' : null)
                ->modalDescription(fn (): string => OrderResource::confirmDescription($this->record))
                ->action(function (): void {
                    try {
                        app(OrderService::class)->confirm($this->record);
                        // The service works on its own locked copy; the other buttons read this one.
                        $this->record->refresh();
                        Notification::make()->success()->title('Zamówienie potwierdzone')->send();
                    } catch (\Exception $e) {
                        Notification::make()->danger()->title('Nie można potwierdzić zamówienia')->body($e->getMessage())->send();
                    }
                }),

            // Faza 3 krok 3.6 — form() instead of requiresConfirmation(), mirroring
            // OrderResource.php's own table action for the exact same reason (see that
            // file's comment on this pair): the modal a form already opens replaces the
            // plain confirm dialog, so a tenant that skips the (optional) unit fields
            // still submits in the same number of clicks as before.
            Actions\Action::make('mark_in_progress')
                ->label('Wydano klientowi')
                ->icon('heroicon-o-truck')
                ->color('info')
                ->visible(fn (): bool => $this->record->status === 'confirmed' && ! $this->record->awaitsOfflinePayment())
                ->form(fn (): array => ServiceUnitAssignmentForms::handoverFields($this->record))
                ->action(function (array $data): void {
                    try {
                        app(OrderService::class)->handOver($this->record, $data['unit_assignments'] ?? [], $data['unit_identifiers'] ?? []);
                        Notification::make()->success()->title('Status zaktualizowany')->send();
                    } catch (\Exception $e) {
                        Notification::make()->danger()->title('Nie można zmienić statusu')->body($e->getMessage())->send();
                    }
                }),

            // Faza 3 krok 3.7 — same shape as mark_in_progress above.
            Actions\Action::make('complete')
                ->label('Sprzęt zwrócony')
                ->icon('heroicon-o-archive-box-arrow-down')
                ->color('gray')
                ->visible(fn (): bool => $this->record->status === 'in_progress')
                ->form(fn (): array => ServiceUnitAssignmentForms::returnFields($this->record))
                ->action(function (array $data): void {
                    try {
                        app(OrderService::class)->completeReturn(
                            $this->record,
                            $data['returned_units'] ?? [],
                            (bool) ($data['mismatch_confirmed'] ?? false),
                            $data['return_identifiers'] ?? [],
                        );
                        Notification::make()->success()->title('Zamówienie zakończone')->send();
                    } catch (\Exception $e) {
                        Notification::make()->danger()->title('Nie można zakończyć zamówienia')->body($e->getMessage())->send();
                    }
                }),

            // ->url()->openUrlInNewTab(), NOT ->action(fn () => $pdf->download(...)) — see
            // OrderResource.php's own comment on the same two actions for why.
            Actions\Action::make('handover_protocol')
                ->label('Protokół wydania (PDF)')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->visible(fn (): bool => app(OrderProtocolPdfService::class)->canDownloadHandoverProtocol($this->record))
                ->url(fn (): string => route('orders.protocol.handover', $this->record))
                ->openUrlInNewTab(),

            Actions\Action::make('return_protocol')
                ->label('Protokół zwrotu (PDF)')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->visible(fn (): bool => app(OrderProtocolPdfService::class)->canDownloadReturnProtocol($this->record))
                ->url(fn (): string => route('orders.protocol.return', $this->record))
                ->openUrlInNewTab(),

            Actions\Action::make('cancel')
                ->label('Anuluj')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (): bool => in_array($this->record->status, CancellationReason::Staff->cancellableStatuses(), strict: true))
                ->modalHeading('Anuluj zamówienie')
                ->modalSubmitActionLabel('Anuluj zamówienie')
                ->modalCancelActionLabel('Wróć')
                ->form(OrderResource::cancelFields())
                ->action(function (array $data): void {
                    try {
                        app(OrderService::class)->cancel($this->record->cancelledBecause(CancellationReason::Staff, $data['customer_message'] ?? null), $data['reason']);
                        Notification::make()->success()->title('Zamówienie anulowane')->send();
                    } catch (\Exception $e) {
                        Notification::make()->danger()->title('Nie można anulować zamówienia')->body($e->getMessage())->send();
                    } finally {
                        // cancel() works on its own copy; after a refusal somebody else changed the order.
                        $this->record->refresh();
                    }
                }),

            Actions\Action::make('record_offline_payment')
                ->label('Odnotuj wpłatę')
                ->icon('heroicon-o-banknotes')
                ->color('success')
                ->visible(fn (): bool => $this->record->canRecordOfflinePayment())
                ->form([
                    TextInput::make('amount')
                        ->label('Kwota')
                        ->numeric()
                        ->minValue(0.01)
                        ->step(0.01)
                        ->suffix('zł')
                        ->required()
                        ->live(onBlur: true)
                        ->default(fn (): float => (float) $this->record->total_amount),
                    Select::make('method')
                        ->label('Sposób płatności')
                        ->options([
                            'cash' => 'Gotówka',
                            'bank_transfer' => 'Przelew',
                        ])
                        ->required(),
                    // Mirrors OrderResource.php's table action — see its comment for why this
                    // exists: a mismatch must be POSSIBLE (e.g. a discount at pickup) but never
                    // ACCIDENTAL. Domain enforcement lives in
                    // OrderService::recordOfflinePayment(), not here.
                    Checkbox::make('amount_mismatch_confirmed')
                        ->label('Kwota celowo różni się od sumy zamówienia')
                        ->helperText(fn (): string => 'Suma zamówienia: '.number_format((float) $this->record->total_amount, 2, ',', ' ').' zł. Opisz powód w notatce poniżej (np. rabat przy odbiorze).')
                        ->visible(fn (Get $get): bool => round((float) ($get('amount') ?? 0), 2) !== round((float) $this->record->total_amount, 2))
                        ->default(false),
                    Textarea::make('notes')
                        ->label('Notatka')
                        ->helperText('Wymagana, jeśli kwota różni się od sumy zamówienia — opisz powód.')
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    try {
                        app(OrderService::class)->recordOfflinePayment(
                            $this->record,
                            (float) $data['amount'],
                            $data['method'],
                            $data['notes'] ?? null,
                            (int) auth()->id(),
                            (bool) ($data['amount_mismatch_confirmed'] ?? false),
                        );
                        $this->record->refresh();
                        Notification::make()->success()->title('Wpłata odnotowana')->send();
                    } catch (\Exception $e) {
                        Notification::make()->danger()->title('Nie udało się odnotować wpłaty')->body($e->getMessage())->send();
                    }
                }),

            Actions\Action::make('collect_deposit')
                ->label('Pobrano kaucję')
                ->icon('heroicon-o-banknotes')
                ->color('success')
                ->visible(fn (): bool => $this->record->deposit_status === 'pending')
                ->form([
                    Textarea::make('deposit_notes')
                        ->label('Notatka (opcjonalnie)')
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    $this->record->update([
                        'deposit_status' => 'collected',
                        'deposit_collected_at' => now(),
                        'deposit_notes' => $data['deposit_notes'] ?? null,
                    ]);
                    Notification::make()->success()->title('Kaucja pobrana')->send();
                }),

            Actions\Action::make('return_deposit')
                ->label('Zwrócono kaucję')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('info')
                ->visible(fn (): bool => $this->record->deposit_status === 'collected')
                ->form([
                    Textarea::make('deposit_notes')
                        ->label('Notatka (opcjonalnie)')
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    $this->record->update([
                        'deposit_status' => 'returned',
                        'deposit_returned_at' => now(),
                        'deposit_notes' => $data['deposit_notes'] ?? null,
                    ]);
                    Notification::make()->success()->title('Kaucja zwrócona')->send();
                }),

            Actions\Action::make('forfeit_deposit')
                ->label('Kaucja przepadła')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (): bool => $this->record->deposit_status === 'collected')
                ->requiresConfirmation()
                ->modalHeading('Kaucja przepada')
                ->modalDescription('Czy na pewno chcesz oznaczyć, że kaucja przepadła? Ta akcja jest nieodwracalna.')
                ->form([
                    Textarea::make('deposit_notes')
                        ->label('Powód przepadku')
                        ->required()
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    $this->record->update([
                        'deposit_status' => 'forfeited',
                        'deposit_notes' => $data['deposit_notes'],
                    ]);
                    Notification::make()->warning()->title('Kaucja przepadła')->send();
                }),

            Actions\ViewAction::make()
                ->label('Podgląd'),
        ];
    }
}
