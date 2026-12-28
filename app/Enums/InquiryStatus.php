<?php

declare(strict_types=1);

namespace App\Enums;

/** Labels are Polish on purpose: the company panel is not translated. */
enum InquiryStatus: string
{
    case New = 'new';
    case InProgress = 'in_progress';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::New => 'Nowe',
            self::InProgress => 'W toku',
            self::Closed => 'Zamknięte',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::New => 'warning',
            self::InProgress => 'info',
            self::Closed => 'gray',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_column(array_map(
            fn (self $status): array => [$status->value, $status->label()],
            self::cases()
        ), 1, 0);
    }
}
