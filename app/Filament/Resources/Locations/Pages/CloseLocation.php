<?php

declare(strict_types=1);

namespace App\Filament\Resources\Locations\Pages;

use App\Actions\Inventory\BranchEquipment;
use App\Actions\Inventory\BranchOpenMatters;
use App\Actions\Inventory\CloseBranch;
use App\Actions\Inventory\MoveBranchEquipment;
use App\Exceptions\BranchClosedException;
use App\Exceptions\BranchClosingException;
use App\Exceptions\LocationCannotBeDeactivatedException;
use App\Filament\Resources\Locations\Actions\ReopenBranchAction;
use App\Filament\Resources\Locations\LocationResource;
use App\Models\Location;
use App\Models\User;
use App\Support\TenantFeature;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;

/**
 * "Zamknij oddział": finish the orders, decide about all equipment, close.
 *
 * The page only shows the state and passes on what was pressed. Every rule is checked again by
 * CloseBranch and MoveBranchEquipment, because the page may be stale or the request hand-made.
 */
class CloseLocation extends Page
{
    use InteractsWithRecord;

    private const WITHDRAW = 'withdraw';

    protected static string $resource = LocationResource::class;

    protected string $view = 'filament.resources.locations.close-location';

    /** @var array<int, string> per product id: a branch id or 'withdraw' */
    public array $targets = [];

    public ?string $moveAllTarget = null;

    /**
     * The products as they were listed when a decision was last taken, in that order, so a decided
     * one stays where it was.
     *
     * @var list<array{id: int, name: string, detail: string, outcome: ?string}>
     */
    #[Locked]
    public array $rows = [];

    /** Read once per request; every write forgets it. */
    private ?Collection $kept = null;

    /** @param  array<string, mixed>  $parameters */
    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return (Filament::auth()->user()?->hasAnyRole(['admin', 'super-admin']) ?? false)
            && (! $record instanceof Location || $record->organization_id === TenantFeature::currentTenant()?->id);
    }

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public function getTitle(): string|Htmlable
    {
        return ($this->branch()->isClosed() ? 'Oddział zamknięty: ' : 'Zamknij oddział: ').$this->branch()->name;
    }

    /** @return array<int|string, string> */
    public function getBreadcrumbs(): array
    {
        return [
            LocationResource::getUrl() => LocationResource::getBreadcrumb(),
            LocationResource::getUrl('edit', ['record' => $this->branch()]) => $this->branch()->name,
            'Zamknij oddział',
        ];
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $branch = $this->branch();
        $closed = $branch->isClosed();
        $blocker = $closed ? null : CloseBranch::structuralBlocker($branch);
        $matters = BranchOpenMatters::of($branch);
        $decides = ! $closed && $blocker === null && ! $branch->is_active && ! $matters->any();
        $left = $decides ? $this->equipment()->count() : 0;

        return [
            'branch' => $branch,
            'closed' => $closed,
            'blocker' => $blocker,
            'pointsToList' => $branch->isPrimary() && CloseBranch::hasOtherOpenBranch($branch),
            'matters' => $matters,
            'decides' => $decides,
            'products' => $decides ? $this->productRows() : [],
            'decidedAny' => array_filter(array_column($this->rows, 'outcome')) !== [],
            'branches' => $decides ? $this->targetBranches() : [],
            'ready' => $decides && $left === 0,
            'reason' => match (true) {
                $blocker !== null => 'Najpierw włącz albo dodaj inny oddział.',
                $branch->is_active => 'Najpierw wstrzymaj nowe zamówienia.',
                $matters->any() => 'Najpierw zakończ zamówienia i wypożyczenia.',
                $left > 0 => "Zostało do decyzji: {$left}",
                default => 'Oddział jest pusty. Zamknięcie możesz później cofnąć.',
            },
            'withdraw' => self::WITHDRAW,
            'listUrl' => LocationResource::getUrl(),
            'editUrl' => LocationResource::getUrl('edit', ['record' => $branch]),
        ];
    }

    public function pauseAction(): Action
    {
        return Action::make('pause')
            ->label('Wstrzymaj nowe zamówienia')
            ->visible(fn (): bool => $this->branch()->is_active && CloseBranch::structuralBlocker($this->branch()) === null)
            ->action(fn () => $this->attempt(fn () => app(CloseBranch::class)->pause($this->user(), $this->branch())));
    }

    public function decideAction(): Action
    {
        $product = fn (array $arguments): ?array => $this->equipment()->firstWhere('id', (int) ($arguments['service'] ?? 0));
        $withdraws = fn (array $arguments): bool => $this->choiceFor((int) ($arguments['service'] ?? 0)) === self::WITHDRAW
            && $product($arguments) !== null;

        return Action::make('decide')
            ->label('Zatwierdź')
            ->color('gray')
            ->size('sm')
            ->extraAttributes(fn (array $arguments): array => ['aria-label' => 'Zatwierdź: '.($product($arguments)['name'] ?? '')])
            ->requiresConfirmation($withdraws)
            ->modalHeading(fn (array $arguments): ?string => $withdraws($arguments)
                ? "Wycofać z firmy: {$product($arguments)['name']} ({$product($arguments)['pieces']} szt.)?"
                : null)
            ->modalDescription(fn (array $arguments): ?string => match (true) {
                ! $withdraws($arguments) => null,
                $product($arguments)['units'] > 0 => 'Tego sprzętu nie będzie już można wypożyczyć. Egzemplarze zostaną w historii jako „Wycofany”.',
                default => 'Tego sprzętu nie będzie już można wypożyczyć. Liczba sztuk w tym oddziale spadnie do zera.',
            })
            ->action(function (array $arguments) use ($product): void {
                $serviceId = (int) ($arguments['service'] ?? 0);
                $choice = $this->choiceFor($serviceId);

                if ($choice === '') {
                    Notification::make()->warning()->title('Wybierz, co zrobić ze sprzętem.')->send();

                    return;
                }

                // Read before the write: afterwards the product is no longer in the branch.
                $name = $product($arguments)['name'] ?? '';

                if (! $this->decide($serviceId, $choice)) {
                    return;
                }

                Notification::make()->success()->title($choice === self::WITHDRAW
                    ? "{$name}: wycofano z firmy"
                    : "{$name}: przeniesiono ({$this->targetName($choice)})")->send();
                $this->focusAfter($serviceId);
            });
    }

    public function moveAllAction(): Action
    {
        $asks = fn (): bool => $this->targetName($this->moveAllTarget) !== '' && $this->equipment()->isNotEmpty();

        return Action::make('moveAll')
            ->label('Przenieś wszystko')
            ->color('gray')
            ->requiresConfirmation($asks)
            ->modalHeading(fn (): ?string => $asks() ? 'Przenieść wszystko?' : null)
            ->modalDescription(fn (): ?string => $asks()
                ? "Liczba produktów: {$this->equipment()->count()}. Trafią do oddziału {$this->targetName($this->moveAllTarget)}. Dotyczy to także produktów, przy których w wierszu wybrano coś innego."
                : null)
            ->action(function (): void {
                // A branch and nothing else: "withdraw" belongs to one product's row only.
                if (! ctype_digit((string) $this->moveAllTarget)) {
                    Notification::make()->warning()->title('Wybierz oddział.')->send();

                    return;
                }

                $name = $this->targetName($this->moveAllTarget);
                $moved = 0;

                // One product at a time: what is done stays done, the rest can be finished later.
                foreach ($this->equipment() as $product) {
                    $done = $this->decide($product['id'], (string) $this->moveAllTarget);

                    if ($done === null) {
                        break;
                    }

                    $moved += (int) $done;
                }

                if ($moved > 0) {
                    Notification::make()->success()->title("Przeniesiono: {$name}. Liczba produktów: {$moved}.")->send();
                    $this->focusAfter(null);
                }
            });
    }

    public function closeAction(): Action
    {
        return Action::make('close')
            ->label('Zamknij oddział')
            ->color('danger')
            ->extraAttributes(['id' => 'close-branch-submit'])
            ->requiresConfirmation()
            ->modalHeading('Zamknąć oddział?')
            ->modalDescription('Zniknie ze strony i z codziennej pracy. Zamknięcie możesz później cofnąć.')
            ->visible(fn (): bool => ! $this->branch()->isClosed())
            ->action(function (): void {
                if ($this->attempt(fn () => app(CloseBranch::class)->close($this->user(), $this->branch())) === null) {
                    return;
                }

                $this->rows = [];

                Notification::make()
                    ->success()
                    ->title("Oddział {$this->branch()->name} jest zamknięty")
                    ->body('Nie widać go na stronie ani w codziennej pracy. Stare zamówienia nadal go pokazują.')
                    ->send();

                $this->redirect(LocationResource::getUrl());
            });
    }

    public function reopenAction(): Action
    {
        return ReopenBranchAction::make()
            ->record(fn (): Location => $this->branch())
            ->after(function (): void {
                $this->rows = [];
            });
    }

    /** What the select of a product holds. It comes from the browser, so it may be anything. */
    private function choiceFor(int $serviceId): string
    {
        $choice = $this->targets[$serviceId] ?? '';

        return is_string($choice) || is_int($choice) ? (string) $choice : '';
    }

    /** @param  array{pieces: int, maintenance: int, in_transit: int}  $product */
    private function describePieces(array $product): string
    {
        $apart = array_filter([
            $product['maintenance'] > 0 ? "{$product['maintenance']} w serwisie" : null,
            $product['in_transit'] > 0 ? "{$product['in_transit']} w transporcie" : null,
        ]);

        return "{$product['pieces']} szt.".($apart === [] ? '' : ', w tym '.implode(' i ', $apart));
    }

    /** @return ?bool true when something was moved, false when there was nothing to move, null when refused */
    private function decide(int $serviceId, string $choice): ?bool
    {
        $this->remember();
        $mover = app(MoveBranchEquipment::class);

        $done = $this->attempt(fn (): bool => $choice === self::WITHDRAW
            ? $mover->withdraw($this->user(), $this->branch(), $serviceId)
            : $mover->move($this->user(), $this->branch(), $serviceId, (int) $choice));

        if ($done) {
            $at = array_search($serviceId, array_column($this->rows, 'id'), true);

            if ($at !== false) {
                $this->rows[$at]['outcome'] = $choice === self::WITHDRAW
                    ? 'Wycofano z firmy'
                    : 'Przeniesiono: '.$this->targetName($choice);
            }
        }

        return $done;
    }

    /** @return Collection<int, array{id: int, name: string, pieces: int, units: int, maintenance: int, in_transit: int}> */
    private function equipment(): Collection
    {
        return $this->kept ??= BranchEquipment::of($this->branch());
    }

    private function remember(): void
    {
        $known = array_column($this->rows, 'id');

        foreach ($this->equipment() as $product) {
            $at = array_search($product['id'], $known, true);

            if ($at === false) {
                $this->rows[] = $this->row($product);
            } else {
                $this->rows[$at] = $this->row($product);
            }
        }
    }

    /** @return array{id: int, name: string, detail: string, outcome: null} */
    private function row(array $product): array
    {
        return ['id' => $product['id'], 'name' => $product['name'], 'detail' => $this->describePieces($product), 'outcome' => null];
    }

    /** @return list<array{id: int, name: string, detail: string, outcome: ?string}> */
    private function productRows(): array
    {
        $open = $this->equipment()->keyBy('id');
        $rows = [];

        foreach ($this->rows as $row) {
            $product = $open->pull($row['id']);

            if ($product !== null) {
                $rows[] = $this->row($product);
            } elseif ($row['outcome'] !== null) {
                $rows[] = $row;
            }
        }

        return [...$rows, ...$open->values()->map(fn (array $product): array => $this->row($product))->all()];
    }

    /** The next product still waiting for a decision, else the button that closes. */
    private function focusAfter(?int $serviceId): void
    {
        $order = array_column($this->rows, 'id');
        $at = $serviceId === null ? false : array_search($serviceId, $order, true);

        if ($at !== false) {
            $order = [...array_slice($order, $at + 1), ...array_slice($order, 0, $at)];
        }

        $open = $this->equipment()->pluck('id')->all();
        $next = collect($order)->first(fn (int $id): bool => in_array($id, $open, true)) ?? ($open[0] ?? null);

        $this->dispatch('close-branch-focus', id: $next === null ? 'close-branch-submit' : "close-branch-target-{$next}");
    }

    private function targetName(?string $branchId): string
    {
        return ctype_digit((string) $branchId) ? ($this->targetBranches()[(int) $branchId] ?? '') : '';
    }

    /**
     * Runs a write and shows a refusal as a message.
     *
     * @return mixed what the write returned, or null when it was refused
     */
    private function attempt(Closure $write): mixed
    {
        try {
            return $write();
        } catch (BranchClosingException|BranchClosedException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return null;
        } catch (LocationCannotBeDeactivatedException) {
            // The other branches were switched off between the check and the write.
            Notification::make()->danger()->title('To jedyny aktywny oddział. Najpierw włącz albo dodaj inny.')->send();

            return null;
        } finally {
            $this->branch()->refresh();
            $this->kept = null;
        }
    }

    /** @return array<int, string> */
    private function targetBranches(): array
    {
        return Location::withoutGlobalScope('organization')
            ->where('organization_id', $this->branch()->organization_id)
            ->whereKeyNot($this->branch()->getKey())
            ->active()
            ->whereNull('closed_at')
            ->ordered()
            ->pluck('name', 'id')
            ->all();
    }

    private function branch(): Location
    {
        /** @var Location */
        return $this->getRecord();
    }

    private function user(): User
    {
        /** @var User */
        return Filament::auth()->user();
    }
}
