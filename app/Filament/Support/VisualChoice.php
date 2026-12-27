<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Sections\SectionPreset;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\ToggleButtons;
use Illuminate\Support\HtmlString;

/** A radio group whose choices show a picture above their name. */
final class VisualChoice
{
    /** @param  array<string, array{0: string, 1: string}>  $choices  value => [name, picture in resources/svg/sections] */
    public static function make(string $name, string $label, array $choices, string $default): Field
    {
        $field = ToggleButtons::make($name)
            ->label($label)
            ->options(fn (): array => array_map(
                // The picture is decoration (alt=""): the text is the accessible name of the radio.
                fn (array $choice): HtmlString => new HtmlString(
                    '<img class="sb-choice__picture" alt="" src="'.SectionPreset::pictureDataUri($choice[1]).'">'
                    .'<span>'.e($choice[0]).'</span>'
                ),
                $choices,
            ))
            ->default($default)
            // Without it Filament renders push buttons with aria-pressed, not radios.
            ->required()
            ->inline()
            ->extraAttributes(['class' => 'sb-choice']);

        return BlockShell::fallBackTo($field, $default);
    }
}
