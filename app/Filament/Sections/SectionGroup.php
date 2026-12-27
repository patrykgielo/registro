<?php

declare(strict_types=1);

namespace App\Filament\Sections;

/** Groups of the section library, in the order they are shown. A group without cards is not shown. */
enum SectionGroup: string
{
    case Start = 'start';
    case Categories = 'categories';
    case Products = 'products';
    case Contact = 'contact';
    case Company = 'company';
    case Media = 'media';
    case Advanced = 'advanced';

    public function label(): string
    {
        return match ($this) {
            self::Start => 'Początek strony',
            self::Categories => 'Kategorie',
            self::Products => 'Produkty',
            self::Contact => 'Zachęta do kontaktu',
            self::Company => 'O firmie',
            self::Media => 'Tekst i zdjęcia',
            self::Advanced => 'Zaawansowane',
        };
    }

    /** Text of the jump chip above the cards. */
    public function chip(): string
    {
        return match ($this) {
            self::Start => 'Początek',
            self::Contact => 'Kontakt',
            default => $this->label(),
        };
    }
}
