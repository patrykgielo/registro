<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\CartLineProblemReason;
use App\Support\Cart\CartLineProblem;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Equipment being unavailable for a requested date range (or a product that
 * cannot be ordered online at all, see Service::isOrderableOnline()) is a normal business
 * situation, not a system failure — see app/docs/features/cart-order-system.md
 * ("Availability messaging"). Callers that show this to the customer MUST use
 * messages()/items() and render it through the dedicated `availability` error
 * bag (CartController, CheckoutController), never mix it into the default
 * validation error bag.
 *
 * Older call sites (RentalExtensionService, RentalAvailabilityService::
 * createHold()/confirmHold()) still construct this with a plain string and no
 * items — that keeps working unchanged, getMessage()/messages() both fall
 * back to it.
 */
class RentalUnavailableException extends RuntimeException
{
    /**
     * @param  array<int, array{service_name: string, requested: int, available: int, start_date: string, end_date: string}>  $items
     * @param  array<int, string>  $lines  ready-made customer-facing lines that are not about stock
     */
    public function __construct(
        string $message = 'Wybrany sprzęt nie jest dostępny w podanym terminie.',
        private readonly array $items = [],
        private readonly array $lines = [],
        private readonly bool $hiddenProduct = false,
    ) {
        parent::__construct($message);
    }

    /**
     * The product cannot be ordered through the site at all (addItem(), updateQuantity()).
     */
    public static function notOrderable(string $serviceName): self
    {
        $line = __('„:service”: tego produktu nie można teraz zamówić przez stronę. Skontaktuj się z wypożyczalnią.', ['service' => $serviceName]);

        return new self($line, [], [$line]);
    }

    /**
     * The same refusal for a product the customer cannot see on the site: its name is not handed out.
     */
    public static function hiddenProductNotOrderable(): self
    {
        $line = __('Tego produktu nie można teraz zamówić przez stronę. Skontaktuj się z wypożyczalnią.');

        return new self($line, [], [$line], hiddenProduct: true);
    }

    /** True when the product has no page the customer could be sent back to. */
    public function concernsHiddenProduct(): bool
    {
        return $this->hiddenProduct;
    }

    /**
     * Checkout: every line that cannot be ordered, in one exception (CartService::convertToOrder()).
     *
     * @param  non-empty-array<int, CartLineProblem>  $problems
     */
    public static function forCartLines(array $problems): self
    {
        $serviceNames = $passedLines = $staleLines = $unavailableItems = [];

        foreach ($problems as $problem) {
            $item = $problem->item;
            $line = [
                'service_name' => $item->service->name,
                'start_date' => $item->start_date->toDateString(),
                'end_date' => $item->end_date->toDateString(),
            ];

            match ($problem->reason) {
                // Keyed by product, so each is named once.
                CartLineProblemReason::NotOrderable => $serviceNames[$item->service_id] = $item->service->name,
                CartLineProblemReason::DatesPassed => $passedLines[] = $line,
                CartLineProblemReason::PriceOutdated => $staleLines[] = $line,
                CartLineProblemReason::Unavailable => $unavailableItems[] = self::describeItem(
                    $item->service->name,
                    $problem->requested,
                    $problem->available,
                    $item->start_date,
                    $item->end_date,
                ),
            };
        }

        return $serviceNames === [] && $passedLines === [] && $staleLines === []
            ? self::forItems($unavailableItems)
            : self::cartLinesNotOrderable($serviceNames, $staleLines, $unavailableItems, $passedLines);
    }

    /**
     * Checkout: the cart holds lines that cannot be ordered. $unavailableItems carries the stock shortages
     * among the OTHER lines, so one attempt still names everything (see CartService::convertToOrder()).
     *
     * @param  array<int, string>  $serviceNames  one per product that cannot be ordered
     * @param  array<int, array{service_name: string, start_date: string, end_date: string}>  $staleLines  one per cart line whose stored total is not above zero
     * @param  array<int, array{service_name: string, requested: int, available: int, start_date: string, end_date: string}>  $unavailableItems
     * @param  array<int, array{service_name: string, start_date: string, end_date: string}>  $passedLines  one per cart line whose first day is before today
     */
    public static function cartLinesNotOrderable(array $serviceNames, array $staleLines = [], array $unavailableItems = [], array $passedLines = []): self
    {
        $lines = [
            ...array_map(
                fn (string $name): string => __('„:service”: tej pozycji nie można teraz zamówić. Usuń ją z koszyka, aby złożyć zamówienie.', ['service' => $name]),
                array_values($serviceNames)
            ),
            ...array_map(
                fn (array $line): string => __('cart.line.dates_passed_named', [
                    'service' => $line['service_name'],
                    'period' => self::formatPeriod($line['start_date'], $line['end_date']),
                ]),
                array_values($passedLines)
            ),
            ...array_map(
                fn (array $line): string => __('„:service” (:period): cena tej pozycji jest nieaktualna. Usuń ją z koszyka i dodaj ponownie.', [
                    'service' => $line['service_name'],
                    'period' => self::formatPeriod($line['start_date'], $line['end_date']),
                ]),
                array_values($staleLines)
            ),
        ];

        return new self(
            implode(' ', [...$lines, ...array_map(self::friendlyMessage(...), $unavailableItems)]),
            $unavailableItems,
            $lines
        );
    }

    /**
     * Build the exception for a single unavailable service (addItem(), updateQuantity()).
     */
    public static function forItem(string $serviceName, int $requested, int $available, Carbon $start, Carbon $end): self
    {
        return self::forItems([self::describeItem($serviceName, $requested, $available, $start, $end)]);
    }

    /**
     * Build the exception carrying every unavailable item found in one pass —
     * lets the caller report the full picture instead of failing on the first
     * one (see CartService::convertToOrder()).
     *
     * @param  array<int, array{service_name: string, requested: int, available: int, start_date: string, end_date: string}>  $items
     */
    public static function forItems(array $items): self
    {
        return new self(
            implode(' ', array_map(self::friendlyMessage(...), $items)),
            $items
        );
    }

    /**
     * @return array{service_name: string, requested: int, available: int, start_date: string, end_date: string}
     */
    public static function describeItem(string $serviceName, int $requested, int $available, Carbon $start, Carbon $end): array
    {
        return [
            'service_name' => $serviceName,
            'requested' => $requested,
            'available' => $available,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
        ];
    }

    /**
     * @return array<int, array{service_name: string, requested: int, available: int, start_date: string, end_date: string}>
     */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * One user-facing line per refused product or cart line and per unavailable item, in the tone already used on
     * the service page ("Dostępnych: X szt." / "Brak dostępności w wybranym
     * terminie" — services/show.blade.php), not the generic validation
     * "Wystąpiły błędy" wording. Falls back to getMessage() for the older,
     * plain-string call sites.
     *
     * @return array<int, string>
     */
    public function messages(): array
    {
        $messages = [...$this->lines, ...array_map(self::friendlyMessage(...), $this->items)];

        return $messages === [] ? [$this->getMessage()] : $messages;
    }

    /**
     * @param  array{service_name: string, requested: int, available: int, start_date: string, end_date: string}  $item
     */
    private static function friendlyMessage(array $item): string
    {
        $period = self::formatPeriod($item['start_date'], $item['end_date']);

        if ($item['available'] <= 0) {
            return __('„:service”: brak dostępności w terminie :period. Wybierz inny termin lub inny sprzęt.', ['service' => $item['service_name'], 'period' => $period]);
        }

        return __('„:service”: dostępnych :available szt. w terminie :period (wybrano :requested). Zmniejsz ilość lub wybierz inny termin.', [
            'service' => $item['service_name'],
            'available' => $item['available'],
            'period' => $period,
            'requested' => $item['requested'],
        ]);
    }

    private static function formatPeriod(string $start, string $end): string
    {
        $format = fn (string $date): string => Carbon::parse($date)->format('d.m.Y');

        return $start === $end ? $format($start) : $format($start).'–'.$format($end);
    }
}
